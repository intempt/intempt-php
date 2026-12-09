<?php

/**
 * Copyright 2026 Intempt Technologies
 * Licensed under the Apache License, Version 2.0.
 */

declare(strict_types=1);

namespace Intempt;

/**
 * The flag evaluator behind Intempt and FlagsClient (F33). It imports only the shared core
 * (Config, Transport, Exposures, Validate, the Flag* value types), never tracking and never
 * choose(); tests/FlagsStandaloneTest.php runs it with those files deleted.
 *
 * Flags ride on `POST /v1/choose` (plan.md Decisions 6 Dec items 18, 30): every read asks the
 * server with `exposure: false` and takes the key from the answer's `flags` map. The exposure is
 * queued here, when code reads the value, and sent as a batched `POST /v1/expose` (item 24). There
 * is no stream and no fresh cache, so every check asks the server; the last-known answer is served
 * for up to CACHE_TTL when a read fails.
 *
 * @internal Reached through Intempt or FlagsClient.
 */
final class Flags
{
    public const CACHE_TTL = 86_400.0;
    public const CACHE_MAX = 10_000;

    /**
     * Failures the service may recover from. Not a 400/404 (the request is wrong) and not a
     * 401/403 (a misconfigured token is not an outage).
     */
    private const FALLBACK_KINDS = ['timeout', 'network', 'server', 'parse'];

    /** The platform's own key pattern, tightened to `+` so a blank key is refused; `D` so "k\n" is too. */
    private const KEY_PATTERN = '/^[a-zA-Z0-9_-]+$/D';

    /** An answer without a reason reads `off`, as every answer did before. */
    private const UNANSWERED = 'off';
    private const ERRORED = 'error';

    /** Bounds the once-per-key warning set so a stream of bad keys cannot grow it without limit. */
    private const WARNED_MAX = 1_000;

    private bool $authLogged = false;
    /** @var array<string, true> */
    private array $warned = [];
    /** @var array<string, array{flag: array<string, mixed>, at: float}> */
    private array $cache = [];
    private readonly \Closure $clock;

    /** @param \Closure(): Config $config */
    public function __construct(
        private readonly Transport $transport,
        private readonly \Closure $config,
        private readonly Exposures $exposures,
        ?\Closure $clock = null,
        private readonly int $cacheMax = self::CACHE_MAX,
    ) {
        $this->clock = $clock ?? static fn (): float => microtime(true);
    }

    public function detail(string $key, FlagContext $context, mixed $defaultValue, bool $disableExposure): FlagDetail
    {
        if (preg_match(self::KEY_PATTERN, $key) !== 1) {
            $this->warnOnce('key:' . $key, sprintf(
                '[intempt] flag key "%s" is empty or does not match ^[a-zA-Z0-9_-]+$ '
                    . "(the platform's own pattern); returning the default",
                $key
            ));

            return new FlagDetail($defaultValue, self::ERRORED, errorCode: 'FLAG_NOT_FOUND');
        }
        if (!$this->answerable($context, $key)) {
            return new FlagDetail($defaultValue, self::ERRORED, errorCode: 'TARGETING_KEY_MISSING');
        }

        $id = $this->cacheKey($key, $context);
        [$flags, $error] = $this->fetch($context, $key);
        if ($error !== null) {
            $cached = in_array($error->kind, self::FALLBACK_KINDS, true) ? $this->recall($id) : null;
            if ($cached !== null) {
                return self::typed($cached, $defaultValue, 'cached');
            }

            return new FlagDetail($defaultValue, self::ERRORED, $error, 'GENERAL');
        }

        $flag = null;
        foreach ($flags as $candidate) {
            if ($candidate['key'] === $key) {
                $flag = $candidate;
            }
        }
        if ($flag === null) {
            unset($this->cache[$id]);

            return new FlagDetail($defaultValue, self::ERRORED, errorCode: 'FLAG_NOT_FOUND');
        }
        if (($flag['value'] ?? null) === null) {
            unset($this->cache[$id]);
        } else {
            $this->remember($id, $flag);
            if (!$disableExposure && is_int($flag['variationId'] ?? null)) {
                $this->expose($context, $key, $flag['variationId']);
            }
        }

        return self::typed($flag, $defaultValue);
    }

