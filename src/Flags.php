<?php

/**
 * Copyright 2026 Intempt Technologies
 * Licensed under the Apache License, Version 2.0.
 */

declare(strict_types=1);

namespace Intempt;

/**
 * The flag evaluator behind Intempt and FlagsClient (F33). It imports only the shared core
 * (Config, Transport, Validate, the Flag* value types), never tracking and never choose();
 * tests/FlagsStandaloneTest.php runs it with those files deleted.
 *
 * Evaluation is remote (F15, the same contract as Node and Python). While the client's
 * `/flags/stream` is connected an answer younger than FRESH_TTL is served without asking, because
 * the stream drops a changed key at once; without a stream every check asks the server. The
 * last-known answer is served for up to CACHE_TTL when a read fails. Under FPM the stream is off by
 * default (Config::streamsByDefault), so a request asks the server on every check. A flag is never
 * read through `/optimization/choose-api` (D20).
 *
 * @internal Reached through Intempt or FlagsClient.
 */
final class Flags
{
    private const EVALUATE = '/flags/evaluate';
    private const ALL = '/flags/all';
    private const EXPOSE = '/flags/expose';
    private const STREAM = '/flags/stream';

    public const CACHE_TTL = 86_400.0;
    public const FRESH_TTL = 60.0;
    public const CACHE_MAX = 10_000;

    /**
     * Failures the service may recover from. Not a 400/404 (the request or the flag is wrong, and a
     * deleted flag must stop serving) and not a 401/403 (a misconfigured key is not an outage).
     */
    private const FALLBACK_KINDS = ['timeout', 'network', 'server', 'parse'];

    /** The platform's own key pattern, tightened to `+` so a blank key is refused; `D` so "k\n" is too. */
    private const KEY_PATTERN = '/^[a-zA-Z0-9_-]+$/D';

    /** An answer without a reason (an older server, F6 #4) reads `off`, as every answer did before. */
    private const UNANSWERED = 'off';
    private const ERRORED = 'error';

    /** Bounded so a stream of distinct bad keys cannot grow a long-running worker's memory. */
    private const WARNED_MAX = 1_000;

    private bool $authLogged = false;
    /** @var array<string, true> */
    private array $warned = [];
    private bool $closed = false;
    /**
     * Re-inserted on every write, so array order is age order and the first key is the oldest.
     *
     * @var array<string, array{key: string, flag: array<array-key, mixed>, at: float, started: float, trusted: bool}>
     */
    private array $cache = [];
    private readonly ?FlagStream $stream;
    private readonly \Closure $clock;
    private float $connectedAt = 0.0;
    /** The key being read and whether the stream dropped it while the read was in flight. */
    private ?string $reading = null;
    private bool $readingStale = false;

    /**
     * @param \Closure(): Config $config read per call, so setConfig() reaches the next read
     * @param (\Closure(): float)|null $clock seconds
     * @param (\Closure(\Closure(): void, \Closure(string, string): void, \Closure(): void): StreamHandle)|null $openStream
     */
    public function __construct(
        private readonly Transport $transport,
        private readonly \Closure $config,
        ?\Closure $clock = null,
        ?\Closure $openStream = null,
        private readonly int $cacheMax = self::CACHE_MAX,
    ) {
        $this->clock = $clock ?? static fn (): float => microtime(true);
        $this->stream = ($config)()->flagStream ? new FlagStream(
            $openStream ?? fn (\Closure $onOpen, \Closure $onMessage, \Closure $onClose): StreamHandle
                => $transport->openStream(
                    ($this->config)()->projectPath(self::STREAM),
                    $onOpen,
                    $onMessage,
                    $onClose,
                    $this->clock,
                ),
            fn (array $keys) => $this->drop($keys),
            function (bool $connected): void {
                if ($connected) {
                    $this->connectedAt = ($this->clock)();
                }
            },
            $this->clock,
        ) : null;
    }

