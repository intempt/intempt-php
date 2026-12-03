<?php

/**
 * Copyright 2026 Intempt Technologies
 * Licensed under the Apache License, Version 2.0.
 */

declare(strict_types=1);

namespace Intempt\Tests;

use Intempt\Config;
use Intempt\Intempt;
use Intempt\IntemptConfigException;
use Intempt\SourceTokenCredentials;

final class SourceTokenTest extends TestCase
{
    private const BIG_SOURCE = '1841503112918048768';

    private static function b64(string $json): string
    {
        return rtrim(strtr(base64_encode($json), '+/', '-_'), '=');
    }

    /** @param array<string, mixed> $claims */
    private static function tokenWith(array $claims): string
    {
        return self::b64('{"alg":"ES256"}') . '.' . self::b64((string) json_encode($claims)) . '.sigvalue';
    }

    private static function token(): string
    {
        return self::tokenWith(['org' => 'acme', 'project' => 'shop', 'source' => self::BIG_SOURCE]);
    }

    public function testReadsOrgProjectAndSourceFromThePayload(): void
    {
        $claims = SourceTokenCredentials::parseClaims(self::token());

        self::assertSame(['org' => 'acme', 'project' => 'shop', 'source' => self::BIG_SOURCE], $claims);
    }

    public function testKeepsANineteenDigitSourceExactAsAString(): void
    {
        $raw = self::b64('{"org":"a","project":"p","source":' . self::BIG_SOURCE . '}');

        $claims = SourceTokenCredentials::parseClaims('h.' . $raw . '.s');

        self::assertSame(self::BIG_SOURCE, $claims['source']);
    }

    public function testTrimsSurroundingWhitespace(): void
    {
        self::assertSame('acme', SourceTokenCredentials::parseClaims("  " . self::token() . "\n")['org']);
    }

    /** @return array<string, array{0: string}> */
    public static function malformed(): array
    {
        return [
            'empty' => [''],
            'one segment' => ['abc'],
            'two segments' => ['a.b'],
            'four segments' => ['a.b.c.d'],
            'empty signature' => ['a.' . self::b64('{}') . '.'],
            'payload not base64' => ['a.!!!.c'],
            'payload not json' => ['a.' . self::b64('not json') . '.c'],
            'payload a string' => ['a.' . self::b64('"text"') . '.c'],
            'payload null' => ['a.' . self::b64('null') . '.c'],
        ];
    }

    /** @dataProvider malformed */
    public function testRejectsAMalformedToken(string $token): void
    {
        $this->expectException(IntemptConfigException::class);
        SourceTokenCredentials::parseClaims($token);
    }

    /** @return array<string, array{0: string}> */
    public static function claimNames(): array
    {
        return ['org' => ['org'], 'project' => ['project'], 'source' => ['source']];
    }

    /** @dataProvider claimNames */
    public function testRejectsATokenWithoutTheClaim(string $claim): void
    {
        $claims = ['org' => 'acme', 'project' => 'shop', 'source' => self::BIG_SOURCE];
        unset($claims[$claim]);

        $this->expectException(IntemptConfigException::class);
        $this->expectExceptionMessage('"' . $claim . '"');
        SourceTokenCredentials::parseClaims(self::tokenWith($claims));
    }

    /** @dataProvider claimNames */
    public function testRejectsAnEmptyClaim(string $claim): void
    {
        $claims = ['org' => 'acme', 'project' => 'shop', 'source' => self::BIG_SOURCE];
        $claims[$claim] = ' ';

        $this->expectException(IntemptConfigException::class);
        $this->expectExceptionMessage('"' . $claim . '"');
        SourceTokenCredentials::parseClaims(self::tokenWith($claims));
    }

    public function testSendsTheTokenAsAuthorizationSource(): void
    {
        $token = self::token();

        self::assertSame('Source ' . $token, (new SourceTokenCredentials($token))->authorizationHeader());
    }

    public function testMasksTheTokenInEveryView(): void
    {
        $credentials = new SourceTokenCredentials(self::token());
        $views = [
            (string) $credentials,
            print_r($credentials, true),
            var_export($credentials, true),
            json_encode($credentials) ?: '',
        ];

        foreach ($views as $view) {
            self::assertStringNotContainsString('sigvalue', $view);
            self::assertStringNotContainsString(self::token(), $view);
        }
    }

    public function testIsNotSerialisable(): void
    {
        $this->expectException(IntemptConfigException::class);
        serialize(new SourceTokenCredentials(self::token()));
    }

    public function testConfigDerivesOrgProjectAndSourceFromTheToken(): void
    {
        $config = Config::resolve(['token' => self::token()]);

        self::assertSame('acme', $config->org);
        self::assertSame('shop', $config->project);
        self::assertSame(self::BIG_SOURCE, $config->sourceId);
        self::assertSame('Source ' . self::token(), $config->credentials->authorizationHeader());
    }

    public function testRejectsATokenTogetherWithAnApiKey(): void
    {
        $this->expectException(IntemptConfigException::class);
        $this->expectExceptionMessage('not both');
        Config::resolve(['token' => self::token(), 'apiKey' => self::API_KEY]);
    }

    public function testRejectsANonStringToken(): void
    {
        $this->expectException(IntemptConfigException::class);
        Config::resolve(['token' => 123]);
    }

    public function testTokenCannotBeChangedOnALiveClient(): void
    {
        $client = $this->client();

        $this->expectException(IntemptConfigException::class);
        $client->setConfig(['token' => self::token()]);
    }

    public function testTheLegacyPathStillUsesBasicAndItsOwnOrgProjectAndSource(): void
    {
        $config = $this->client()->config();

        self::assertSame(self::ORG, $config->org);
        self::assertSame(self::SOURCE, $config->sourceId);
        self::assertStringStartsWith('Basic ', $config->credentials->authorizationHeader());
        $this->expectException(IntemptConfigException::class);
        Config::resolve(['org' => 'a', 'project' => 'p']);
    }

    public function testInitWithOnlyATokenSendsSourceAuthorizationToTheTokenSourcePath(): void
    {
        $token = self::token();
        $client = new Intempt(['token' => $token, 'host' => self::server()->host(), 'scheme' => 'http']);

        $client->track('purchase', ['userId' => 'u1']);
        $client->close();

        $request = self::server()->requests()[0];
        self::assertSame('Source ' . $token, $request['headers']['authorization']);
        self::assertSame(
            sprintf('/v1/acme/projects/shop/sources/%s/track', self::BIG_SOURCE),
            $request['path']
        );
    }

    public function testInitAcceptsTheTokenAsTheOnlyArgument(): void
    {
        $client = new Intempt(self::token());

        self::assertSame('Source ' . self::token(), $client->config()->credentials->authorizationHeader());
        $client->close();
    }

    public function testInitRejectsAMalformedTokenString(): void
    {
        $this->expectException(IntemptConfigException::class);
        new Intempt('not-a-token');
    }
}
