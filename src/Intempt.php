<?php

/**
 * The public client.
 *
 * Copyright 2026 Intempt Technologies
 * Licensed under the Apache License, Version 2.0.
 */

declare(strict_types=1);

namespace Intempt;

final class Intempt
{
    public const VERSION = Version::SDK;

    /** Reserved event name the platform interprets as an identity write. */
    public const IDENTIFY_EVENT = 'Identify';

    /**
     * Reserved names the platform recognises for commerce reporting. The only
     * reason this namespace exists is to encode them so callers cannot typo them.
     */
    public const COMMERCE_EVENTS = [
        'productViewed' => 'Product viewed',
        'addedToCart' => 'Added to cart',
        'ordered' => 'Product ordered',
    ];

    public readonly Consent $consent;
    public readonly Ecommerce $ecommerce;

    private Config $config;
    private readonly Transport $transport;
    private ?Buffer $buffer = null;
    private readonly Delivery $delivery;
    private bool $optedIn = true;
    private bool $closed = false;
    private readonly Flags $flags;
    private readonly Choose $choose;

    /** @param array<string, mixed>|string $options A config array, or a per-source token. */
    public function __construct(array|string $options)
    {
        $this->config = Config::resolve(is_string($options) ? ['token' => $options] : $options);
        $this->transport = new Transport($this->config, $this->config->credentials);
        $this->delivery = new Delivery(
            $this->config->logger(),
            onFailure: $this->config->onDeliveryFailure,
        );

        if ($this->config->batch !== null) {
            $this->buffer = new Buffer(
                $this->config->batch,
                $this->config->maxRequestEvents,
                $this->config->logger(),
                fn (array $events) => $this->send($events),
                delivery: $this->delivery,
            );
        }

        $this->flags = new Flags($this->transport, fn (): Config => $this->config);
        $this->choose = new Choose($this->transport, fn (): Config => $this->config);
        $this->consent = new Consent($this);
        $this->ecommerce = new Ecommerce($this);
    }

    // -- data in ----------------------------------------------------------

    /**
     * True when the event was accepted: queued in batch mode, answered 2xx in direct mode. False
     * when opted out or when delivery failed; the failure itself reaches `onDeliveryFailure`.
     * Throws only for a caller mistake (bad name, no identifier, closed client).
     *
     * @param array<string, mixed> $options
     */
    public function track(string $event, array $options = []): bool
    {
        $this->assertEventName($event, 'track');
        Validate::identifier($options, 'track');

        return $this->submit([$this->buildEvent($event, $options)]);
    }

    /**
     * Send many events, chunked so one oversized call is not one oversized request.
     *
     * True when every event was accepted, as for track().
     *
     * @param list<array<string, mixed>> $events
     */
    public function trackBatch(array $events): bool
    {
        if ($events === []) {
            return true;
        }

        $wire = [];
        foreach ($events as $index => $item) {
            if (!is_array($item)) {
                throw new IntemptConfigException(
                    sprintf('trackBatch[%d]: each event must be an array', $index)
                );
            }
            $name = $item['event'] ?? null;
            $this->assertEventName($name, sprintf('trackBatch[%d]', $index));
            Validate::identifier($item, sprintf('trackBatch[%d]', $index));
            unset($item['event']);
            $wire[] = $this->buildEvent((string) $name, $item);
        }

        if ($this->buffer !== null || !$this->isOptedIn()) {
            return $this->submit($wire);
        }

        $accepted = true;
        foreach (Validate::chunk($wire, $this->config->maxRequestEvents) as $group) {
            $accepted = $this->deliverNow($group) && $accepted;
        }

        return $accepted;
    }

    /** @param array<string, mixed> $options */
    public function identify(array $options): bool
    {
        Validate::identifier($options, 'identify');
        $event = $options['event'] ?? null;
        $traits = $options['traits'] ?? null;
        unset($options['event'], $options['traits']);
        $options['userAttributes'] = $traits;

        return $this->submit([$this->buildEvent($this->reservedName($event, 'identify'), $options)]);
    }

    /** @param array<string, mixed> $options */
    public function group(array $options): bool
    {
        Validate::nonBlank($options['accountId'] ?? null, 'group', 'accountId');
        $event = $options['event'] ?? null;
        $attributes = $options['attributes'] ?? null;
        unset($options['event'], $options['attributes']);
        $options['accountAttributes'] = $attributes;

        return $this->submit([$this->buildEvent($this->reservedName($event, 'group'), $options)]);
    }

