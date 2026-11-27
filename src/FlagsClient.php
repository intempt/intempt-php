<?php

/**
 * Copyright 2026 Intempt Technologies
 * Licensed under the Apache License, Version 2.0.
 */

declare(strict_types=1);

namespace Intempt;

/**
 * The flag surface of Intempt on its own transport, with no buffer, delivery or consent (F33). For
 * a backend that only checks flags. Takes the same options as Intempt; the tracking ones are unused.
 */
final class FlagsClient
{
    private Config $config;
    private readonly Transport $transport;
    private readonly Flags $flags;
    private bool $closed = false;

    /** @param array<string, mixed> $options */
    public function __construct(array $options)
    {
        $this->config = Config::resolve($options);
        $this->transport = new Transport($this->config, $this->config->credentials);
        $this->flags = new Flags($this->transport, fn (): Config => $this->config);
    }

    public function variation(string $key, FlagContext $context, mixed $defaultValue, bool $disableExposure = false): mixed
    {
        $this->assertOpen();

        return $this->flags->value($key, $context, $defaultValue, $disableExposure);
    }

    public function variationDetail(
        string $key,
        FlagContext $context,
        mixed $defaultValue,
        bool $disableExposure = false,
    ): FlagDetail {
        $this->assertOpen();

        return $this->flags->detail($key, $context, $defaultValue, $disableExposure);
    }

    public function boolVariation(string $key, FlagContext $context, bool $defaultValue, bool $disableExposure = false): bool
    {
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
     * @param array<array-key, mixed> $defaultValue
     * @return array<array-key, mixed>
     */
    public function jsonVariation(string $key, FlagContext $context, array $defaultValue, bool $disableExposure = false): array
    {
        $this->assertOpen();

        return $this->flags->json($key, $context, $defaultValue, $disableExposure);
    }

    public function allFlags(FlagContext $context): FlagMap
    {
        $this->assertOpen();

        return $this->flags->all($context);
    }

    /** Sends the flag exposures that allFlags() maps have queued; close() and exit send them too. */
    public function flush(): void
    {
        $this->flags->flush();
    }

    public function close(): void
    {
        $this->closed = true;
        $this->flags->close();
        $this->transport->close();
    }

    private function assertOpen(): void
    {
        if ($this->closed) {
            throw new IntemptConfigException(
                'Intempt flags client is closed. Calls after close() are not sent; create a new client.'
            );
        }
    }
}
