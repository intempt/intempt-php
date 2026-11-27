<?php

/**
 * S11: no flag call throws. A caller mistake returns the default with `reason: 'error'` and an
 * OpenFeature error code, never reaches the wire, and warns once per key so a typo stays visible.
 *
 * This reverses 3.x, where a bad key or an unanswerable context raised IntemptConfigException
 * (Beso ruling S11, 2026-11-18). A closed client still raises: that is a lifecycle error, not a read.
 *
 * Copyright 2026 Intempt Technologies
 * Licensed under the Apache License, Version 2.0.
 */

declare(strict_types=1);

namespace Intempt\Tests;

use Intempt\FlagContext;
use Intempt\FlagError;
use Intempt\IntemptConfigException;

final class FlagFailsafeTest extends TestCase
{
    /** @var list<FlagError> */
    private array $errors = [];

    private function context(): FlagContext
    {
        return new FlagContext(userId: 'u-1');
    }

    /** @return array<string, array{0: string}> */
    public static function badKeys(): array
    {
        return [
            'empty' => [''],
            'blank' => ['   '],
            'a space' => ['new checkout'],
            'a dot' => ['checkout.v2'],
        ];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('badKeys')]
    public function testABadKeyIsFlagNotFoundWithoutReachingTheWire(string $key): void
    {
        $client = $this->client(['onFlagError' => function (FlagError $e): void {
            $this->errors[] = $e;
        }]);
        $detail = $client->variationDetail($key, $this->context(), 'd');

        self::assertSame('d', $detail->value);
        self::assertSame('error', $detail->reason);
        self::assertSame('FLAG_NOT_FOUND', $detail->errorCode);
        self::assertNull($detail->error);
        self::assertSame([], $this->errors, 'a caller mistake is not a failed read');
        self::assertCount(0, self::server()->requests());
        self::assertTrue($this->logger->has('warning', '^[a-zA-Z0-9_-]+$'));
    }

    public function testTheTypedCallsReturnTheDefaultForABadKey(): void
    {
        $client = $this->client();

        self::assertFalse($client->boolVariation('new checkout', $this->context(), false));
        self::assertSame('d', $client->stringVariation('new checkout', $this->context(), 'd'));
        self::assertSame(3, $client->numberVariation('new checkout', $this->context(), 3));
        self::assertSame(['d'], $client->jsonVariation('new checkout', $this->context(), ['d']));
        self::assertCount(0, self::server()->requests());
    }

    /** @return array<string, array{0: FlagContext, 1: array<string, mixed>}> */
    public static function unanswerable(): array
    {
        return [
            'no identifier' => [new FlagContext(), []],
            'a blank userId' => [new FlagContext(userId: '   '), []],
            'only a sessionId' => [new FlagContext(sessionId: 's-1'), []],
            'a profileId without a configured sourceId' => [new FlagContext(profileId: 'p-1'), ['sourceId' => null]],
        ];
    }

    /** @param array<string, mixed> $overrides */
    #[\PHPUnit\Framework\Attributes\DataProvider('unanswerable')]
    public function testAnUnanswerableContextIsTargetingKeyMissing(FlagContext $context, array $overrides): void
    {
        $detail = $this->client($overrides)->variationDetail('k', $context, 'd');

        self::assertSame('d', $detail->value);
        self::assertSame('error', $detail->reason);
        self::assertSame('TARGETING_KEY_MISSING', $detail->errorCode);
        self::assertCount(0, self::server()->requests());
        self::assertTrue($this->logger->has('warning', 'context needs either userId'));
    }

    public function testAllFlagsWithNoUsableIdentityReturnsAnEmptyMapAndSendsNothing(): void
    {
        $flags = $this->client()->allFlags(new FlagContext());

        self::assertSame([], $flags->toArray());
        self::assertCount(0, self::server()->requests());
        self::assertTrue($this->logger->has('warning', '"(allFlags)"'));
    }

    public function testWarnsOncePerKeyNotOncePerCallAndNamesTheKey(): void
    {
        $client = $this->client();
        $client->variation('bad key', $this->context(), 'd');
        $client->variation('bad key', $this->context(), 'd');
        $client->variation('other bad', $this->context(), 'd');
        $client->variation('bad key', $this->context(), 'd');

        self::assertCount(2, $this->logger->calls['warning']);
        self::assertStringContainsString('"bad key"', $this->logger->calls['warning'][0]);
        self::assertStringContainsString('"other bad"', $this->logger->calls['warning'][1]);
    }