    // -- decisions out ----------------------------------------------------

    /**
     * Product recommendations from a feed.
     *
     * @param array<string, mixed> $options
     */
    public function recommend(array $options): mixed
    {
        $this->assertOpen();
        $feedId = Validate::nonBlank($options['feedId'] ?? null, 'recommend', 'feedId');
        $fields = $options['fields'] ?? null;
        if (!is_array($fields) || $fields === []) {
            throw new IntemptConfigException('recommend: fields must be a non-empty array');
        }
        $limit = $options['limit'] ?? null;
        if ($limit !== null && (!is_int($limit) || $limit < 1)) {
            throw new IntemptConfigException('recommend: limit must be a positive integer');
        }

        $userId = $options['userId'] ?? null;
        $accountId = $options['accountId'] ?? null;
        // The feeds API resolves a single {id, type} entity, so exactly one.
        if (Validate::present($userId) && Validate::present($accountId)) {
            throw new IntemptConfigException(
                'recommend: pass userId or accountId, not both — the feeds API resolves '
                . 'a single entity'
            );
        }
        if (Validate::present($userId)) {
            $identity = ['id' => $userId, 'type' => 'user'];
        } elseif (Validate::present($accountId)) {
            $identity = ['id' => $accountId, 'type' => 'account'];
        } else {
            throw new IntemptConfigException('recommend: one of userId or accountId is required');
        }

        $body = Validate::compact($identity + [
            'fields' => array_values($fields),
            'limit' => $limit,
            'productId' => $options['productId'] ?? null,
            'sourceId' => $this->config->sourceId !== null ? (string) $this->config->sourceId : null,
        ]);

        return $this->transport->post(
            $this->config->projectPath('/feeds/' . rawurlencode($feedId) . '/data'),
            $body
        );
    }

    // -- flags -------------------------------------------------------------

    /**
     * The flag's value for this person, or $defaultValue. Reads `/flags/evaluate`, which records the
     * exposure; `$disableExposure` reads `/flags/all` for this one key instead, which records
     * nothing. Never throws for a bad key, an unanswerable context or a failed call (S11); see
     * variationDetail() for why the default came back. Experiments and personalizations are read
     * with choose().
     */
    public function variation(
        string $key,
        FlagContext $context,
        mixed $defaultValue,
        bool $disableExposure = false,
    ): mixed {
        $this->assertOpen();

        return $this->flags->value($key, $context, $defaultValue, $disableExposure);
    }

    /** The value plus the server's reason, variationId, valueType, rule and variant (F6), or the error code. */
    public function variationDetail(
        string $key,
        FlagContext $context,
        mixed $defaultValue,
        bool $disableExposure = false,
    ): FlagDetail {
        $this->assertOpen();

        return $this->flags->detail($key, $context, $defaultValue, $disableExposure);
    }

    /**
     * Every flag served to this person, in one call to `/flags/all`, which records nothing. The
     * first read of each served key from the returned map records its exposure; see FlagMap.
     */
    public function allFlags(FlagContext $context): FlagMap
    {
        $this->assertOpen();

        return $this->flags->all($context);
    }

    /** A served value of another type returns the default, never a coercion: (bool) 'false' is true. */
    public function boolVariation(
        string $key,
        FlagContext $context,
        bool $defaultValue,
        bool $disableExposure = false,
    ): bool {
        return $this->variation($key, $context, $defaultValue, $disableExposure);
    }

    public function stringVariation(
        string $key,
        FlagContext $context,
        string $defaultValue,
        bool $disableExposure = false,
    ): string {
        return $this->variation($key, $context, $defaultValue, $disableExposure);
    }

    public function numberVariation(
        string $key,
        FlagContext $context,
        int|float $defaultValue,
        bool $disableExposure = false,
    ): int|float {
        return $this->variation($key, $context, $defaultValue, $disableExposure);
    }

    /**
     * Any JSON value: an object decodes to an associative array, as every body the SDK reads does.
     * Typed against the default like the other calls: an array default accepts any JSON value unless
     * the server declares another valueType, a scalar default only its own type, null anything. A
     * flag that serves null returns the default.
     */
    public function jsonVariation(
        string $key,
        FlagContext $context,
        mixed $defaultValue,
        bool $disableExposure = false,
    ): mixed {
        $this->assertOpen();

        return $this->flags->json($key, $context, $defaultValue, $disableExposure);
    }

