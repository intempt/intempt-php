<?php

/**
 * Exposures are queued when code reads a served value and sent as batched `POST /v1/expose`.
 * Every flag read is a `POST /v1/choose` with `exposure: false`; allFlags() returns a FlagMap that
 * queues one exposure the first time each served key is read. A read never waits on the network
 * (Beso 2026-11-27): the queue is sent by flush(), close(), the next allFlags() and the shutdown
 * hook, so exposures() flushes before it looks.
 *
 * Copyright 2026 Intempt Technologies
 * Licensed under the Apache License, Version 2.0.
 */

declare(strict_types=1);

namespace Intempt\Tests;

use Intempt\Config;
use Intempt\Exposures;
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
    private ?Exposures $queue = null;

    /** @param array<string, mixed> $overrides */
    private function intempt(array $overrides = []): Intempt
    {
        return $this->intempt = $this->client($overrides);
    }

    /** @param array<string, array<string, mixed>> $flags */
    private function expectChoose(array $flags): void
    {
        self::server()->expect(200, json_encode(['choices' => [], 'flags' => $flags], JSON_THROW_ON_ERROR));
    }

    /** @return list<array<string, mixed>> */
    private function exposures(): array
    {
        $this->intempt?->flush();
        $this->queue?->flush();

        return $this->sentExposures();
    }

    /** One body per `/v1/expose` request. @return list<array<string, mixed>> */
    private function sentExposures(): array
    {
        $out = [];
        foreach (self::server()->requests() as $request) {
            if ($request['path'] === '/v1/expose') {
                $out[] = $request['body'];
            }
        }

        return $out;
    }

    /** @return list<string> */
    private function sentKeys(): array
    {
        $keys = [];
        foreach ($this->sentExposures() as $body) {
            foreach ($body['exposures'] as $item) {
                $keys[] = $item['key'];
            }
        }

        return $keys;
    }

    /** @return array<string, array<string, mixed>> */
    private function twelveServed(): array
    {
        $flags = [];
        for ($i = 1; $i <= 12; ++$i) {
            $flags['f' . $i] = ['value' => $i, 'valueType' => 'number', 'variationId' => 100 + $i, 'variant' => 'v' . $i];
        }

        return $flags;
    }

    /** The fake server is single-threaded: the next request waits until a delayed reply is out. */
    /**
     * The fake server answers one request at a time. A slow expose reply holds it for its whole
     * delay, and the next test's /v1/choose then times out behind it, so no exposure is queued
     * (CI test (8.4), run 48063696531). Wait for the request to arrive, then out its 1.5 s reply;
     * a sleep counted from the flush instead races a loaded runner.
     */
    private function awaitSlowReply(): void
    {
        $deadline = microtime(true) + 6.0;
        while ($this->sentExposures() === [] && microtime(true) < $deadline) {
            usleep(20_000);
        }
        usleep(1_600_000);
    }

    /** @param (\Closure(): void)|null $finishRequest */
    private function bareFlags(?\Closure $finishRequest): Flags
    {
        $config = Config::resolve([
            'token' => self::TOKEN,
            'host' => self::server()->host(),
            'scheme' => 'http',
            'logger' => $this->logger,
        ]);
        $transport = new Transport($config, $config->credentials);
        $configClosure = static fn (): Config => $config;
        $this->queue = new Exposures($transport, $configClosure, $finishRequest, fn (): int => $this->pid);

        return new Flags($transport, $configClosure, $this->queue);
    }

    private function prefetch(?FlagContext $context = null): FlagMap
    {
        $this->expectChoose($this->twelveServed());

        return ($this->intempt ?? $this->intempt())->allFlags($context ?? new FlagContext(userId: 'u-1', sessionId: 'sess-9'));
    }

    public function testASingleReadQueuesOneExposureSentOnFlush(): void
    {
        $this->expectChoose(['k' => ['value' => 'v', 'valueType' => 'string', 'variationId' => 5]]);
        $client = $this->intempt();
        $client->variation('k', new FlagContext(userId: 'u-1', sessionId: 's-1'), 'd');

        self::assertSame(['/v1/choose'], array_column(self::server()->requests(), 'path'));
        self::assertSame([[
            'identification' => ['userId' => 'u-1'],
            'sessionId' => 's-1',
            'exposures' => [['key' => 'k', 'variationId' => 5]],
        ]], $this->exposures());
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
            'identification' => ['userId' => 'u-1'],
            'sessionId' => 'sess-9',
            'exposures' => [['key' => 'f7', 'variationId' => 107]],
        ]], $this->exposures());
    }

    public function testRecordsOncePerKeyPerMapAndANewMapRecordsAgain(): void
    {
        $flags = $this->prefetch();
        $flags['f1'];
        $flags['f1'];
        $flags['f1'] ?? null;
        self::assertSame(['f1'], $this->sentKeysAfterFlush());

        $again = $this->prefetch();
        $again['f1'];
        self::assertSame(['f1', 'f1'], $this->sentKeysAfterFlush());
    }

    public function testSendsProfileIdAndNoSessionWhenTheContextNamesOnlyAProfile(): void
    {
        $flags = $this->prefetch(new FlagContext(profileId: 'p-1'));
        $flags['f2'];

        self::assertSame(['profileId' => 'p-1'], $this->exposures()[0]['identification']);
        self::assertArrayNotHasKey('sessionId', $this->exposures()[0]);
    }

    public function testReadsOfOneVisitorAreBatchedIntoOneRequest(): void
    {
        $flags = $this->prefetch();
        $flags['f1'];
        $flags['f2'];
        $flags['f3'];

        $sent = $this->exposures();

        self::assertCount(1, $sent);
        self::assertSame(
            [['key' => 'f1', 'variationId' => 101], ['key' => 'f2', 'variationId' => 102], ['key' => 'f3', 'variationId' => 103]],
            $sent[0]['exposures']
        );
    }

    public function testAnotherVisitorOrSessionGetsItsOwnRequest(): void
    {
        $first = $this->prefetch(new FlagContext(userId: 'u-1', sessionId: 's-1'));
        $second = $this->prefetch(new FlagContext(userId: 'u-2', sessionId: 's-1'));
        $third = $this->prefetch(new FlagContext(userId: 'u-1', sessionId: 's-2'));
        $first['f1'];
        $second['f2'];
        $third['f3'];

        $sent = $this->exposures();

        self::assertCount(3, $sent);
        self::assertSame(['u-1', 'u-2', 'u-1'], array_map(static fn (array $b): string => $b['identification']['userId'], $sent));
        self::assertSame(['s-1', 's-1', 's-2'], array_column($sent, 'sessionId'));
    }

    public function testMoreThanAHundredReadsAreSplitIntoRequestsOfAtMostAHundred(): void
    {
        $served = [];
        for ($i = 1; $i <= 150; ++$i) {
            $served['f' . $i] = ['value' => $i, 'valueType' => 'number', 'variationId' => $i];
        }
        $this->expectChoose($served);
        $flags = $this->intempt()->allFlags(new FlagContext(userId: 'u-1'));
        foreach (array_keys($served) as $key) {
            $flags[$key];
        }

        $sent = $this->exposures();

        self::assertSame([100, 50], array_map(static fn (array $b): int => count($b['exposures']), $sent));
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
        self::assertSame(['f4'], $this->sentKeysAfterFlush());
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
        self::assertSame(['f1', 'f2'], $this->sentKeysAfterFlush());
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
        self::assertCount(12, $this->sentKeysAfterFlush());
    }

    public function testAFlagServedNothingOrWithoutAnIntVariationIdRecordsNothing(): void
    {
        $this->expectChoose([
            'off' => ['value' => null, 'variationId' => 9],
            'anon' => ['value' => 'x'],
            'stringly' => ['value' => 'x', 'variationId' => '9'],
        ]);
        $flags = $this->intempt()->allFlags(new FlagContext(userId: 'u-1'));

        self::assertNull($flags['off']);
        self::assertSame('x', $flags['anon']);
        self::assertSame('x', $flags['stringly']);
        self::assertSame([], $this->exposures());
    }

    public function testADisableExposureReadQueuesNothing(): void
    {
        $this->expectChoose(['k' => ['value' => 'v', 'valueType' => 'string', 'variationId' => 5]]);
        $this->intempt()->variation('k', new FlagContext(userId: 'u-1'), 'd', disableExposure: true);

        self::assertSame([], $this->exposures());
    }

    public function testAFailedExposeNeverThrowsNeverReachesOnFlagErrorAndWarnsOnce(): void
    {
        $errors = [];
        $this->expectChoose($this->twelveServed());
        $flags = $this->intempt(['onFlagError' => static function (FlagError $e) use (&$errors): void {
            $errors[] = $e;
        }])->allFlags(new FlagContext(userId: 'u-1'));
        self::server()->expect(500, '{}');
        self::server()->expect(500, '{}');

        self::assertSame(1, $flags['f1']);
        $this->intempt?->flush();
        self::assertSame(2, $flags['f2']);
        $this->intempt?->flush();
        self::assertSame([], $errors);
        $warnings = $this->logger->matching('warning', 'were not recorded');
        self::assertCount(1, $warnings);
        self::assertStringContainsString('server 500', $warnings[0]);
    }

    public function testAMapReadSendsNothingUntilTheQueueIsFlushed(): void
    {
        $flags = $this->prefetch();

        self::assertSame(1, $flags['f1']);
        self::assertSame([], $this->sentExposures());
        self::assertCount(1, self::server()->requests());

        $this->intempt?->flush();
        self::assertSame(['f1'], $this->sentKeys());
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
        $this->expectChoose($this->twelveServed());
        $flags = $this->intempt(['flagTimeout' => 0.2])->allFlags(new FlagContext(userId: 'u-1'));
        $flags['f1'];
        self::server()->expect(202, '', delayMs: 1_500);

        $started = microtime(true);
        $this->intempt?->flush();
        self::assertLessThan(1.2, microtime(true) - $started);
        self::assertTrue($this->logger->has('warning', '(timeout)'));
        $this->awaitSlowReply();
    }

    public function testATimedOutChunkIsNeverResent(): void
    {
        $this->expectChoose($this->twelveServed());
        $flags = $this->intempt(['flagTimeout' => 0.2])->allFlags(new FlagContext(userId: 'u-1'));
        $flags['f1'];
        $flags['f2'];
        $flags['f3'];
        self::server()->expect(202, '', delayMs: 1_500);

        $this->intempt?->flush();
        $this->awaitSlowReply();
        self::assertCount(1, $this->sentExposures());

        $this->intempt?->flush();
        self::assertSame(['f1', 'f2', 'f3'], $this->sentKeys());
    }

    public function testAChunkThatNeverLeftTheMachineIsKeptAndSentByTheNextFlush(): void
    {
        $dead = Config::resolve([
            'token' => self::TOKEN,
            'host' => '127.0.0.1:1',
            'scheme' => 'http',
            'logger' => $this->logger,
        ]);
        $live = Config::resolve([
            'token' => self::TOKEN,
            'host' => self::server()->host(),
            'scheme' => 'http',
            'logger' => $this->logger,
        ]);
        $transport = new Transport($dead, $dead->credentials);
        $current = $dead;
        $queue = new Exposures($transport, static function () use (&$current): Config {
            return $current;
        }, static function (): void {
        }, fn (): int => $this->pid);
        $queue->add(['identification' => ['userId' => 'u-1'], 'sessionId' => 's-1'], ['key' => 'f1', 'variationId' => 1]);

        $queue->flush();
        self::assertSame([], $this->sentExposures());

        $current = $live;
        $transport->setConfig($live);
        $queue->flush();
        self::assertSame(['f1'], $this->sentKeys());
        $queue->close();
    }

    public function testAnUnreachedSecondChunkDoesNotResendTheChunkAlreadySent(): void
    {
        $dead = Config::resolve(['token' => self::TOKEN, 'host' => '127.0.0.1:1', 'scheme' => 'http', 'logger' => $this->logger]);
        $live = Config::resolve(['token' => self::TOKEN, 'host' => self::server()->host(), 'scheme' => 'http', 'logger' => $this->logger]);
        $transport = new Transport($live, $live->credentials);
        $calls = 0;
        $armed = false;
        $queue = new Exposures($transport, static function () use (&$calls, &$armed, $transport, $dead, $live): Config {
            if ($armed && ++$calls === 3) {
                $transport->setConfig($dead);
            }

            return $live;
        }, static function (): void {
        }, fn (): int => $this->pid);
        $who = ['identification' => ['userId' => 'u-1'], 'sessionId' => 's-1'];
        for ($i = 1; $i <= 150; ++$i) {
            $queue->add($who, ['key' => 'f' . $i, 'variationId' => $i]);
        }
        $before = count($this->sentKeys());

        $armed = true;
        $queue->flush();
        $transport->setConfig($live);
        $queue->flush();

        $keys = array_slice($this->sentKeys(), $before);
        self::assertSame(150 - $before, count($keys));
        self::assertSame(count($keys), count(array_unique($keys)));
        self::assertSame(150, count(array_unique($this->sentKeys())));
        $queue->close();
    }

    public function testTheQueueHoldsAtMostAThousandExposuresAndDropsTheRestWithOneWarning(): void
    {
        $this->bareFlags(null);
        $who = ['identification' => ['userId' => 'u-1']];
        for ($i = 1; $i <= 1_050; ++$i) {
            $this->queue?->add($who, ['key' => 'f' . $i, 'variationId' => $i]);
        }

        $sent = $this->exposures();

        self::assertSame(1_000, array_sum(array_map(static fn (array $b): int => count($b['exposures']), $sent)));
        self::assertSame(1, count(array_filter($this->logger->calls['warning'], static fn (string $m): bool => str_contains($m, 'queue is full'))));
    }

    public function testAServerErrorDropsTheBatchAndTheNextReadsStillSend(): void
    {
        $flags = $this->prefetch();
        $flags['f1'];
        self::server()->expect(500, '{}');
        $this->intempt?->flush();

        $flags['f2'];
        $this->intempt?->flush();

        self::assertSame(['f1', 'f2'], $this->sentKeys());
        self::assertCount(2, $this->sentExposures());
    }

    public function testCloseSendsTheQueuedExposures(): void
    {
        $flags = $this->prefetch();
        $flags['f5'];
        $this->intempt?->close();

        self::assertSame([[
            'identification' => ['userId' => 'u-1'],
            'sessionId' => 'sess-9',
            'exposures' => [['key' => 'f5', 'variationId' => 105]],
        ]], $this->sentExposures());
    }

    public function testCloseReportsWhatItCouldNotSendAndForgetsIt(): void
    {
        $this->expectChoose($this->twelveServed());
        $client = $this->intempt(['flagTimeout' => 0.2]);
        $flags = $client->allFlags(new FlagContext(userId: 'u-1'));
        $flags['f1'];
        $flags['f2'];
        $flags['f3'];
        self::server()->expect(202, '', delayMs: 1_500);

        $client->close();
        $this->awaitSlowReply();

        self::assertCount(1, $this->sentExposures());
        self::assertTrue($this->logger->has('warning', '3 exposure(s) were not recorded'));
    }

    public function testTheNextAllFlagsSendsTheQueuedExposuresFirst(): void
    {
        $flags = $this->prefetch();
        $flags['f1'];
        $this->prefetch();

        self::assertSame(
            ['/v1/choose', '/v1/expose', '/v1/choose'],
            array_column(self::server()->requests(), 'path')
        );
    }

    public function testTheShutdownHookFinishesTheResponseBeforeItSends(): void
    {
        $sentWhenFinished = [];
        $flags = $this->bareFlags(function () use (&$sentWhenFinished): void {
            $sentWhenFinished[] = count(self::server()->requests());
        });
        $this->expectChoose($this->twelveServed());
        $map = $flags->all(new FlagContext(userId: 'u-1', sessionId: 's-1'));
        $map['f1'];
        $map['f2'];

        $this->queue?->shutdown();

        self::assertSame([1], $sentWhenFinished);
        self::assertSame(['f1', 'f2'], $this->sentKeys());
        self::assertSame('s-1', $this->sentExposures()[0]['sessionId']);
    }

    public function testTheShutdownHookLeavesTheResponseAloneWhenNothingIsQueued(): void
    {
        $finished = 0;
        $flags = $this->bareFlags(function () use (&$finished): void {
            ++$finished;
        });
        $this->expectChoose($this->twelveServed());
        $flags->all(new FlagContext(userId: 'u-1'))->has('f1');

        $this->queue?->shutdown();

        self::assertSame(0, $finished);
        self::assertCount(1, self::server()->requests());
    }

    public function testAQueueIsHeldUntilSentThenTheQueueCanBeFreed(): void
    {
        $flags = $this->bareFlags(null);
        $this->expectChoose($this->twelveServed());
        $flags->all(new FlagContext(userId: 'u-1'))['f1'];
        $ref = \WeakReference::create($this->queue);

        $flags = null;
        $held = $this->queue;
        $this->queue = null;
        $held = null;
        gc_collect_cycles();
        $pending = $ref->get();
        self::assertNotNull($pending, 'a queue with an exposure was freed before it was sent');

        $pending->flush();
        $pending = null;
        gc_collect_cycles();
        self::assertNull($ref->get(), 'a queue with nothing queued is still held');
        self::assertSame(['f1'], $this->sentKeys());
    }

    public function testAnExposureQueuedBeforeExitIsSentByTheShutdownHook(): void
    {
        $this->expectChoose($this->twelveServed());
        $script = (string) tempnam(sys_get_temp_dir(), 'intempt-exit');
        file_put_contents($script, sprintf(
            <<<'PHP'
                <?php
                require %s;
                $client = new Intempt\Intempt([
                    'token' => %s, 'host' => %s, 'scheme' => 'http',
                ]);
                $flags = $client->allFlags(new Intempt\FlagContext(userId: 'u-1', sessionId: 'exit-1'));
                echo $flags['f4'];
                exit(0);
                PHP,
            var_export(dirname(__DIR__) . '/vendor/autoload.php', true),
            var_export(self::TOKEN, true),
            var_export(self::server()->host(), true),
        ));

        exec(sprintf("%s %s 2>/dev/null", escapeshellarg(PHP_BINARY), escapeshellarg($script)), $output, $status);
        @unlink($script);

        self::assertSame(0, $status, implode("\n", $output));
        self::assertSame('4', end($output));
        self::assertSame([[
            'identification' => ['userId' => 'u-1'],
            'sessionId' => 'exit-1',
            'exposures' => [['key' => 'f4', 'variationId' => 104]],
        ]], $this->sentExposures());
    }

    public function testAForkedChildDropsTheInheritedQueueSilentlyAndSendsItsOwn(): void
    {
        $flags = $this->bareFlags(null);
        $this->expectChoose($this->twelveServed());
        $flags->all(new FlagContext(userId: 'u-1'))['f1'];

        $this->pid = 101;
        $this->queue?->flush();
        self::assertSame([], $this->sentExposures(), 'the child sends what the parent queued');
        self::assertSame([], $this->logger->calls['warning']);

        $this->expectChoose($this->twelveServed());
        $flags->all(new FlagContext(userId: 'u-1'))['f2'];
        $this->queue?->flush();
        self::assertSame(['f2'], $this->sentKeys());
    }

    public function testAChildsFirstQueuedExposureDropsTheInheritedOnes(): void
    {
        $flags = $this->bareFlags(null);
        $this->expectChoose($this->twelveServed());
        $map = $flags->all(new FlagContext(userId: 'u-1'));
        $map['f1'];

        $this->pid = 101;
        $map['f2'];
        $this->queue?->flush();

        self::assertSame(['f2'], $this->sentKeys());
    }

    public function testAForkedChildsShutdownSendsNothingAndLeavesTheResponseAlone(): void
    {
        $finished = 0;
        $flags = $this->bareFlags(function () use (&$finished): void {
            ++$finished;
        });
        $this->expectChoose($this->twelveServed());
        $flags->all(new FlagContext(userId: 'u-1'))['f1'];

        $this->pid = 101;
        $this->queue?->shutdown();

        self::assertSame(0, $finished);
        self::assertSame([], $this->sentExposures());
        self::assertSame([], $this->logger->calls['warning']);
    }

    public function testAForkedChildReleasesTheQueueItInherited(): void
    {
        $flags = $this->bareFlags(null);
        $this->expectChoose($this->twelveServed());
        $flags->all(new FlagContext(userId: 'u-1'))['f1'];
        $ref = \WeakReference::create($this->queue);

        $this->pid = 101;
        $this->queue?->flush();
        $flags = null;
        $this->queue = null;
        gc_collect_cycles();

        self::assertNull($ref->get(), "the child still holds the parent's queue");
    }

    public function testNothingIsSentAfterTheClientIsClosed(): void
    {
        $this->expectChoose($this->twelveServed());
        $client = $this->intempt();
        $flags = $client->allFlags(new FlagContext(userId: 'u-1'));
        $client->close();

        self::assertSame(1, $flags['f1']);
        self::assertSame([], $this->exposures());
    }

    public function testADigitOnlyKeyStaysAStringAndIsReported(): void
    {
        $this->expectChoose(['2024' => ['value' => 'promo', 'variationId' => 3]]);
        $flags = $this->intempt()->allFlags(new FlagContext(userId: 'u-1'));

        self::assertSame(['2024'], $flags->keys());
        foreach ($flags as $key => $value) {
            self::assertSame('2024', $key);
            self::assertSame('promo', $value);
        }
        self::assertSame(['2024'], $this->sentKeysAfterFlush());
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

    /** @return list<string> */
    private function sentKeysAfterFlush(): array
    {
        $this->exposures();

        return $this->sentKeys();
    }
}