    public function testIdentityWarningsAreAlsoOncePerKey(): void
    {
        $client = $this->client();
        $client->variation('a', new FlagContext(), 'd');
        $client->variation('a', new FlagContext(), 'd');
        $client->variation('b', new FlagContext(), 'd');

        self::assertCount(2, $this->logger->matching('warning', 'context needs either userId'));
        self::assertStringContainsString('"a"', $this->logger->calls['warning'][0]);
    }

    public function testKeepsWarningAboutNewKeysAfterManyDistinctBadKeys(): void
    {
        $client = $this->client();
        for ($i = 0; $i < 1_000; ++$i) {
            $client->variation('bad key ' . $i, $this->context(), 'd');
        }
        $client->variation('bad key 0', $this->context(), 'd');
        $client->variation('a fresh bad key', $this->context(), 'd');

        // The set is bounded at 1,000: a key still in it stays quiet, and a new one clears it and warns.
        self::assertCount(1_001, $this->logger->calls['warning']);
        self::assertStringContainsString('"a fresh bad key"', $this->logger->calls['warning'][1_000]);
    }

    public function testAClosedClientIsStillRefusedLoudly(): void
    {
        $client = $this->client();
        $client->close();

        $this->expectException(IntemptConfigException::class);
        $client->variation('k', $this->context(), 'd');
    }

    public function testAllFlagsOnAClosedClientIsRefusedToo(): void
    {
        $client = $this->client();
        $client->close();

        $this->expectException(IntemptConfigException::class);
        $client->allFlags($this->context());
    }

    // -- the flag timeout (S11 #3) -------------------------------------------

    public function testTheFlagTimeoutDefaultsToTwoSecondsSeparateFromTheTrackingTimeout(): void
    {
        $config = $this->client()->config();

        self::assertSame(2.0, $config->flagTimeout);
        self::assertSame(10.0, $config->timeout);
    }

    public function testAFlagReadGivesUpAfterFlagTimeoutEvenWhenTimeoutIsLonger(): void
    {
        self::server()->expect(200, '{"key":"k","value":"late"}', delayMs: 1_500);
        $client = $this->client(['timeout' => 10, 'flagTimeout' => 0.2, 'onFlagError' => function (FlagError $e): void {
            $this->errors[] = $e;
        }]);

        $started = microtime(true);
        $value = $client->variation('k', $this->context(), 'd');

        self::assertSame('d', $value);
        self::assertLessThan(1.2, microtime(true) - $started);
        self::assertSame('timeout', $this->errors[0]->kind);
        self::assertTrue($this->logger->has('warning', 'flag evaluation failed'));
    }

    public function testAFlagReadIsNotCutShortByAShorterTrackingTimeout(): void
    {
        self::server()->expect(200, '{"key":"k","value":"on time"}', delayMs: 300);
        $client = $this->client(['timeout' => 0.1, 'flagTimeout' => 2]);

        self::assertSame('on time', $client->variation('k', $this->context(), 'd'));
    }

    /** @return array<string, array{0: mixed}> */
    public static function badTimeouts(): array
    {
        return ['zero' => [0], 'negative' => [-1], 'a string' => ['2']];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('badTimeouts')]
    public function testTheFlagTimeoutIsValidatedAtInit(mixed $timeout): void
    {
        $this->expectException(IntemptConfigException::class);
        $this->expectExceptionMessage('flagTimeout must be a positive number of seconds');
        $this->client(['flagTimeout' => $timeout]);
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('badTimeouts')]
    public function testTheFlagTimeoutIsValidatedAtSetConfig(mixed $timeout): void
    {
        $client = $this->client();

        $this->expectException(IntemptConfigException::class);
        $this->expectExceptionMessage('flagTimeout must be a positive number of seconds');
        $client->setConfig(['flagTimeout' => $timeout]);
    }

    public function testSetConfigChangesTheFlagTimeoutAndKeepsItOtherwise(): void
    {
        $client = $this->client(['flagTimeout' => 1]);
        $client->setConfig(['debug' => false]);
        self::assertSame(1.0, $client->config()->flagTimeout);

        $client->setConfig(['flagTimeout' => 0.5]);
        self::assertSame(0.5, $client->config()->flagTimeout);
    }
}
