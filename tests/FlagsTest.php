<?php

/**
 * Flag reads ride on POST /v1/choose (F32) and the request they carry.
 *
 * Asserted on the REQUEST, not only on a canned reply: `device => 'all'` could once be deleted with
 * the suite green while every flag in production read its default, because the service turns a null
 * device into the SQL predicate "0" and matches nothing. See docs/TESTING.md: the socket is the point.
 *
 * Copyright 2026 Intempt Technologies
 * Licensed under the Apache License, Version 2.0.
 */

declare(strict_types=1);

namespace Intempt\Tests;

use Intempt\FlagContext;
use Intempt\FlagMap;

final class FlagsTest extends TestCase
{
    private function context(): FlagContext
    {
        return new FlagContext(userId: 'u-1', profileId: 'p-1');
    }

    /** @param array<string, array<string, mixed>> $flags */
    private function expectFlags(array $flags): void
    {
        self::server()->expect(200, json_encode(['choices' => [], 'flags' => $flags], JSON_THROW_ON_ERROR));
    }

    /** @param array<string, mixed> $flag */
    private function expectFlag(string $key, array $flag): void
    {
        $this->expectFlags([$key => $flag]);
    }

    /** @return array<string, mixed> */
    private function sentBody(int $index = 0): array
    {
        $body = self::server()->requests()[$index]['body'];
        self::assertIsArray($body);

        return $body;
    }

    // -- variation reads /v1/choose -------------------------------------------

    public function testVariationSendsTheIdentificationTheDeviceAndExposureFalseAndNothingElse(): void
    {
        $this->expectFlag('checkout_v2', ['value' => 'x']);
        $this->client()->variation('checkout_v2', $this->context(), 'x');

        $request = self::server()->requests()[0];
        self::assertSame('POST', $request['method']);
        self::assertSame('/v1/choose', $request['path']);
        self::assertSame([
            'identification' => [
                'userId' => 'u-1',
                'profileId' => 'p-1',
            ],
            'device' => 'all',
            'exposure' => false,
        ], $this->sentBody());
    }

    public function testNoIdentificationSourceIdIsSent(): void
    {
        $this->expectFlag('k', ['value' => 'x']);
        $this->client()->variation('k', $this->context(), 'x');

        self::assertArrayNotHasKey('sourceId', $this->sentBody()['identification']);
    }

    public function testAnAbsentIdentifierIsOmittedRatherThanSentAsNull(): void
    {
        $this->expectFlag('k', ['value' => 'x']);
        $this->client()->variation('k', new FlagContext(userId: 'u-1'), 'x');

        self::assertSame(['userId' => 'u-1'], $this->sentBody()['identification']);
    }

    public function testTheSessionIdIsSentTopLevel(): void
    {
        $this->expectFlag('k', ['value' => 'x']);
        $this->client()->variation('k', new FlagContext(userId: 'u-1', sessionId: 'sess-9'), 'x');

        self::assertSame('sess-9', $this->sentBody()['sessionId']);
    }

    public function testEveryFlagReadIsOneChooseRequestAndNothingElse(): void
    {
        $this->expectFlag('k', ['value' => 'x']);
        $client = $this->client();
        $client->variation('k', $this->context(), 'x');
        $client->variationDetail('k', $this->context(), 'x', disableExposure: true);
        $client->allFlags($this->context());

        foreach (self::server()->requests() as $request) {
            self::assertSame('/v1/choose', $request['path']);
        }
        self::assertCount(3, self::server()->requests());
    }

    public function testReturnsTheServedValue(): void
    {
        $this->expectFlag('checkout_v2', ['value' => true, 'reason' => 'targeted']);

        self::assertTrue($this->client()->variation('checkout_v2', $this->context(), false));
    }

    public function testReturnsTheDefaultWhenNothingWasServed(): void
    {
        $this->expectFlag('checkout_v2', ['value' => null, 'reason' => 'not_targeted']);

        self::assertSame('fallback', $this->client()->variation('checkout_v2', $this->context(), 'fallback'));
    }

