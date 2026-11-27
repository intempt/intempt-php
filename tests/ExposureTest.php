<?php

/**
 * Exposure is chosen by route (F32 hybrid exposure).
 *
 * `/flags/evaluate` records the exposure on the server. `/flags/all` records nothing, so the map
 * allFlags() returns reports it: the first read of each served key sends `/flags/expose` once for
 * that map. A prefetch of 12 flags of which code reads one records one exposure, not 12.
 *
 * Copyright 2026 Intempt Technologies
 * Licensed under the Apache License, Version 2.0.
 */

declare(strict_types=1);

namespace Intempt\Tests;

use Intempt\FlagContext;
use Intempt\FlagError;
use Intempt\FlagMap;

final class ExposureTest extends TestCase
{
    private function path(string $route): string
    {
        return sprintf('/v1/%s/projects/%s%s', self::ORG, self::PROJECT, $route);
    }

    /** @param list<array<string, mixed>> $flags */
    private function expectAll(array $flags): void
    {
        self::server()->expect(200, json_encode(['flags' => $flags], JSON_THROW_ON_ERROR));
    }

    /** @return list<array<string, mixed>> */
    private function exposures(): array
    {
        $out = [];
        foreach (self::server()->requests() as $request) {
            if ($request['path'] === $this->path('/flags/expose')) {
                $out[] = $request['body'];
            }
        }

        return $out;
    }

    /** @return list<array<string, mixed>> */
    private function twelveServed(): array
    {
        $flags = [];
        for ($i = 1; $i <= 12; ++$i) {
            $flags[] = ['key' => 'f' . $i, 'value' => $i, 'variationId' => 100 + $i, 'reason' => 'targeted'];
        }

        return $flags;
    }

    private function prefetch(?FlagContext $context = null): FlagMap
    {
        $this->expectAll($this->twelveServed());

        return $this->client()->allFlags($context ?? new FlagContext(userId: 'u-1', sessionId: 'sess-9'));
    }

    public function testASingleReadGoesToEvaluateWhichRecordsOnTheServer(): void
    {
        self::server()->expect(200, '{"key":"k","value":"v","variationId":5}');
        $this->client()->variation('k', new FlagContext(userId: 'u-1'), 'd');

        self::assertCount(1, self::server()->requests());
        self::assertSame($this->path('/flags/evaluate'), self::server()->requests()[0]['path']);
        self::assertArrayNotHasKey('exposure', self::server()->requests()[0]['body']);
    }

    public function testAllFlagsAloneRecordsNothing(): void
    {
        $this->prefetch();

        self::assertCount(1, self::server()->requests());
        self::assertSame([], $this->exposures());
    }

    public function testReadingOneOfTwelvePrefetchedFlagsRecordsOneExposureForThatFlag(): void
    {
        $flags = $this->prefetch();

        self::assertSame(7, $flags['f7']);
        self::assertSame([[
            'identification' => ['userId' => 'u-1', 'sourceId' => self::SOURCE],
            'device' => 'all',
            'key' => 'f7',
            'variationId' => 107,
            'sessionId' => 'sess-9',
        ]], $this->exposures());
    }

    public function testRecordsOncePerKeyPerMapAndANewMapRecordsAgain(): void
    {
        $flags = $this->prefetch();
        $flags['f1'];
        $flags['f1'];
        $flags['f1'] ?? null;
        self::assertCount(1, $this->exposures());

        $again = $this->prefetch();
        $again['f1'];
        self::assertCount(2, $this->exposures());
    }

    public function testSendsProfileIdAndSourceIdWhenTheContextNamesAProfile(): void
    {
        $flags = $this->prefetch(new FlagContext(profileId: 'p-1'));
        $flags['f2'];

        self::assertSame(['profileId' => 'p-1', 'sourceId' => self::SOURCE], $this->exposures()[0]['identification']);
        self::assertArrayNotHasKey('sessionId', $this->exposures()[0]);
    }

    public function testListingKeysTestingPresenceAndCountingRecordNothing(): void
    {
        $flags = $this->prefetch();

        self::assertTrue(isset($flags['f3']));
        self::assertContains('f3', $flags->keys());
        self::assertTrue($flags->has('f3'));
        self::assertFalse($flags->has('nope'));
        self::assertFalse(isset($flags['nope']));
        self::assertCount(12, $flags);
        self::assertSame([], $this->exposures());
    }

