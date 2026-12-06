<?php

/**
 * Init takes only the 24-char short source token (C-7.2b); every other credential is refused.
 *
 * Copyright 2026 Intempt Technologies
 * Licensed under the Apache License, Version 2.0.
 */

declare(strict_types=1);

namespace Intempt\Tests;

use Intempt\Config;
use Intempt\Intempt;
use Intempt\IntemptConfigException;
use Intempt\SourceTokenCredentials;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase as Base;

final class ShortTokenTest extends Base
{
    /** @return array<string, array{mixed}> */
    public static function badTokens(): array
    {
        return [
            '23 chars' => ['abcdefghjkmnpqrstvwxyz0'],
            '25 chars' => ['abcdefghjkmnpqrstvwxyz012'],
            'uppercase' => ['ABCDEFGHJKMNPQRSTVWXYZ01'],
            'letter i' => ['abcdefghjkmnpqrstvwxyzi1'],
            'letter l' => ['abcdefghjkmnpqrstvwxyzl1'],
            'letter o' => ['abcdefghjkmnpqrstvwxyzo1'],
            'letter u' => ['abcdefghjkmnpqrstvwxyzu1'],
            'with a dot' => ['abcdefghjkmn.qrstvwxyz01'],
            'long a.b.c token' => ['eyJhbGciOiJIUzI1NiJ9.eyJvcmciOiJhIn0.c2lnbmF0dXJl'],
            'api key' => ['pfx0123456789abcdef.sec0123456789abcdef'],
            'empty' => [''],
            'blank' => ['   '],
            'not a string' => [12345],
        ];
    }

    #[DataProvider('badTokens')]
    public function testRefusesAnythingButTheShortToken(mixed $token): void
    {
        $this->expectException(IntemptConfigException::class);
        Config::resolve(['token' => $token]);
    }

    public function testAcceptsABareStringAndTrimsIt(): void
    {
        $client = new Intempt('  ' . TestCase::TOKEN . "\n");

        self::assertSame('Source ' . TestCase::TOKEN, $client->config()->credentials->authorizationHeader());
    }

    public function testAcceptsTheTokenOption(): void
    {
        self::assertSame(
            'Source ' . TestCase::TOKEN,
            Config::resolve(['token' => TestCase::TOKEN])->credentials->authorizationHeader()
        );
    }

    public function testTokenIsRequired(): void
    {
        $this->expectException(IntemptConfigException::class);
        Config::resolve([]);
    }

    /** @return array<string, array{string, mixed}> */
    public static function removedOptions(): array
    {
        return [
            'org' => ['org', 'acme'],
            'project' => ['project', 'web'],
            'apiKey' => ['apiKey', 'pfx.sec'],
            'sourceId' => ['sourceId', '1841503112918048768'],
            'flagStream' => ['flagStream', true],
        ];
    }

    #[DataProvider('removedOptions')]
    public function testRefusesRemovedOptionsLoudly(string $name, mixed $value): void
    {
        try {
            Config::resolve(['token' => TestCase::TOKEN, $name => $value]);
            self::fail('expected IntemptConfigException');
        } catch (IntemptConfigException $e) {
            self::assertStringContainsString('"' . $name . '"', $e->getMessage());
            self::assertStringNotContainsString(TestCase::TOKEN, $e->getMessage());
        }
    }

    public function testNoCredentialClassOtherThanTheShortTokenExists(): void
    {
        self::assertFalse(class_exists('Intempt\\ApiKeyCredentials'));
        self::assertFalse(method_exists(SourceTokenCredentials::class, 'parseClaims'));
    }

    public function testTheTokenNeverAppearsInAnyDump(): void
    {
        $client = new Intempt(TestCase::TOKEN);
        $credentials = $client->config()->credentials;

        foreach ([
            print_r($credentials, true),
            print_r($client, true),
            print_r($client->config(), true),
            var_export($credentials, true),
            (string) $credentials,
            json_encode($credentials, JSON_THROW_ON_ERROR),
            $this->dump($client->config()),
        ] as $text) {
            self::assertStringNotContainsString(TestCase::TOKEN, $text);
        }
    }

    public function testCredentialsAreNotSerialisable(): void
    {
        $this->expectException(IntemptConfigException::class);
        serialize((new Intempt(TestCase::TOKEN))->config()->credentials);
    }

    public function testErrorMessagesNeverEchoTheRejectedValue(): void
    {
        try {
            Config::resolve(['token' => 'pfx0123456789abcdef.sec0123456789abcdef']);
            self::fail('expected IntemptConfigException');
        } catch (IntemptConfigException $e) {
            self::assertStringNotContainsString('sec0123456789abcdef', $e->getMessage());
        }
    }

    public function testRoutesAreHostPathPrefixPlusV1Route(): void
    {
        $config = Config::resolve(['token' => TestCase::TOKEN, 'path' => '/gw']);

        self::assertSame('/gw/v1/track', $config->route('track'));
        self::assertSame('/v1/choose', Config::resolve(['token' => TestCase::TOKEN])->route('choose'));
    }

    private function dump(mixed $value): string
    {
        ob_start();
        var_dump($value);

        return (string) ob_get_clean();
    }
}