    public function testReturnsTheDefaultWhenTheKeyIsNotInTheAnswer(): void
    {
        $this->expectFlag('other', ['value' => 1]);

        self::assertSame('safe', $this->client()->variation('never_created', $this->context(), 'safe'));
    }

    public function testReturnsTheDefaultWhenTheServiceFails(): void
    {
        self::server()->expect(500, '{}');

        self::assertSame('safe', $this->client()->variation('k', $this->context(), 'safe'));
    }

    // -- disableExposure ------------------------------------------------------

    public function testDisableExposureReadsTheSameRouteAndRecordsNoExposure(): void
    {
        $this->expectFlags(['other' => ['value' => 1], 'k' => ['value' => 'v', 'variationId' => 5]]);
        $client = $this->client();
        $value = $client->variation(
            'k',
            new FlagContext(userId: 'u-1', sessionId: 'sess-9'),
            'd',
            disableExposure: true
        );
        $client->flush();

        self::assertSame('v', $value);
        self::assertCount(1, self::server()->requests());
        self::assertSame('/v1/choose', self::server()->requests()[0]['path']);
        self::assertSame([
            'identification' => ['userId' => 'u-1'],
            'device' => 'all',
            'sessionId' => 'sess-9',
            'exposure' => false,
        ], $this->sentBody());
    }

    public function testDisableExposureFalseIsTheSameAsOmittingIt(): void
    {
        $this->expectFlag('k', ['value' => 'v', 'variationId' => 5]);
        $client = $this->client();
        $client->variation('k', $this->context(), 'd', disableExposure: false);
        $client->flush();

        self::assertSame(
            ['/v1/choose', '/v1/expose'],
            array_map(static fn (array $r): string => $r['path'], self::server()->requests())
        );
    }

    // -- allFlags -------------------------------------------------------------

    public function testAllFlagsMapsKeyToValue(): void
    {
        $this->expectFlags([
            'a' => ['value' => 1],
            'b' => ['value' => null, 'reason' => 'off'],
            '' => ['value' => 'blank key'],
            'c' => 'not an object',
        ]);
        $flags = $this->client()->allFlags(new FlagContext(userId: 'u-1', sessionId: 'sess-9'));

        self::assertInstanceOf(FlagMap::class, $flags);
        self::assertSame(['a' => 1, 'b' => null], $flags->toArray());
        self::assertSame('/v1/choose', self::server()->requests()[0]['path']);
        self::assertSame([
            'identification' => ['userId' => 'u-1'],
            'device' => 'all',
            'sessionId' => 'sess-9',
            'exposure' => false,
        ], $this->sentBody());
    }

    public function testAcceptsEveryCharacterTheServiceAllows(): void
    {
        $this->expectFlag('Checkout_v2-B9', ['value' => 'served']);

        self::assertSame('served', $this->client()->variation('Checkout_v2-B9', $this->context(), 'x'));
    }

    public function testAcceptsAProfileOnlyContext(): void
    {
        $this->expectFlag('k', ['value' => 'served']);

        self::assertSame('served', $this->client()->variation('k', new FlagContext(profileId: 'p-1'), 'x'));
        self::assertSame(['profileId' => 'p-1'], $this->sentBody()['identification']);
    }

    public function testThereIsNoAccountIdParameter(): void
    {
        // An account-only identification satisfies neither branch the service resolves, so the
        // parameter is removed rather than ignored; re-adding it turns this red.
        $this->expectException(\Error::class);
        // @phpstan-ignore-next-line -- asserting the parameter does NOT exist is the point
        new FlagContext(accountId: 'a-1');
    }

    public function testWaitForInitializationReturnsImmediately(): void
    {
        $this->client()->waitForInitialization(5000);

        self::assertCount(0, self::server()->requests());
    }
}
