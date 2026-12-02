<?php

/**
 * Exposure is chosen by route (F32 hybrid exposure).
 *
 * `/flags/evaluate` records the exposure on the server. `/flags/all` records nothing, so the map
 * allFlags() returns reports it: the first read of each served key queues one `/flags/expose` for
 * that map. A prefetch of 12 flags of which code reads one records one exposure, not 12. The read
 * never waits on the network (Beso 2026-11-27): the queue is sent by flush(), close(), the next
 * allFlags() and the shutdown hook, so exposures() flushes before it looks.
 *
 * Copyright 2026 Intempt Technologies
 * Licensed under the Apache License, Version 2.0.
 */

declare(strict_types=1);

namespace Intempt\Tests;

use Intempt\Config;
use Intempt\FlagContext;
use Intempt\FlagError;
use Intempt\FlagMap;
use Intempt\Flags;
use Intempt\Intempt;
use Intempt\Transport;

final class ExposureTest extends TestCase
{
    private ?Intempt $intempt = null;
    private int $pid = 100;

    /** @param array<string, mixed> $overrides */
    private function intempt(array $overrides = []): Intempt
    {
        return $this->intempt = $this->client($overrides);
    }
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
        $this->intempt?->flush();

        return $this->sentExposures();
    }

    /** @return list<array<string, mixed>> */
    private function sentExposures(): array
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

    /** The fake server is single-threaded: the next request waits until a delayed reply is out. */
    private function awaitSlowReply(): void
    {
        usleep(1_400_000);
    }

    /** @param (\Closure(): void)|null $finishRequest */
    private function bareFlags(?\Closure $finishRequest): Flags
    {
        $config = Config::resolve([
            'org' => self::ORG,
            'project' => self::PROJECT,
            'apiKey' => self::API_KEY,
            'sourceId' => self::SOURCE,
            'host' => self::server()->host(),
            'scheme' => 'http',
            'logger' => $this->logger,
            'flagStream' => false,
        ]);

        return new Flags(
            new Transport($config, $config->credentials),
            static fn (): Config => $config,
            finishRequest: $finishRequest,
            pid: fn (): int => $this->pid,
        );
    }

    private function prefetch(?FlagContext $context = null): FlagMap
    {
        $this->expectAll($this->twelveServed());

        return ($this->intempt ?? $this->intempt())->allFlags($context ?? new FlagContext(userId: 'u-1', sessionId: 'sess-9'));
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
        $flags = $this->intempt()->allFlags(new FlagContext(userId: 'u-1'));

        self::assertNull($flags['off']);
        self::assertSame('x', $flags['anon']);
        self::assertSame('x', $flags['stringly']);
        self::assertSame([], $this->exposures());
    }

    public function testAFailedExposeNeverThrowsNeverReachesOnFlagErrorAndWarnsOncePerKind(): void
    {
        $errors = [];
        $this->expectAll($this->twelveServed());
        $flags = $this->intempt(['onFlagError' => static function (FlagError $e) use (&$errors): void {
            $errors[] = $e;
        }])->allFlags(new FlagContext(userId: 'u-1'));
        self::server()->expect(500, '{}');
        self::server()->expect(500, '{}');

        self::assertSame(1, $flags['f1']);
        self::assertSame(2, $flags['f2']);
        $this->intempt?->flush();
        self::assertSame([], $errors);
        $warnings = $this->logger->matching('warning', 'was not recorded');
        self::assertCount(1, $warnings);
        self::assertStringContainsString('"f1"', $warnings[0]);
        self::assertStringContainsString('server 500', $warnings[0]);
    }

    public function testAMapReadSendsNothingUntilTheQueueIsFlushed(): void
    {
        $flags = $this->prefetch();

        self::assertSame(1, $flags['f1']);
        self::assertSame([], $this->sentExposures());
        self::assertCount(1, self::server()->requests());

        $this->intempt?->flush();
        self::assertSame(['f1'], array_column($this->sentExposures(), 'key'));
    }

    public function testAMapReadDoesNotWaitForASlowExposeReply(): void
    {
        $flags = $this->prefetch();
        self::server()->expect(202, '', delayMs: 1_500);

        $started = microtime(true);
        self::assertSame(1, $flags['f1']);
        self::assertLessThan(0.5, microtime(true) - $started);
    }

    public function testAFlushIsBoundedByFlagTimeout(): void
    {
        $this->expectAll($this->twelveServed());
        $flags = $this->intempt(['flagTimeout' => 0.2])->allFlags(new FlagContext(userId: 'u-1'));
        $flags['f1'];
        self::server()->expect(202, '', delayMs: 1_500);

        $started = microtime(true);
        $this->intempt?->flush();
        self::assertLessThan(1.2, microtime(true) - $started);
        self::assertTrue($this->logger->has('warning', '(timeout)'));
        $this->awaitSlowReply();
    }

    public function testATimeoutEndsTheFlushAndTheRestIsSentByTheNextOne(): void
    {
        $this->expectAll($this->twelveServed());
        $flags = $this->intempt(['flagTimeout' => 0.2])->allFlags(new FlagContext(userId: 'u-1'));
        $flags['f1'];
        $flags['f2'];
        $flags['f3'];
        self::server()->expect(202, '', delayMs: 1_500);

        $this->intempt?->flush();
        $this->awaitSlowReply();
        self::assertSame(['f1'], array_column($this->sentExposures(), 'key'));

        $this->intempt?->flush();
        self::assertSame(['f1', 'f2', 'f3'], array_column($this->sentExposures(), 'key'));
    }

    public function testAServerErrorDoesNotEndTheFlush(): void
    {
        $flags = $this->prefetch();
        $flags['f1'];
        $flags['f2'];
        self::server()->expect(500, '{}');

        self::assertSame(['f1', 'f2'], array_column($this->exposures(), 'key'));
    }

    public function testCloseSendsTheQueuedExposures(): void
    {
        $flags = $this->prefetch();
        $flags['f5'];
        $this->intempt?->close();

        self::assertSame([[
            'identification' => ['userId' => 'u-1', 'sourceId' => self::SOURCE],
            'device' => 'all',
            'key' => 'f5',
            'variationId' => 105,
            'sessionId' => 'sess-9',
        ]], $this->sentExposures());
    }

    public function testCloseReportsWhatItCouldNotSendAndForgetsIt(): void
    {
        $this->expectAll($this->twelveServed());
        $client = $this->intempt(['flagTimeout' => 0.2]);
        $flags = $client->allFlags(new FlagContext(userId: 'u-1'));
        $flags['f1'];
        $flags['f2'];
        $flags['f3'];
        self::server()->expect(202, '', delayMs: 1_500);

        $client->close();
        $this->awaitSlowReply();

        self::assertSame(['f1'], array_column($this->sentExposures(), 'key'));
        self::assertTrue($this->logger->has('warning', '2 flag exposure(s) were not recorded'));
    }

    public function testTheNextAllFlagsSendsTheQueuedExposuresFirst(): void
    {
        $flags = $this->prefetch();
        $flags['f1'];
        $this->prefetch();

        $routes = array_map(
            fn (array $r): string => substr($r['path'], strlen($this->path(''))),
            self::server()->requests()
        );
        self::assertSame(['/flags/all', '/flags/expose', '/flags/all'], $routes);
    }

    public function testTheShutdownHookFinishesTheResponseBeforeItSends(): void
    {
        $sentWhenFinished = [];
        $flags = $this->bareFlags(function () use (&$sentWhenFinished): void {
            $sentWhenFinished[] = count(self::server()->requests());
        });
        $this->expectAll($this->twelveServed());
        $map = $flags->all(new FlagContext(userId: 'u-1', sessionId: 's-1'));
        $map['f1'];
        $map['f2'];

        $flags->shutdown();

        self::assertSame([1], $sentWhenFinished);
        self::assertSame(['f1', 'f2'], array_column($this->sentExposures(), 'key'));
        self::assertSame('s-1', $this->sentExposures()[0]['sessionId']);
    }

    public function testTheShutdownHookLeavesTheResponseAloneWhenNothingIsQueued(): void
    {
        $finished = 0;
        $flags = $this->bareFlags(function () use (&$finished): void {
            ++$finished;
        });
        $this->expectAll($this->twelveServed());
        $flags->all(new FlagContext(userId: 'u-1'))->has('f1');

        $flags->shutdown();

        self::assertSame(0, $finished);
        self::assertCount(1, self::server()->requests());
    }

    public function testAQueueIsHeldUntilSentThenTheClientCanBeFreed(): void
    {
        $flags = $this->bareFlags(null);
        $this->expectAll($this->twelveServed());
        $flags->all(new FlagContext(userId: 'u-1'))['f1'];
        $ref = \WeakReference::create($flags);

        $flags = null;
        gc_collect_cycles();
        $held = $ref->get();
        self::assertNotNull($held, 'a client with a queued exposure was freed before it was sent');

        $held->flush();
        $held = null;
        gc_collect_cycles();
        self::assertNull($ref->get(), 'a client with nothing queued is still held');
        self::assertSame(['f1'], array_column($this->sentExposures(), 'key'));
    }

    public function testAnExposureQueuedBeforeExitIsSentByTheShutdownHook(): void
    {
        $this->expectAll($this->twelveServed());
        $script = (string) tempnam(sys_get_temp_dir(), 'intempt-exit');
        file_put_contents($script, sprintf(
            <<<'PHP'
                <?php
                require %s;
                $client = new Intempt\Intempt([
                    'org' => %s, 'project' => %s, 'apiKey' => %s, 'sourceId' => %s,
                    'host' => %s, 'scheme' => 'http', 'flagStream' => false,
                ]);
                $flags = $client->allFlags(new Intempt\FlagContext(userId: 'u-1', sessionId: 'exit-1'));
                echo $flags['f4'];
                exit(0);
                PHP,
            var_export(dirname(__DIR__) . '/vendor/autoload.php', true),
            var_export(self::ORG, true),
            var_export(self::PROJECT, true),
            var_export(self::API_KEY, true),
            var_export(self::SOURCE, true),
            var_export(self::server()->host(), true),
        ));

        exec(sprintf("%s %s 2>/dev/null", escapeshellarg(PHP_BINARY), escapeshellarg($script)), $output, $status);
        @unlink($script);

        self::assertSame(0, $status, implode("\n", $output));
        self::assertSame('4', end($output));
        self::assertSame([[
            'identification' => ['userId' => 'u-1', 'sourceId' => self::SOURCE],
            'device' => 'all',
            'key' => 'f4',
            'variationId' => 104,
            'sessionId' => 'exit-1',
        ]], $this->sentExposures());
    }

    public function testAForkedChildDropsTheInheritedQueueSilentlyAndSendsItsOwn(): void
    {
        $flags = $this->bareFlags(null);
        $this->expectAll($this->twelveServed());
        $flags->all(new FlagContext(userId: 'u-1'))['f1'];

        $this->pid = 101;
        $flags->flush();
        self::assertSame([], $this->sentExposures(), 'the parent sends what the child inherited');
        self::assertSame([], $this->logger->calls['warning']);

        $this->expectAll($this->twelveServed());
        $flags->all(new FlagContext(userId: 'u-1'))['f2'];
        $flags->flush();
        self::assertSame(['f2'], array_column($this->sentExposures(), 'key'));
    }

    public function testAChildsFirstQueuedExposureDropsTheInheritedOnes(): void
    {
        $flags = $this->bareFlags(null);
        $this->expectAll($this->twelveServed());
        $map = $flags->all(new FlagContext(userId: 'u-1'));
        $map['f1'];

        $this->pid = 101;
        $map['f2'];
        $flags->flush();

        self::assertSame(['f2'], array_column($this->sentExposures(), 'key'));
    }

    public function testAForkedChildsShutdownSendsNothingAndLeavesTheResponseAlone(): void
    {
        $finished = 0;
        $flags = $this->bareFlags(function () use (&$finished): void {
            ++$finished;
        });
        $this->expectAll($this->twelveServed());
        $flags->all(new FlagContext(userId: 'u-1'))['f1'];

        $this->pid = 101;
        $flags->shutdown();

        self::assertSame(0, $finished);
        self::assertSame([], $this->sentExposures());
        self::assertSame([], $this->logger->calls['warning']);
    }

    public function testAForkedChildReleasesTheClientItsInheritedQueueHeld(): void
    {
        $flags = $this->bareFlags(null);
        $this->expectAll($this->twelveServed());
        $flags->all(new FlagContext(userId: 'u-1'))['f1'];
        $ref = \WeakReference::create($flags);

        $this->pid = 101;
        $flags->flush();
        $flags = null;
        gc_collect_cycles();

        self::assertNull($ref->get(), "the child still holds a client for the parent's queue");
    }

    public function testNothingIsSentAfterTheClientIsClosed(): void
    {
        $this->expectAll($this->twelveServed());
        $client = $this->intempt();
        $flags = $client->allFlags(new FlagContext(userId: 'u-1'));
        $client->close();

        self::assertSame(1, $flags['f1']);
        self::assertSame([], $this->exposures());
    }

    public function testADigitOnlyKeyStaysAStringAndIsReported(): void
    {
        $this->expectAll([['key' => '2024', 'value' => 'promo', 'variationId' => 3]]);
        $flags = $this->intempt()->allFlags(new FlagContext(userId: 'u-1'));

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
