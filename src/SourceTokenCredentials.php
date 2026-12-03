<?php

/**
 * Copyright 2026 Intempt Technologies
 * Licensed under the Apache License, Version 2.0.
 */

declare(strict_types=1);

namespace Intempt;

/**
 * A per-source client token, sent as `Authorization: Source <token>` and masked like an API key.
 *
 * The token is a signed JWT-like `<header>.<payload>.<signature>`. Only the payload is read, to
 * learn org/project/source for URL building. The signature is not checked: the server verifies it
 * on every request, and an SDK holding no key could not anyway.
 *
 * Held in a WeakMap for the same reason as ApiKeyCredentials: var_export() walks private properties.
 */
final class SourceTokenCredentials implements Credentials
{
    private static ?\WeakMap $headers = null;

    /** @var array{org: string, project: string, source: string} */
    private readonly array $claims;

    public function __construct(string $token)
    {
        $this->claims = self::parseClaims($token);
        self::$headers ??= new \WeakMap();
        self::$headers[$this] = 'Source ' . trim($token);
    }

    /**
     * @return array{org: string, project: string, source: string}
     */
    public static function parseClaims(string $token): array
    {
        $token = trim($token);
        if ($token === '') {
            throw new IntemptConfigException('Source token cannot be empty');
        }
        $segments = explode('.', $token);
        if (count($segments) !== 3 || in_array('', $segments, true)) {
            throw new IntemptConfigException(
                'Malformed source token: expected <header>.<payload>.<signature>'
            );
        }

        $payload = self::decodePayload($segments[1]);
        $claims = [];
        foreach (['org', 'project', 'source'] as $name) {
            $raw = $payload[$name] ?? null;
            // JSON_BIGINT_AS_STRING keeps a 64-bit source id exact; an int claim is stringified, never kept numeric.
            $value = is_int($raw) ? (string) $raw : $raw;
            if (!is_string($value) || trim($value) === '') {
                throw new IntemptConfigException(
                    sprintf('Malformed source token: claim "%s" is missing', $name)
                );
            }
            $claims[$name] = $value;
        }

        return $claims;
    }

    /** @return array<mixed> */
    private static function decodePayload(string $segment): array
    {
        $base64 = strtr($segment, '-_', '+/');
        $base64 .= str_repeat('=', (4 - strlen($base64) % 4) % 4);
        $json = base64_decode($base64, true);
        $payload = $json === false ? null : json_decode($json, true, 512, JSON_BIGINT_AS_STRING);
        if ($json === false || json_last_error() !== JSON_ERROR_NONE) {
            throw new IntemptConfigException('Malformed source token: payload is not base64url JSON');
        }
        if (!is_array($payload)) {
            throw new IntemptConfigException('Malformed source token: payload is not an object');
        }

        return $payload;
    }

    public function org(): string
    {
        return $this->claims['org'];
    }

    public function project(): string
    {
        return $this->claims['project'];
    }

    public function source(): string
    {
        return $this->claims['source'];
    }

    public function authorizationHeader(): string
    {
        return self::$headers[$this]
            ?? throw new IntemptConfigException('credentials were not initialised');
    }

    /** @return array<string, string> */
    public function __debugInfo(): array
    {
        return ['source' => $this->claims['source'], 'token' => '<redacted>'];
    }

    public function __toString(): string
    {
        return sprintf('SourceTokenCredentials(source=%s, token=<redacted>)', $this->claims['source']);
    }

    public function __serialize(): array
    {
        throw new IntemptConfigException('SourceTokenCredentials is not serialisable');
    }
}