    /**
     * Returns immediately.
     *
     * Present so the cross-SDK surface is the same everywhere. Evaluation here is remote; the F15
     * cache only remembers answers the server gave, so there is nothing to load or wait for.
     *
     * @deprecated Nothing to wait for; removed in the next major (Beso, 2026-12-01), in every SDK.
     */
    public function waitForInitialization(?int $timeoutMs = null): void
    {
        // $timeoutMs is accepted and ignored on purpose: there is no ruleset to load a timeout could
        // bound. Stated because PHPStan L5 does not report an unused parameter.
        unset($timeoutMs);

        $this->assertOpen();
    }

    // -- experiences -------------------------------------------------------

    /**
     * Experiments and personalizations served to this person, from `/optimization/choose-api`.
     *
     * Pass `$names` and/or `$groups`: with neither, every eligible API experience is evaluated, and
     * so exposed, on every call. `$disableExposure` evaluates without recording an exposure or
     * spending a `once` gate. Bounded by flagTimeout (D19). A failed call returns [] and logs; a bad
     * context or name raises IntemptConfigException.
     *
     * @param list<string>|null $names
     * @param list<string>|null $groups
     * @return list<Choice>
     */
    public function choose(
        ChooseContext $context,
        ?array $names = null,
        ?array $groups = null,
        bool $disableExposure = false,
    ): array {
        $this->assertOpen();

        return $this->choose->choose($context, $names, $groups, $disableExposure);
    }

    // -- privacy ----------------------------------------------------------

    public function optIn(): void
    {
        $this->optedIn = true;
    }

    /**
     * Suppress all outbound tracking writes: track, batch and commerce. Consent
     * is still sent, so a withdrawal reaches the server (ruling D-5).
     *
     * recommend() is unaffected — it sends an identifier the caller already
     * holds and returns a decision rather than storing anything.
     *
     * Already-buffered events are discarded at once (SDK-API-CONTRACT optOut, Beso 2026-12-01),
     * so an optIn before the next flush does not send them. The send-time gate stays as the
     * backstop for a batch already in flight.
     */
    public function optOut(): void
    {
        $this->optedIn = false;
        $discarded = $this->buffer?->discard() ?? 0;
        if ($discarded > 0) {
            $this->config->logger()->warning(sprintf(
                '[intempt] opted out; discarding %d buffered event(s) rather than sending',
                $discarded
            ));
        }
    }

    public function isOptedIn(): bool
    {
        return $this->optedIn && !$this->closed;
    }

    public function hasOptedOut(): bool
    {
        return !$this->isOptedIn();
    }

    // -- config -----------------------------------------------------------

    /** @param array<string, mixed> $patch */
    public function setConfig(array $patch): void
    {
        $this->config = $this->config->merge($patch);
        $this->transport->setConfig($this->config);
    }

    public function config(): Config
    {
        return $this->config;
    }

    public function buffered(): int
    {
        return $this->buffer?->size() ?? 0;
    }

    // -- lifecycle --------------------------------------------------------

    /**
     * Drain the buffer and say how many events were sent and how many failed. Events kept because
     * the server was unreachable are in neither count; the counts are 0/0 when batching is off.
     * Also sends the flag exposures that allFlags() maps have queued, which the counts leave out.
     *
     * @return array{sent: int, failed: int}
     */
    public function flush(): array
    {
        $result = $this->buffer?->flush() ?? ['sent' => 0, 'failed' => 0];
        $this->flags->flush();

        return $result;
    }

    /**
     * Flush, then release the connection. The client is unusable after. This is the SDK's shutdown:
     * anything still buffered when the close budget runs out counts as failed.
     *
     * @return array{sent: int, failed: int}
     */
    public function close(): array
    {
        if ($this->closed) {
            return ['sent' => 0, 'failed' => 0];
        }
        $result = $this->buffer?->close() ?? ['sent' => 0, 'failed' => 0];
        $this->closed = true;
        $this->flags->close();
        $this->transport->close();

        return $result;
    }

    // -- internals --------------------------------------------------------

    /** @internal */
    public function transport(): Transport
    {
        return $this->transport;
    }

    /** @internal */
    public function assertOpen(): void
    {
        if ($this->closed) {
            throw new IntemptConfigException(
                'Intempt client is closed. Calls after close() are not sent; create a new client.'
            );
        }
    }

    private function assertEventName(mixed $event, string $method): void
    {
        if (!is_string($event) || trim($event) === '') {
            throw new IntemptConfigException(sprintf('%s: event name is required', $method));
        }
        if (strtolower(trim($event)) === strtolower(self::IDENTIFY_EVENT)) {
            throw new IntemptConfigException(sprintf(
                '%s: "%s" is reserved; use identify() or group()',
                $method,
                $event
            ));
        }
    }