    public function value(string $key, FlagContext $context, mixed $defaultValue, bool $disableExposure): mixed
    {
        return $this->detail($key, $context, $defaultValue, $disableExposure)->value;
    }

    public function json(string $key, FlagContext $context, mixed $defaultValue, bool $disableExposure): mixed
    {
        return $this->value($key, $context, $defaultValue, $disableExposure);
    }

    /**
     * Every flag the answer carries, as a map that queues one exposure the first time each served
     * key is read from it (a prefetch of 12 flags of which code reads one records one exposure).
     */
    public function all(FlagContext $context): FlagMap
    {
        $this->exposures->flush();
        if (!$this->answerable($context, null)) {
            return new FlagMap([], [], static function (): void {
            });
        }

        $values = [];
        $served = [];
        foreach ($this->fetch($context, null)[0] as $flag) {
            $key = $flag['key'];
            $values[$key] = $flag['value'] ?? null;
            $variationId = $flag['variationId'] ?? null;
            if ($values[$key] !== null && is_int($variationId)) {
                $served[$key] = $variationId;
            }
        }

        return new FlagMap(
            $values,
            $served,
            fn (string $key, int $variationId) => $this->expose($context, $key, $variationId)
        );
    }

    private function expose(FlagContext $context, string $key, int $variationId): void
    {
        $this->exposures->add(
            Validate::compact([
                'identification' => $this->identification($context),
                'sessionId' => $context->sessionId,
            ]),
            ['key' => $key, 'variationId' => $variationId]
        );
    }

    private function answerable(FlagContext $context, ?string $key): bool
    {
        if ($context->hasIdentity()) {
            return true;
        }
        $this->warnOnce('identity:' . $key, sprintf(
            '[intempt] flag "%s": context needs a userId or a profileId; returning the default',
            $key ?? '(allFlags)'
        ));

        return false;
    }

    private function warnOnce(string $id, string $message): void
    {
        if (isset($this->warned[$id])) {
            return;
        }
        if (count($this->warned) >= self::WARNED_MAX) {
            $this->warned = [];
        }
        $this->warned[$id] = true;
        ($this->config)()->logger()->warning($message);
    }

    /**
     * A list, not a map: PHP turns a digit-only JSON key such as "2024" into an int array key, and
     * the key must stay the string the caller asked for.
     *
     * @return array{0: list<array<string, mixed>>, 1: FlagError|null}
     */
    private function fetch(FlagContext $context, ?string $errorKey): array
    {
        $config = ($this->config)();
        try {
            $body = $this->transport->post(
                $config->route('choose'),
                Validate::compact([
                    'identification' => $this->identification($context),
                    'device' => 'all',
                    'sessionId' => $context->sessionId,
                    'exposure' => false,
                ]),
                $config->flagTimeout,
                Validate::visitorKey($context->userId, $context->profileId)
            );
        } catch (\Throwable $e) {
            return [[], $this->failed(self::classify($errorKey, $e))];
        }
        $flags = is_array($body) ? ($body['flags'] ?? null) : null;
        if (!is_array($flags) || ($flags !== [] && array_is_list($flags))) {
            return [[], $this->failed(new FlagError($errorKey, 'parse'))];
        }

        $out = [];
        foreach ($flags as $key => $flag) {
            if ((string) $key !== '' && is_array($flag)) {
                $out[] = ['key' => (string) $key] + $flag;
            }
        }

        return [$out, null];
    }

    /** @return array<string, string> */
    private function identification(FlagContext $context): array
    {
        return Validate::compact([
            'userId' => $context->userId,
            'profileId' => $context->profileId,
        ]);
    }

    /** @param array<string, mixed> $flag */
    private function remember(string $id, array $flag): void
    {
        unset($this->cache[$id]);
        $this->cache[$id] = ['flag' => $flag, 'at' => ($this->clock)()];
        if (count($this->cache) > $this->cacheMax) {
            unset($this->cache[array_key_first($this->cache)]);
        }
    }

