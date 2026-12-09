<?php

/**
 * Configuration resolution.
 *
 * Copyright 2026 Intempt Technologies
 * Licensed under the Apache License, Version 2.0.
 */

declare(strict_types=1);

namespace Intempt;

final class Config
{
    public const DEFAULT_HOST = 'api.intempt.com';

    /** Options fixed at construction because the curl handle is built once. */
    /** Options of the 4.x SDK, refused by name rather than ignored. */
    private const REMOVED = ['org', 'project', 'apiKey', 'sourceId', 'flagStream'];

    private const FIXED = [
        'token', 'batch', 'keepAlive',
        // The delivery policy holds it from construction, the same as the buffer.
        'onDeliveryFailure',
    ];

    public function __construct(
        /** The credential, never the raw token: print_r() or var_dump() of a Config must not leak it. */
        public readonly Credentials $credentials,
        public readonly string $host = self::DEFAULT_HOST,
        public readonly ?int $port = null,
        public readonly string $scheme = 'https',
        public readonly string $path = '',
        public readonly float $timeout = 10.0,
        public readonly bool $keepAlive = true,
        public readonly bool $debug = false,
        public readonly ?BatchOptions $batch = null,
        public readonly int $maxRequestEvents = 50,
        public readonly ?Logger $logger = null,
        /** @var (\Closure(DeliveryFailure): void)|null */
        public readonly ?\Closure $onDeliveryFailure = null,
        /** @var (\Closure(FlagError): void)|null */
        public readonly ?\Closure $onFlagError = null,
        /** Seconds. Flag reads and choose() sit on the render path, so they give up long before tracking does (S11). */
        public readonly float $flagTimeout = 2.0,
    ) {
    }

    /** `<path prefix>/v1/<route>`: the gateway resolves org, project and source from the token. */
    public function route(string $route): string
    {
        return $this->path . '/v1/' . $route;
    }

    public function baseUrl(): string
    {
        $port = $this->port !== null ? ':' . $this->port : '';

        return $this->scheme . '://' . $this->host . $port;
    }

    public function logger(): Logger
    {
        return $this->logger ?? new NullLogger();
    }

    /**
     * @param array<string, mixed> $options
     */
    public static function resolve(array $options): self
    {
        foreach (self::REMOVED as $name) {
            if (array_key_exists($name, $options)) {
                throw new IntemptConfigException(sprintf(
                    'Intempt: "%s" is no longer an option; init takes only the short source token',
                    $name
                ));
            }
        }
        $token = $options['token'] ?? null;
        if (!is_string($token)) {
            throw new IntemptConfigException('Intempt: "token" is required and must be a string');
        }
        $credentials = new SourceTokenCredentials($token);

        // Null means "not supplied, use the default". An explicit empty string
        // is a mistake and is refused rather than quietly becoming the default.
        $rawHost = $options['host'] ?? null;
        [$host, $port] = self::splitHost($rawHost ?? self::DEFAULT_HOST);

        $scheme = $options['scheme'] ?? 'https';
        if ($scheme !== 'http' && $scheme !== 'https') {
            throw new IntemptConfigException(sprintf('unsupported scheme "%s"', (string) $scheme));
        }

        $timeout = $options['timeout'] ?? 10.0;
        if (!is_int($timeout) && !is_float($timeout)) {
            throw new IntemptConfigException('timeout must be a positive number of seconds');
        }
        if ($timeout <= 0) {
            throw new IntemptConfigException('timeout must be a positive number of seconds');
        }

        $flagTimeout = self::flagTimeout($options['flagTimeout'] ?? 2.0);

        $maxRequestEvents = $options['maxRequestEvents'] ?? 50;
        if (!is_int($maxRequestEvents) || $maxRequestEvents < 1) {
            throw new IntemptConfigException('maxRequestEvents must be a positive integer');
        }

        $batch = $options['batch'] ?? null;
        if ($batch !== null && !$batch instanceof BatchOptions) {
            if (!is_array($batch)) {
                throw new IntemptConfigException('batch must be a BatchOptions or an array');
            }
            $batch = new BatchOptions(
                size: $batch['size'] ?? 50,
                flushMs: $batch['flushMs'] ?? 5_000,
                maxQueue: $batch['maxQueue'] ?? 10_000,
                flushOnExit: $batch['flushOnExit'] ?? true,
            );
        }

        $logger = $options['logger'] ?? null;
        if ($logger !== null && !$logger instanceof Logger) {
            throw new IntemptConfigException('logger must implement Intempt\\Logger');
        }

        return new self(
            credentials: $credentials,
            host: $host,
            port: $port,
            scheme: $scheme,
            path: $options['path'] ?? '',
            timeout: (float) $timeout,
            keepAlive: (bool) ($options['keepAlive'] ?? true),
            debug: (bool) ($options['debug'] ?? false),
            batch: $batch,
            maxRequestEvents: $maxRequestEvents,
            logger: $logger,
            onDeliveryFailure: self::hook($options, 'onDeliveryFailure'),
            onFlagError: self::hook($options, 'onFlagError'),
            flagTimeout: $flagTimeout,
        );
    }