    private function reservedName(mixed $event, string $method): string
    {
        if ($event === null) {
            return self::IDENTIFY_EVENT;
        }

        return Validate::nonBlank($event, $method, 'event');
    }

    private function trackPath(): string
    {
        $sourceId = $this->config->sourceId;
        if ($sourceId !== null && $sourceId !== '') {
            return $this->config->projectPath('/sources/' . rawurlencode($sourceId) . '/track');
        }

        return $this->config->projectPath('/track');
    }

    /**
     * @param array<string, mixed> $options
     *
     * @return array<string, mixed>
     */
    private function buildEvent(string $name, array $options): array
    {
        $raw = $options['timestamp'] ?? null;
        $item = Validate::compact([
            'eventId' => Validate::uuid4(),
            'timestamp' => $raw !== null ? Validate::timestamp($raw) : Validate::nowMs(),
            'profileId' => $options['profileId'] ?? null,
            'userId' => $options['userId'] ?? null,
            'accountId' => $options['accountId'] ?? null,
            'data' => Validate::jsonDates($options['properties'] ?? null),
            'userAttributes' => Validate::jsonDates($options['userAttributes'] ?? null),
            'accountAttributes' => Validate::jsonDates($options['accountAttributes'] ?? null),
        ]);

        return ['name' => $name, 'payload' => [$item]];
    }

    /**
     * One event carrying several payload items, one per line.
     *
     * Each line gets its own eventId: payload items of one request that share an
     * eventId are stored as one row, so the 1.x shared id collapsed a
     * multi-product order to one line (INT-5410).
     *
     * @param array<string, mixed>       $ids
     * @param list<array<string, mixed>> $lines
     *
     * @internal
     */
    public function trackLines(string $name, array $ids, array $lines): void
    {
        $raw = $ids['timestamp'] ?? null;
        $millis = $raw !== null ? Validate::timestamp($raw) : Validate::nowMs();

        $payload = [];
        foreach ($lines as $line) {
            $payload[] = Validate::compact([
                'eventId' => Validate::uuid4(),
                'timestamp' => $millis,
                'profileId' => $ids['profileId'] ?? null,
                'userId' => $ids['userId'] ?? null,
                'accountId' => $ids['accountId'] ?? null,
                'data' => $line,
            ]);
        }

        $this->submit([['name' => $name, 'payload' => $payload]]);
    }

    /** @param list<array<string, mixed>> $events */
    private function submit(array $events): bool
    {
        // A closed client throws; an opted-out client returns quietly. Silently
        // discarding a write after close is how events get lost without anyone
        // being told.
        $this->assertOpen();
        if (!$this->isOptedIn()) {
            return false;
        }
        if ($events === []) {
            return true;
        }
        if ($this->buffer !== null) {
            $accepted = true;
            foreach ($events as $event) {
                $accepted = $this->buffer->enqueue($event) && $accepted;
            }

            return $accepted;
        }

        return $this->deliverNow($events);
    }

    /**
     * Direct mode: the same policy as the buffer, but with no queue a request that never reached
     * the server is dropped and reported rather than kept (CONTRACT-R2 §S1.5).
     *
     * @param list<array<string, mixed>> $events
     */
    private function deliverNow(array $events): bool
    {
        return $this->delivery->deliver(fn () => $this->send($events), $events, false)
            === Delivery::SENT;
    }

    /**
     * Consent follows the delivery table too (CONTRACT-R2 §S1): one resend on 503/429, never a throw.
     *
     * @param array<string, mixed> $body
     *
     * @internal
     */
    public function deliverRecord(string $path, array $body): bool
    {
        return $this->delivery->deliver(
            fn () => $this->transport->post($path, $body),
            [$body],
            false
        ) === Delivery::SENT;
    }

    /**
     * Post one request. Also the buffer's send callback.
     *
     * The opt-out gate is repeated here because the buffer calls this directly.
     * Without it, events captured before optOut() are still transmitted by a
     * later flush(), close() or the shutdown hook.
     *
     * @param list<array<string, mixed>> $events
     */
    private function send(array $events): void
    {
        if (!$this->isOptedIn()) {
            $this->config->logger()->warning(sprintf(
                '[intempt] opted out; discarding %d buffered event(s) rather than sending',
                count($events)
            ));

            return;
        }
        $this->transport->post($this->trackPath(), ['track' => $events]);
    }
}