    /** Ends the stream; later reads ask the server every time, and map reads send no exposure. */
    public function close(): void
    {
        $this->closed = true;
        $this->stream?->close();
    }

    /**
     * S11: a caller mistake returns the default with an error code and never throws; one warning
     * per key keeps a typo visible without one log line per request.
     */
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

        // Pumped before the cache is read, so an event already on the socket drops its key first.
        $this->stream?->start();
        $this->stream?->pump();
        $id = $this->cacheKey($key, $context);
        $fresh = $this->fresh($id);
        if ($fresh !== null) {
            return self::typed($fresh, $defaultValue);
        }

        $started = ($this->clock)();
        $trusted = $this->stream?->connected() ?? false;
        $this->beginRead($key);
        try {
            [$flag, $error] = $disableExposure ? $this->unexposed($context, $key) : $this->evaluate($context, $key);
            // Pumped again so a drop that landed while the server was answering is seen.
            $this->stream?->pump();
            $trusted = $trusted && !$this->readingStale;
        } finally {
            $this->reading = null;
        }

        if ($error !== null) {
            $cached = in_array($error->kind, self::FALLBACK_KINDS, true) ? $this->recall($id) : null;
            if ($cached !== null) {
                return self::typed($cached, $defaultValue, 'cached');
            }
            $errorCode = $error->status === 404 ? 'FLAG_NOT_FOUND' : 'GENERAL';
            // A deleted flag must not come back from the cache during a later outage.
            if ($errorCode === 'FLAG_NOT_FOUND') {
                unset($this->cache[$id]);
            }

            return new FlagDetail($defaultValue, self::ERRORED, $error, $errorCode);
        }
        if ($flag === null) {
            // Only a disableExposure read gets here: /flags/all leaves an unknown key out of its
            // answer where /flags/evaluate would answer 404.
            unset($this->cache[$id]);

            return new FlagDetail($defaultValue, self::ERRORED, errorCode: 'FLAG_NOT_FOUND');
        }
        if (($flag['value'] ?? null) === null) {
            // Off, killed or not targeted: forgotten, so an outage cannot serve the old value again.
            unset($this->cache[$id]);
        } else {
            $this->remember($id, $key, $flag, $started, $trusted);
        }

