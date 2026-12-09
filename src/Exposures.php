<?php

/**
 * Copyright 2026 Intempt Technologies
 * Licensed under the Apache License, Version 2.0.
 */

declare(strict_types=1);

namespace Intempt;

/**
 * Exposures recorded when code reads a variant or flag value, sent as batched `POST /v1/expose`
 * (C-5.7: 1..100 items per request, one visitor per request).
 *
 * A read never waits on the network (Beso 2026-11-27): the queue is sent by flush(), close(), and
 * at exit by a shutdown hook that under PHP-FPM calls `fastcgi_finish_request()` first, so the
 * response is not held. A lost exposure costs one data point, never a value or a throw. Imports
 * only the shared core, so FlagsClient stays free of the tracking modules (F33).
 *
 * @internal Reached through Intempt, FlagsClient, Flags and Choice.
 */
final class Exposures
{
    public const MAX_BATCH = 100;

    /**
     * Queued items are capped like the base SDK's bounded 1,000-slot queue (and the Python SDK's
     * pending limit): a read drops its exposure rather than grow memory behind an unreachable
     * gateway or a request that never flushes. A lost exposure costs one data point.
     */
    public const MAX_QUEUED = 1_000;

    private const UNREACHABLE = ['timeout', 'network'];

    /** @var array<int, self> */
    private static array $pending = [];
    private static bool $hooked = false;

    /** @var array<string, array{who: array<string, mixed>, items: list<array<string, mixed>>}> */
    private array $groups = [];
    private bool $sending = false;
    private bool $closed = false;
    private bool $warned = false;
    private bool $warnedFull = false;
    private int $queued = 0;
    private int $unconfirmed = 0;
    private readonly ?\Closure $finishRequest;
    private readonly \Closure $pid;
    private int $owner;

    /**
     * @param \Closure(): Config $config
     * @param (\Closure(): int)|null $pid
     */
    public function __construct(
        private readonly Transport $transport,
        private readonly \Closure $config,
        ?\Closure $finishRequest = null,
        ?\Closure $pid = null,
    ) {
        $this->pid = $pid ?? static fn (): int => (int) getmypid();
        $this->owner = ($this->pid)();
        $this->finishRequest = $finishRequest
            ?? (function_exists('fastcgi_finish_request') ? fastcgi_finish_request(...) : null);
    }

    /**
     * @param array{identification: array<string, string>, sessionId?: string|null} $who
     * @param array<string, mixed> $item `{experienceId, variantId}` or `{key, variationId}`
     */
    public function add(array $who, array $item): void
    {
        if ($this->closed) {
            return;
        }
        $this->adoptAfterFork();
        if ($this->queued >= self::MAX_QUEUED) {
            if (!$this->warnedFull) {
                $this->warnedFull = true;
                ($this->config)()->logger()->warning(
                    '[intempt] the exposure queue is full; dropping exposures until it is flushed'
                );
            }

            return;
        }
        ++$this->queued;
        $id = json_encode([$who['identification'], $who['sessionId'] ?? null], JSON_THROW_ON_ERROR);
        $this->groups[$id] ??= ['who' => $who, 'items' => []];
        $this->groups[$id]['items'][] = $item;
        self::$pending[spl_object_id($this)] = $this;
        $this->hook();
    }

    public function flush(): void
    {
        $this->adoptAfterFork();
        if ($this->sending) {
            return;
        }
        $this->sending = true;
        try {
            foreach (array_keys($this->groups) as $id) {
                if (!$this->sendGroup($id)) {
                    break;
                }
            }
        } finally {
            $this->sending = false;
            if ($this->groups === []) {
                unset(self::$pending[spl_object_id($this)]);
            }
        }
    }

    public function shutdown(): void
    {
        $this->adoptAfterFork();
        if ($this->groups === []) {
            return;
        }
        if ($this->finishRequest !== null) {
            ($this->finishRequest)();
        }
        $this->settle();
    }

    public function close(): void
    {
        $this->settle();
        $this->closed = true;
    }

    private function settle(): void
    {
        $this->flush();
        $left = 0;
        foreach ($this->groups as $group) {
            $left += count($group['items']);
        }
        $left += $this->unconfirmed;
        $this->unconfirmed = 0;
        if ($left === 0) {
            return;
        }
        $this->groups = [];
        $this->queued = 0;
        unset(self::$pending[spl_object_id($this)]);
        ($this->config)()->logger()->warning(sprintf(
            '[intempt] %d exposure(s) were not recorded: the service was unreachable',
            $left
        ));
    }

    /** False when the service could not be reached: the rest stays queued for the next pass. */
    private function sendGroup(string $id): bool
    {
        $group = $this->groups[$id];
        while ($group['items'] !== []) {
            $chunk = array_slice($group['items'], 0, self::MAX_BATCH);
            try {
                $this->transport->post(
                    ($this->config)()->route('expose'),
                    Validate::compact($group['who'] + ['exposures' => $chunk]),
                    ($this->config)()->flagTimeout,
                    Validate::visitorKey(
                        $group['who']['identification']['userId'] ?? null,
                        $group['who']['identification']['profileId'] ?? null
                    )
                );
            } catch (\Throwable $e) {
                $unreachable = $this->failed($e);
                if ($unreachable) {
                    // No byte of the request left the machine (Transport $unreached), so keeping the chunk
                    // cannot duplicate: it stays queued for the next pass (Beso, 2026-12-08).
                    if ($e instanceof IntemptApiException && $e->unreached) {
                        $this->groups[$id]['items'] = $group['items'];

                        return false;
                    }
                    // A timeout does not say the request failed, and ingestion has no idempotency key
                    // (ARCHITECTURE.md "Delivery is at-least-once"): the chunk in flight is dropped,
                    // never resent. Only the chunks after it stay queued (Beso, 2026-12-08).
                    $this->groups[$id]['items'] = array_slice($group['items'], count($chunk));
                    $this->queued -= count($chunk);
                    $this->unconfirmed += count($chunk);

                    return false;
                }
            }
            $group['items'] = array_slice($group['items'], count($chunk));
            $this->queued -= count($chunk);
            $this->warnedFull = false;
        }
        unset($this->groups[$id]);

        return true;
    }

    private function failed(\Throwable $e): bool
    {
        $status = $e instanceof IntemptApiException ? $e->status : null;
        $kind = match (true) {
            $status === null && $e instanceof IntemptApiException && $e->timedOut => 'timeout',
            $status === null => 'network',
            $status === 401 || $status === 403 => 'auth',
            default => 'server',
        };
        if (!$this->warned) {
            $this->warned = true;
            ($this->config)()->logger()->warning(sprintf(
                '[intempt] exposures were not recorded (%s%s); further failures are not logged',
                $kind,
                $status === null ? '' : ' ' . $status
            ));
        }

        return in_array($kind, self::UNREACHABLE, true);
    }

    private function hook(): void
    {
        if (self::$hooked) {
            return;
        }
        self::$hooked = true;
        // Registered from inside a shutdown function so it runs after the application's own.
        register_shutdown_function(static function (): void {
            register_shutdown_function(static function (): void {
                foreach (self::$pending as $exposures) {
                    try {
                        $exposures->shutdown();
                    } catch (\Throwable) {
                    }
                }
            });
        });
    }

    /** A forked child must not send the parent's queue a second time. */
    private function adoptAfterFork(): void
    {
        $pid = ($this->pid)();
        if ($pid === $this->owner) {
            return;
        }
        $this->owner = $pid;
        $this->groups = [];
        $this->unconfirmed = 0;
        $this->queued = 0;
        unset(self::$pending[spl_object_id($this)]);
    }
}