    public function testReadingAnAbsentKeyReturnsNullAndRecordsNothing(): void
    {
        $flags = $this->prefetch();

        self::assertNull($flags['nope']);
        self::assertNull($flags->get('nope'));
        self::assertSame('fallback', $flags->get('nope', 'fallback'));
        self::assertSame([], $this->exposures());
    }

    public function testGetRecordsLikeAnIndexRead(): void
    {
        $flags = $this->prefetch();

        self::assertSame(4, $flags->get('f4', 0));
        self::assertSame('f4', $this->exposures()[0]['key']);
    }

    public function testIteratingRecordsEveryServedKeyItReads(): void
    {
        $flags = $this->prefetch();
        $seen = [];
        foreach ($flags as $key => $value) {
            $seen[$key] = $value;
            if ($key === 'f2') {
                break;
            }
        }

        self::assertSame(['f1' => 1, 'f2' => 2], $seen);
        self::assertSame(['f1', 'f2'], array_column($this->exposures(), 'key'));
    }

    public function testJsonEncodingAndToArrayReadEveryValueSoRecordEveryServedKey(): void
    {
        $flags = $this->prefetch();
        $json = json_encode($flags, JSON_THROW_ON_ERROR);
        $flags->toArray();

        self::assertSame(json_encode(array_combine(
            array_map(static fn (int $i) => 'f' . $i, range(1, 12)),
            range(1, 12)
        )), $json);
        self::assertCount(12, $this->exposures());
    }

    public function testAFlagServedNothingOrWithoutAVariationIdRecordsNothing(): void
    {
        $this->expectAll([
            ['key' => 'off', 'value' => null, 'variationId' => 9, 'reason' => 'off'],
            ['key' => 'anon', 'value' => 'x'],
            ['key' => 'stringly', 'value' => 'x', 'variationId' => '9'],
        ]);
        $flags = $this->client()->allFlags(new FlagContext(userId: 'u-1'));

        self::assertNull($flags['off']);
        self::assertSame('x', $flags['anon']);
        self::assertSame('x', $flags['stringly']);
        self::assertSame([], $this->exposures());
    }

    public function testAFailedExposeNeverThrowsNeverReachesOnFlagErrorAndWarnsOncePerKind(): void
    {
        $errors = [];
        $this->expectAll($this->twelveServed());
        $flags = $this->client(['onFlagError' => static function (FlagError $e) use (&$errors): void {
            $errors[] = $e;
        }])->allFlags(new FlagContext(userId: 'u-1'));
        self::server()->expect(500, '{}');
        self::server()->expect(500, '{}');

        self::assertSame(1, $flags['f1']);
        self::assertSame(2, $flags['f2']);
        self::assertSame([], $errors);
        $warnings = $this->logger->matching('warning', 'was not recorded');
        self::assertCount(1, $warnings);
        self::assertStringContainsString('"f1"', $warnings[0]);
        self::assertStringContainsString('server 500', $warnings[0]);
    }

    public function testAnExposeIsBoundedByFlagTimeout(): void
    {
        $this->expectAll($this->twelveServed());
        $flags = $this->client(['flagTimeout' => 0.2])->allFlags(new FlagContext(userId: 'u-1'));
        self::server()->expect(202, '', delayMs: 1_500);

        $started = microtime(true);
        self::assertSame(1, $flags['f1']);
        self::assertLessThan(1.2, microtime(true) - $started);
        self::assertTrue($this->logger->has('warning', '(timeout)'));
    }

    public function testNothingIsSentAfterTheClientIsClosed(): void
    {
        $this->expectAll($this->twelveServed());
        $client = $this->client();
        $flags = $client->allFlags(new FlagContext(userId: 'u-1'));
        $client->close();

        self::assertSame(1, $flags['f1']);
        self::assertSame([], $this->exposures());
    }

    public function testADigitOnlyKeyStaysAStringAndIsReported(): void
    {
        $this->expectAll([['key' => '2024', 'value' => 'promo', 'variationId' => 3]]);
        $flags = $this->client()->allFlags(new FlagContext(userId: 'u-1'));

        self::assertSame(['2024'], $flags->keys());
        foreach ($flags as $key => $value) {
            self::assertSame('2024', $key);
            self::assertSame('promo', $value);
        }
        self::assertSame('2024', $this->exposures()[0]['key']);
    }

    public function testTheMapIsReadOnly(): void
    {
        $flags = $this->prefetch();

        $this->expectException(\LogicException::class);
        $flags['f1'] = 'changed';
    }

    public function testTheMapRefusesUnset(): void
    {
        $flags = $this->prefetch();

        $this->expectException(\LogicException::class);
        unset($flags['f1']);
    }
}