        return self::typed($flag, $defaultValue);
    }

    private function beginRead(string $key): void
    {
        $this->reading = $key;
        $this->readingStale = false;
    }

    /** @param list<string> $keys `[]` drops every entry */
    private function drop(array $keys): void
    {
        if ($this->reading !== null && ($keys === [] || in_array($this->reading, $keys, true))) {
            $this->readingStale = true;
        }
        if ($keys === []) {
            $this->cache = [];

            return;
        }
        foreach ($this->cache as $id => $entry) {
            if (in_array($entry['key'], $keys, true)) {
                unset($this->cache[$id]);
            }
        }
    }

    /** @return array<array-key, mixed>|null */
    private function fresh(string $id): ?array
    {
        if ($this->stream === null || !$this->stream->connected()) {
            return null;
        }
        $entry = $this->cache[$id] ?? null;
        if ($entry === null || !$entry['trusted']) {
            return null;
        }
        if ($entry['started'] < $this->connectedAt || ($this->clock)() - $entry['at'] > self::FRESH_TTL) {
            return null;
        }

        return $entry['flag'];
    }

    /** @param array<array-key, mixed> $flag */
    private function remember(string $id, string $key, array $flag, float $started, bool $trusted): void
    {
        unset($this->cache[$id]);
        $this->cache[$id] = [
            'key' => $key,
            'flag' => $flag,
            'at' => ($this->clock)(),
            'started' => $started,
            'trusted' => $trusted,
        ];
        if (count($this->cache) > $this->cacheMax) {
            unset($this->cache[array_key_first($this->cache)]);
        }
    }

    /** @return array<array-key, mixed>|null */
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

    /**
     * The identity the server buckets on: source + profile when both are present, else the user
     * (`Identification.hasProfile`). serialize(), not a join, so no key/id pair can collide with
     * another; not json_encode(), which throws on an id that is not UTF-8 (S11: reads never throw).
     */
    private function cacheKey(string $key, FlagContext $context): string
    {
        $sourceId = ($this->config)()->sourceId;

        return serialize(
            Validate::present($context->profileId) && $sourceId !== null
                ? [$key, 'profile', $sourceId, $context->profileId]
                : [$key, 'user', $context->userId]
        );
    }

    public function value(string $key, FlagContext $context, mixed $defaultValue, bool $disableExposure): mixed
    {
        return $this->detail($key, $context, $defaultValue, $disableExposure)->value;
    }

    /**
     * F30 #4 accepts any JSON value; this call's return type is array, so a served scalar returns
     * the default here and only variationDetail() can carry it.
     *
     * @param array<array-key, mixed> $defaultValue
     * @return array<array-key, mixed>
     */
    public function json(string $key, FlagContext $context, array $defaultValue, bool $disableExposure): array
    {
        $value = $this->value($key, $context, $defaultValue, $disableExposure);

        return is_array($value) ? $value : $defaultValue;
    }

    /**
     * Every flag served to this person, from `/flags/all`, which records nothing (F32 hybrid
     * exposure). The map records it instead: see FlagMap.
     */
    public function all(FlagContext $context): FlagMap
    {
        if (!$this->answerable($context, null)) {
            return new FlagMap([], [], static function (): void {
            });
        }

        $values = [];
        $served = [];
        foreach ($this->fetchAll($context, null, null)[0] as $flag) {
            $key = $flag['key'] ?? null;
            if (!is_string($key) || $key === '') {
                continue;
            }
            $values[$key] = $flag['value'] ?? null;
            $variationId = $flag['variationId'] ?? null;
            // Off, killed or not targeted serves nothing, and /flags/expose requires a variationId:
            // neither has an exposure the server could record.
            if ($values[$key] !== null && is_int($variationId)) {
                $served[$key] = $variationId;
            }
        }

        $request = $this->request($context);
        $sessionId = $context->sessionId;

        return new FlagMap(
            $values,
            $served,
            fn (string $key, int $variationId) => $this->expose($request, $sessionId, $key, $variationId)
        );
    }

    /**
     * Synchronous, unlike Node's background send: PHP has no background thread, and a shutdown hook
     * never runs in a long-lived worker. Bounded by flagTimeout. The read is already answered, so a
     * lost exposure costs one data point and never a value or a throw; it is not an onFlagError,
     * because no read failed.
     *
     * @param array<string, mixed> $request
     */
    private function expose(array $request, ?string $sessionId, string $key, int $variationId): void
    {
        if ($this->closed) {
            return;
        }
        try {
            $this->post(self::EXPOSE, $request + [
                'key' => $key,
                'variationId' => $variationId,
                'sessionId' => $sessionId,
            ]);
        } catch (\Throwable $e) {
            $error = self::classify($key, $e);
            $this->warnOnce('expose:' . $error->kind, sprintf(
                '[intempt] flag exposure for "%s" was not recorded (%s%s); further %s failures are not logged',
                $key,
                $error->kind,
                $error->status === null ? '' : ' ' . $error->status,
                $error->kind
            ));
        }
    }

    /**
     * The flag routes take choose-api's Identification and answer 400 unless it names a visitor: a
     * non-blank userId, or a sourceId with a non-blank profileId. Checked here so the caller is
     * told why once per key instead of reading a silent default per call (S11).
     */
    private function answerable(FlagContext $context, ?string $key): bool
    {
        if ($context->hasIdentity(($this->config)()->sourceId)) {
            return true;
        }
        $this->warnOnce('identity:' . $key, sprintf(
            '[intempt] flag "%s": context needs either userId, or profileId together with a sourceId '
                . 'configured on the client; returning the default',
            $key ?? '(allFlags)'
        ));

        return false;
    }

    /** When full it starts over, so a key seen long ago may warn once more rather than never. */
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
     * `/flags/evaluate`: exactly one key, and the server records the exposure.
     *
     * @return array{0: array<string, mixed>|null, 1: FlagError|null}
     */
    private function evaluate(FlagContext $context, string $key): array
    {
        try {
            $body = $this->post(self::EVALUATE, $this->request($context) + [
                'key' => $key,
                'sessionId' => $context->sessionId,
            ]);
        } catch (\Throwable $e) {
            return [null, $this->failed(self::classify($key, $e))];
        }
        // `{}` decodes to [], a list; any other list is a JSON array, not the FlagValue object.
        if (!is_array($body) || ($body !== [] && array_is_list($body))) {
            return [null, $this->failed(new FlagError($key, 'parse'))];
        }

        return [$body, null];
    }

    /**
     * `/flags/all` with the one key: evaluates without publishing, for disableExposure.
     *
     * @return array{0: array<string, mixed>|null, 1: FlagError|null}
     */
    private function unexposed(FlagContext $context, string $key): array
    {
        [$flags, $error] = $this->fetchAll($context, [$key], $key);
        foreach ($flags as $flag) {
            if (($flag['key'] ?? null) === $key) {
                return [$flag, null];
            }
        }

        return [null, $error];
    }

    /**
     * No sessionId: /flags/all records nothing, so it has nothing to file one under.
     *
     * @param list<string>|null $keys
     * @return array{0: list<array<array-key, mixed>>, 1: FlagError|null}
     */
    private function fetchAll(FlagContext $context, ?array $keys, ?string $errorKey): array
    {
        try {
            $body = $this->post(self::ALL, $this->request($context) + ['keys' => $keys]);
        } catch (\Throwable $e) {
            return [[], $this->failed(self::classify($errorKey, $e))];
        }
        $flags = is_array($body) ? ($body['flags'] ?? null) : null;
        if (!is_array($flags) || !array_is_list($flags)) {
            return [[], $this->failed(new FlagError($errorKey, 'parse'))];
        }

        return [array_values(array_filter($flags, 'is_array')), null];
    }

    /** @return array<string, mixed> */
    private function request(FlagContext $context): array
    {
        $sourceId = ($this->config)()->sourceId;

        return [
            'identification' => Validate::compact([
                'userId' => $context->userId,
                'profileId' => $context->profileId,
                'sourceId' => $sourceId,
            ]),
            // NOT decoration: the service splices device into the serving SQL as a raw predicate,
            // and null becomes "0", which matches nothing. A server has no user agent to target on.
            'device' => 'all',
        ];
    }

    /** @param array<string, mixed> $body */
    private function post(string $route, array $body): mixed
    {
        $config = ($this->config)();

        return $this->transport->post(
            $config->projectPath($route),
            Validate::compact($body),
            $config->flagTimeout
        );
    }

    /**
     * The value with the F30 type check against the default.
     *
     * @param array<array-key, mixed> $flag
     */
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

    /**
     * A null default names no type: it is the caller saying "absent", so any served value is
     * returned. An object default is JSON, as an array one is.
     */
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

    /**
     * The server's declared valueType decides when sent (F30 #3); the PHP type is checked as well,
     * so a malformed answer cannot pass as its declared type. Any JSON value is a json value (#4).
     */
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

    /** 408 is the gateway's timeout and 429 the service's capacity, so neither is a malformed request. */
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

    /**
     * A 401/403 is a misconfigured key that every later read repeats, so it is loud once per client
     * and quiet after, instead of one error per request that operators learn to filter.
     */
    private function failed(FlagError $error): FlagError
    {
        $config = ($this->config)();
        $logger = $config->logger();
        if ($error->kind === 'auth') {
            $message = sprintf(
                '[intempt] flag service rejected the credentials (%d) for %s, sourceId %s; '
                    . 'every flag returns its default until the API key is fixed',
                (int) $error->status,
                (string) $config->credentials,
                $config->sourceId ?? 'none'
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
