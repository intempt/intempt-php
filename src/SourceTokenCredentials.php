<?php

/**
 * Copyright 2026 Intempt Technologies
 * Licensed under the Apache License, Version 2.0.
 */

declare(strict_types=1);

namespace Intempt;

/**
 * The per-source short token (24 chars of lowercase Crockford base32, C-7.2b), sent as
 * `Authorization: Source <token>` and masked in every dump.
 *
 * Held in a WeakMap, not on the object: var_export() walks private properties, a WeakMap entry is
 * out of reach of every reflection-based printer and is collected with the object.
 */
final class SourceTokenCredentials implements Credentials
{
    private const PATTERN = '/^[0-9a-hjkmnp-tv-z]{24}\z/';

    private static ?\WeakMap $headers = null;

    public function __construct(string $token)
    {
        $token = trim($token);
        if (preg_match(self::PATTERN, $token) !== 1) {
            throw new IntemptConfigException(
                'Intempt: "token" must be the 24-character source token created with the source '
                . '(lowercase letters and digits, no dots)'
            );
        }
        self::$headers ??= new \WeakMap();
        self::$headers[$this] = 'Source ' . $token;
    }

    public function authorizationHeader(): string
    {
        return self::$headers[$this]
            ?? throw new IntemptConfigException('credentials were not initialised');
    }

    /** @return array<string, string> */
    public function __debugInfo(): array
    {
        return ['token' => '<redacted>'];
    }

    public function __toString(): string
    {
        return 'SourceTokenCredentials(token=<redacted>)';
    }

    public function __serialize(): array
    {
        throw new IntemptConfigException('SourceTokenCredentials is not serialisable');
    }
}
