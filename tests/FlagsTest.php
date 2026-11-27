<?php

/**
 * The flag routes (F32) and the request each one carries.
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

    private function path(string $route): string
    {
        return sprintf('/v1/%s/projects/%s%s', self::ORG, self::PROJECT, $route);
    }

    /** @param array<string, mixed> $flag */
    private function expectFlag(array $flag): void
    {
        self::server()->expect(200, json_encode($flag, JSON_THROW_ON_ERROR));
    }

    /** @param list<array<string, mixed>> $flags */
    private function expectAll(array $flags): void
    {
        self::server()->expect(200, json_encode(['flags' => $flags], JSON_THROW_ON_ERROR));
    }

    /** @return array<string, mixed> */
    private function sentBody(int $index = 0): array
    {
        $body = self::server()->requests()[$index]['body'];
        self::assertIsArray($body);

        return $body;
    }

    // -- variation reads /flags/evaluate -------------------------------------

    public function testVariationSendsOneKeyTheIdentificationAndTheDeviceAndNothingElse(): void
    {
        $this->expectFlag(['key' => 'checkout_v2', 'value' => 'x']);
        $this->client()->variation('checkout_v2', $this->context(), 'x');

        $request = self::server()->requests()[0];
        self::assertSame('POST', $request['method']);
        self::assertSame($this->path('/flags/evaluate'), $request['path']);
        self::assertSame([
            'identification' => [
                'userId' => 'u-1',
                'profileId' => 'p-1',
                'sourceId' => self::SOURCE,
            ],
            'device' => 'all',
            'key' => 'checkout_v2',
        ], $this->sentBody());
    }

    public function testTheSourceIdIsSentAsAStringOfAllNineteenDigits(): void
    {
        $this->expectFlag(['key' => 'k', 'value' => 'x']);
        $this->client()->variation('k', $this->context(), 'x');

        self::assertSame(self::SOURCE, $this->sentBody()['identification']['sourceId']);
    }

    public function testAnAbsentIdentifierIsOmittedRatherThanSentAsNull(): void
    {
        $this->expectFlag(['key' => 'k', 'value' => 'x']);
        $this->client()->variation('k', new FlagContext(userId: 'u-1'), 'x');

        self::assertSame(
            ['userId' => 'u-1', 'sourceId' => self::SOURCE],
            $this->sentBody()['identification']
        );
    }

    public function testTheSessionIdIsSentTopLevelToEvaluate(): void
    {
        $this->expectFlag(['key' => 'k', 'value' => 'x']);
        $this->client()->variation('k', new FlagContext(userId: 'u-1', sessionId: 'sess-9'), 'x');

        self::assertSame('sess-9', $this->sentBody()['sessionId']);
    }

    public function testVariationNeverCallsChooseApi(): void
    {
        $this->expectFlag(['key' => 'k', 'value' => 'x']);
        $client = $this->client();
        $client->variation('k', $this->context(), 'x');
        $client->variationDetail('k', $this->context(), 'x', disableExposure: true);
        $client->allFlags($this->context());

        foreach (self::server()->requests() as $request) {
            self::assertStringNotContainsString('choose-api', $request['path']);
        }
        self::assertCount(3, self::server()->requests());
    }

    public function testReturnsTheServedValue(): void
    {
        $this->expectFlag(['key' => 'checkout_v2', 'value' => true, 'reason' => 'targeted']);

        self::assertTrue($this->client()->variation('checkout_v2', $this->context(), false));
    }

    public function testReturnsTheDefaultWhenNothingWasServed(): void
    {
        $this->expectFlag(['key' => 'checkout_v2', 'value' => null, 'reason' => 'not_targeted']);

        self::assertSame('fallback', $this->client()->variation('checkout_v2', $this->context(), 'fallback'));
    }

    public function testReturnsTheDefaultOnFlagNotFound(): void
    {
        self::server()->expect(404, '{"message":"Flag not found"}');

        self::assertSame('safe', $this->client()->variation('never_created', $this->context(), 'safe'));
    }

    public function testReturnsTheDefaultWhenTheServiceFails(): void
    {
        self::server()->expect(500, '{}');

        self::assertSame('safe', $this->client()->variation('k', $this->context(), 'safe'));
    }

    // -- disableExposure reads /flags/all with the one key --------------------

    public function testDisableExposureSendsTheOneKeyToFlagsAllAndReturnsItsValue(): void
    {
        $this->expectAll([['key' => 'other', 'value' => 1], ['key' => 'k', 'value' => 'v']]);
        $value = $this->client()->variation(
            'k',
            new FlagContext(userId: 'u-1', sessionId: 'sess-9'),
            'd',
            disableExposure: true
        );

        self::assertSame('v', $value);
        self::assertSame($this->path('/flags/all'), self::server()->requests()[0]['path']);
        self::assertSame([
            'identification' => ['userId' => 'u-1', 'sourceId' => self::SOURCE],
            'device' => 'all',
            'keys' => ['k'],
        ], $this->sentBody(), 'no sessionId: /flags/all records nothing');
    }

    public function testDisableExposureFalseIsTheSameAsOmittingIt(): void
    {
        $this->expectFlag(['key' => 'k', 'value' => 'v']);
        $this->client()->variation('k', $this->context(), 'd', disableExposure: false);

        self::assertSame($this->path('/flags/evaluate'), self::server()->requests()[0]['path']);
    }

    // -- allFlags reads /flags/all without keys -------------------------------

    public function testAllFlagsSendsNoKeysAndMapsKeyToValue(): void
    {
        $this->expectAll([
            ['key' => 'a', 'value' => 1],
            ['key' => 'b', 'value' => null, 'reason' => 'off'],
            ['value' => 'no key'],
            ['key' => '', 'value' => 'blank key'],
            'not an object',
        ]);
        $flags = $this->client()->allFlags(new FlagContext(userId: 'u-1', sessionId: 'sess-9'));

        self::assertInstanceOf(FlagMap::class, $flags);
        self::assertSame(['a' => 1, 'b' => null], $flags->toArray());
        self::assertSame($this->path('/flags/all'), self::server()->requests()[0]['path']);
        self::assertSame([
            'identification' => ['userId' => 'u-1', 'sourceId' => self::SOURCE],
            'device' => 'all',
        ], $this->sentBody());
    }

    public function testAcceptsEveryCharacterTheServiceAllows(): void
    {
        $this->expectFlag(['key' => 'Checkout_v2-B9', 'value' => 'served']);

        self::assertSame('served', $this->client()->variation('Checkout_v2-B9', $this->context(), 'x'));
    }

    public function testAcceptsAProfileOnlyContextWhenASourceIdIsConfigured(): void
    {
        $this->expectFlag(['key' => 'k', 'value' => 'served']);

        self::assertSame('served', $this->client()->variation('k', new FlagContext(profileId: 'p-1'), 'x'));
    }

    public function testAcceptsAUserIdWithNoSourceIdConfigured(): void
    {
        $this->expectFlag(['key' => 'k', 'value' => 'served']);

        self::assertSame(
            'served',
            $this->client(['sourceId' => null])->variation('k', new FlagContext(userId: 'u-1'), 'x')
        );
        self::assertSame(['userId' => 'u-1'], $this->sentBody()['identification']);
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