    /** @return array<string, mixed>|null */
    private function recall(string $id): ?array
    {
        $entry = $this->cache[$id] ?? null;
        if ($entry === null) {
            return null;
        }
        if (($this->clock)() - $entry['at'] > self::CACHE_TTL) {
            unset($this->cache[$id]);

            return null;
        }

        return $entry['flag'];
    }

    private function cacheKey(string $key, FlagContext $context): string
    {
        // Both ids: the server prefers the profile, so keying on one could serve another person's answer.
        return serialize([
            $key,
            Validate::present($context->userId) ? $context->userId : null,
            Validate::present($context->profileId) ? $context->profileId : null,
        ]);
    }

    /** @param array<string, mixed> $flag */
    private static function typed(array $flag, mixed $defaultValue, ?string $reasonOverride = null): FlagDetail
    {
        $reason = $reasonOverride ?? $flag['reason'] ?? null;
        $fields = [
            'variationId' => is_int($flag['variationId'] ?? null) ? $flag['variationId'] : null,
            'valueType' => is_string($flag['valueType'] ?? null) ? $flag['valueType'] : null,
            'rule' => is_int($flag['rule'] ?? null) ? $flag['rule'] : null,
            'variant' => is_string($flag['variant'] ?? null) ? $flag['variant'] : null,
        ];
        $reason = is_string($reason) && $reason !== '' ? $reason : self::UNANSWERED;

        $value = $flag['value'] ?? null;
        if ($value === null) {
            return new FlagDetail($defaultValue, $reason, ...$fields);
        }
        $expected = self::expectedType($defaultValue);
        if ($expected !== null && !self::matches($expected, $value, $fields['valueType'])) {
            return new FlagDetail($defaultValue, self::ERRORED, null, 'TYPE_MISMATCH', ...$fields);
        }

        return new FlagDetail($value, $reason, ...$fields);
    }

    private static function expectedType(mixed $defaultValue): ?string
    {
        return match (true) {
            is_bool($defaultValue) => 'boolean',
            is_string($defaultValue) => 'string',
            is_int($defaultValue), is_float($defaultValue) => 'number',
            is_array($defaultValue), is_object($defaultValue) => 'json',
            default => null,
        };
    }

    private static function matches(string $expected, mixed $value, ?string $valueType): bool
    {
        if ($valueType !== null && $valueType !== $expected) {
            return false;
        }

        return match ($expected) {
            'boolean' => is_bool($value),
            'string' => is_string($value),
            'number' => is_int($value) || is_float($value),
            default => true,
        };
    }

    private static function classify(?string $key, \Throwable $error): FlagError
    {
        $status = $error instanceof IntemptApiException ? $error->status : null;
        if ($status === null) {
            $timedOut = $error instanceof IntemptApiException && $error->timedOut;

            return new FlagError($key, $timedOut ? 'timeout' : 'network');
        }
        $kind = match (true) {
            $status === 401 || $status === 403 => 'auth',
            $status === 408 => 'timeout',
            $status === 429 || $status >= 500 => 'server',
            default => 'bad_request',
        };

        return new FlagError($key, $kind, $status);
    }

    private function failed(FlagError $error): FlagError
    {
        $config = ($this->config)();
        $logger = $config->logger();
        if ($error->kind === 'auth') {
            $message = sprintf(
                '[intempt] flag service rejected the credentials (%d) for %s; '
                    . 'every flag returns its default until the source token is fixed',
                (int) $error->status,
                (string) $config->credentials
            );
            if ($this->authLogged) {
                $logger->debug($message);
            } else {
                $this->authLogged = true;
                $logger->error($message);
            }
        } else {
            $logger->warning('[intempt] flag evaluation failed, using defaults', [
                'kind' => $error->kind,
                'status' => $error->status,
            ]);
        }

        $hook = $config->onFlagError;
        if ($hook !== null) {
            try {
                $hook($error);
            } catch (\Throwable $hookError) {
                $logger->error('[intempt] onFlagError hook threw; ignored', [
                    'error' => $hookError->getMessage(),
                ]);
            }
        }

        return $error;
    }
}