    private static function flagTimeout(mixed $value): float
    {
        if ((!is_int($value) && !is_float($value)) || $value <= 0) {
            throw new IntemptConfigException('flagTimeout must be a positive number of seconds');
        }

        return (float) $value;
    }

    /** @param array<string, mixed> $options */
    private static function hook(array $options, string $name): ?\Closure
    {
        $hook = $options[$name] ?? null;
        if ($hook === null) {
            return null;
        }
        if (!is_callable($hook)) {
            throw new IntemptConfigException(sprintf('%s must be callable', $name));
        }

        return \Closure::fromCallable($hook);
    }

    /**
     * Apply a patch to a live client's config.
     *
     * The fixed options are refused rather than ignored. Accepting them silently
     * left a caller believing they had changed something that never moved.
     *
     * @param array<string, mixed> $patch
     */
    public function merge(array $patch): self
    {
        foreach (self::FIXED as $name) {
            if (array_key_exists($name, $patch)) {
                throw new IntemptConfigException(sprintf(
                    'setConfig: "%s" is fixed at construction because the connection is '
                    . 'built once. Pass it to the constructor instead.',
                    $name
                ));
            }
        }

        $host = $this->host;
        $port = $this->port;
        if (array_key_exists('host', $patch)) {
            // A new host with no port must clear the old one, or the next
            // request goes to new-host:old-port, a pair nobody asked for.
            [$host, $port] = self::splitHost($patch['host']);
        }

        $scheme = $patch['scheme'] ?? $this->scheme;
        if ($scheme !== 'http' && $scheme !== 'https') {
            throw new IntemptConfigException(sprintf('unsupported scheme "%s"', (string) $scheme));
        }

        $timeout = $patch['timeout'] ?? $this->timeout;
        if ((!is_int($timeout) && !is_float($timeout)) || $timeout <= 0) {
            throw new IntemptConfigException('timeout must be a positive number of seconds');
        }

        return new self(
            credentials: $this->credentials,
            host: $host,
            port: $port,
            scheme: $scheme,
            path: $patch['path'] ?? $this->path,
            timeout: (float) $timeout,
            keepAlive: $this->keepAlive,
            debug: (bool) ($patch['debug'] ?? $this->debug),
            batch: $this->batch,
            maxRequestEvents: $patch['maxRequestEvents'] ?? $this->maxRequestEvents,
            logger: $patch['logger'] ?? $this->logger,
            onDeliveryFailure: $this->onDeliveryFailure,
            onFlagError: array_key_exists('onFlagError', $patch)
                ? self::hook($patch, 'onFlagError')
                : $this->onFlagError,
            flagTimeout: self::flagTimeout($patch['flagTimeout'] ?? $this->flagTimeout),
        );
    }

    /**
     * Accept `host` or `host:port`.
     *
     * The port is validated rather than assumed: an unparseable or zero port
     * would otherwise reach curl and fail with something unrecognisable.
     *
     * @return array{0: string, 1: int|null}
     */
    private static function splitHost(mixed $host): array
    {
        if (!is_string($host) || trim($host) === '') {
            throw new IntemptConfigException('host must not be empty');
        }
        $host = trim($host);
        $parts = explode(':', $host, 2);
        $hostname = $parts[0];
        if ($hostname === '') {
            throw new IntemptConfigException('host must not be empty');
        }
        if (!isset($parts[1]) || $parts[1] === '') {
            return [$hostname, null];
        }
        if (!ctype_digit($parts[1])) {
            throw new IntemptConfigException(sprintf('invalid port in host: %s', $host));
        }
        $port = (int) $parts[1];
        if ($port <= 0 || $port > 65535) {
            throw new IntemptConfigException(sprintf('invalid port in host: %s', $host));
        }

        return [$hostname, $port];
    }
}
