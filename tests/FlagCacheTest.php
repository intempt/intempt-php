<?php

/**
 * The F15 flag cache: an answer younger than 60 s is served without asking only while the stream
 * is connected (the stream drops a changed key at once), and the last-known value is served for
 * 24 h when a read fails. The flag routes are a real socket; the stream and the clock are faked.
 *
 * Copyright 2026 Intempt Technologies
 * Licensed under the Apache License, Version 2.0.
 */

declare(strict_types=1);

namespace Intempt\Tests;

use Intempt\Config;
use Intempt\FlagContext;
use Intempt\Flags;
use Intempt\FlagStream;
use Intempt\Transport;

final class FlagCacheTest extends TestCase
{
    private float $now = 1_000.0;
    private Config $config;
    private Transport $transport;
    /** @var list<FakeStreamHandle> */
    private array $handles = [];
    private bool $opensWhenAwaited = false;
    /** @var (\Closure(FakeStreamHandle, float): void)|null */
    private ?\Closure $onAwait = null;

    /** @param array<string, mixed> $options */
    private function flags(array $options = [], int $cacheMax = Flags::CACHE_MAX): Flags
    {
        $this->config = Config::resolve(array_merge([
            'org' => self::ORG,
            'project' => self::PROJECT,
            'apiKey' => self::API_KEY,
            'sourceId' => self::SOURCE,
            'host' => self::server()->host(),
            'scheme' => 'http',
            'logger' => $this->logger,
            'flagStream' => true,
        ], $options));

        $this->transport = new Transport($this->config, $this->config->credentials);

        return new Flags(
            $this->transport,
            fn (): Config => $this->config,
            fn (): float => $this->now,
            function (\Closure $onOpen, \Closure $onMessage, \Closure $onClose): FakeStreamHandle {
                $handle = new FakeStreamHandle($onOpen, $onMessage, $onClose);
                $handle->opensWhenAwaited = $this->opensWhenAwaited;
                $handle->onAwait = $this->onAwait;

                return $this->handles[] = $handle;
            },
            $cacheMax,
        );
    }

    private function stream(): FakeStreamHandle
    {
        self::assertNotEmpty($this->handles, 'no stream was opened');

        return $this->handles[count($this->handles) - 1];
    }

    private static function ctx(string $userId = 'u-1', ?string $profileId = null): FlagContext
    {
        return new FlagContext(userId: $userId, profileId: $profileId);
    }

    private static function serve(mixed $value, string $key = 'k'): void
    {
        self::server()->expect(200, json_encode([
            'key' => $key,
            'value' => $value,
            'valueType' => is_bool($value) ? 'boolean' : 'string',
            'variationId' => 1,
            'reason' => 'targeted',
        ], JSON_THROW_ON_ERROR));
    }

    private static function failWith(int $status = 503): void
    {
        self::server()->expect($status, '{}');
    }

    private static function asked(): int
    {
        return count(self::server()->requests());
    }

    /** The first read waits for the stream, which opens, so its answer is cached for the second. */
    private function prime(Flags $flags, string $key = 'k', ?FlagContext $ctx = null): void
    {
        $ctx ??= self::ctx();
        $this->opensWhenAwaited = true;
        self::serve('blue', $key);
        $before = self::asked();
        self::assertSame('blue', $flags->value($key, $ctx, 'grey', false));
        self::assertSame('blue', $flags->value($key, $ctx, 'grey', false));
        self::assertSame($before + 1, self::asked());
    }

    // -- the stream gates the 60 s cache ---------------------------------------

    public function testTheCacheConstantsAreTheF15Contract(): void
    {
        self::assertSame(10_000, Flags::CACHE_MAX);
        self::assertSame(86_400.0, Flags::CACHE_TTL);
        self::assertSame(60.0, Flags::FRESH_TTL);
    }

    public function testRepeatReadsWhileConnectedAreAnsweredFromTheCacheOverOneStream(): void
    {
        $flags = $this->flags();
        $this->prime($flags);

        self::assertSame('blue', $flags->value('k', self::ctx(), 'grey', false));
        $detail = $flags->detail('k', self::ctx(), 'grey', false);

        self::assertSame('blue', $detail->value);
        self::assertSame('targeted', $detail->reason);
        self::assertSame(1, $detail->variationId);
        self::assertSame(1, self::asked());
        self::assertCount(1, $this->handles);
    }

    public function testTheFirstReadStartsTheStreamAndPumpsItBeforeAndAfterAsking(): void
    {
        $this->opensWhenAwaited = true;
        $flags = $this->flags();
        self::assertSame([], $this->handles);
        self::serve('blue');

        $flags->value('k', self::ctx(), 'grey', false);

        self::assertCount(1, $this->handles);
        self::assertSame(2, $this->stream()->pumps);
    }

    public function testTheFirstReadWaitsForTheStreamBeingOpenedSoItsAnswerIsCached(): void
    {
        $this->opensWhenAwaited = true;
        $flags = $this->flags();
        self::serve('blue');

        self::assertSame('blue', $flags->value('k', self::ctx(), 'grey', false));
        self::assertSame('blue', $flags->value('k', self::ctx(), 'grey', false));

        self::assertSame(1, self::asked());
        self::assertSame([FlagStream::CONNECT_WAIT], $this->stream()->awaits);
    }

    public function testTheWaitForTheStreamIsBoundedByAShorterFlagTimeout(): void
    {
        $this->onAwait = function (FakeStreamHandle $handle, float $seconds): void {
            $this->now += $seconds;
        };
        $flags = $this->flags(['flagTimeout' => 0.25]);
        self::serve('blue');

        $flags->value('k', self::ctx(), 'grey', false);

        self::assertCount(1, $this->handles);
        self::assertSame([0.25], $this->stream()->awaits);
    }

    public function testAStreamThatNeverOpensIsRetriedOnceThenTheReadAsksUntrustedAndLaterReadsDoNotWait(): void
    {
        $flags = $this->flags();
        self::serve('blue');
        self::serve('blue');
        self::serve('blue');

        $flags->value('k', self::ctx(), 'grey', false);
        self::assertCount(2, $this->handles);
        self::assertTrue($this->handles[0]->closed);
        self::assertTrue($this->handles[1]->closed);
        $flags->value('k', self::ctx(), 'grey', false);
        $this->now += 1;
        $flags->value('k', self::ctx(), 'grey', false);

        self::assertSame(3, self::asked());
        self::assertCount(3, $this->handles, 'the reconnect after the 1 s backoff');
        self::assertSame([FlagStream::CONNECT_WAIT], $this->handles[0]->awaits);
        self::assertSame([FlagStream::CONNECT_WAIT], $this->handles[1]->awaits);
        self::assertSame([], $this->handles[2]->awaits);
    }

    public function testACallerMistakeNeitherStartsTheStreamNorAsks(): void
    {
        $flags = $this->flags();
        $flags->value('bad key', self::ctx(), 'grey', false);
        $flags->value('k', new FlagContext(), 'grey', false);

        self::assertSame([], $this->handles);
        self::assertSame(0, self::asked());
    }

    public function testAnEventDropsTheNamedKeyAtOnceAndAKillReturnsTheDefault(): void
    {
        $flags = $this->flags();
        $this->prime($flags);
        self::server()->expect(200, '{"key":"k","value":null,"reason":"killed"}');

        $this->stream()->event('flags_changed', '{"reason":"kill","keys":["k"]}');
        $detail = $flags->detail('k', self::ctx(), 'grey', false);

        self::assertSame('grey', $detail->value);
        self::assertSame('killed', $detail->reason);
        self::assertSame(2, self::asked());
    }

    public function testAnEventBufferedOnTheSocketIsAppliedBeforeTheCacheIsRead(): void
    {
        $flags = $this->flags();
        $this->prime($flags);
        $stream = $this->stream();
        $stream->script = [fn () => $stream->event('flags_changed', '{"keys":["k"]}')];
        self::serve('green');

        self::assertSame('green', $flags->value('k', self::ctx(), 'grey', false));
        self::assertSame(2, self::asked());
    }

    public function testAnEventForAnotherKeyKeepsTheEntryAndAnEmptyListDropsEveryEntry(): void
    {
        $flags = $this->flags();
        $this->prime($flags);

        $this->stream()->event('flags_changed', '{"keys":["other"]}');
        $flags->value('k', self::ctx(), 'grey', false);
        self::assertSame(1, self::asked());

        self::serve('green');
        $this->stream()->event('flags_changed', '{"keys":[]}');
        self::assertSame('green', $flags->value('k', self::ctx(), 'grey', false));
        self::assertSame(2, self::asked());
    }

    public function testAMalformedEventDropsEveryEntry(): void
    {
        $flags = $this->flags();
        $this->prime($flags);
        self::serve('green');

        $this->stream()->event('flags_changed', 'garbage');

        self::assertSame('green', $flags->value('k', self::ctx(), 'grey', false));
    }

    public function testAKeyDroppedWhileItsReadWasInFlightIsNotTrustedAfterwards(): void
    {
        $flags = $this->flags();
        $this->prime($flags);
        $this->stream()->event('flags_changed', '{"keys":["k"]}');
        $stream = $this->stream();
        $stream->script = [
            static fn () => null,
            fn () => $stream->event('flags_changed', '{"keys":["k"]}'),
        ];
        self::serve('stale');
        self::serve('fresh');

        self::assertSame('stale', $flags->value('k', self::ctx(), 'grey', false));
        self::assertSame('fresh', $flags->value('k', self::ctx(), 'grey', false));
        self::assertSame(3, self::asked());
    }

    public function testADropOfAnotherKeyWhileInFlightKeepsTheAnswerTrusted(): void
    {
        $flags = $this->flags();
        $this->prime($flags);
        $this->stream()->event('flags_changed', '{"keys":["k"]}');
        $stream = $this->stream();
        $stream->script = [
            static fn () => null,
            fn () => $stream->event('flags_changed', '{"keys":["other"]}'),
        ];
        self::serve('blue');

        $flags->value('k', self::ctx(), 'grey', false);
        $flags->value('k', self::ctx(), 'grey', false);

        self::assertSame(2, self::asked());
    }

    public function testAnAnswerFromBeforeTheCurrentConnectionIsNotFresh(): void
    {
        $flags = $this->flags();
        $this->prime($flags);
        $this->stream()->end();
        $this->now += 1;
        self::serve('x', 'other');
        $flags->value('other', self::ctx(), 'grey', false);
        self::assertCount(2, $this->handles, 'the reconnect is due after 1 s');
        $this->stream()->open();
        self::serve('green');

        self::assertSame('green', $flags->value('k', self::ctx(), 'grey', false));
        self::assertSame(3, self::asked());
    }

    public function testAnAnswerIsFreshForSixtySecondsAndNoLonger(): void
    {
        $flags = $this->flags();
        $this->prime($flags);

        $this->now += 60;
        $flags->value('k', self::ctx(), 'grey', false);
        self::assertSame(1, self::asked());

        $this->now += 0.001;
        self::serve('green');
        self::assertSame('green', $flags->value('k', self::ctx(), 'grey', false));
        self::assertSame(2, self::asked());
    }

    public function testOnceTheStreamIsGoneEveryReadAsksAndTheCacheServesOnlyAFailure(): void
    {
        $flags = $this->flags();
        $this->prime($flags);
        $this->stream()->end();
        self::serve('green');
        self::failWith();

        self::assertSame('green', $flags->value('k', self::ctx(), 'grey', false));
        $detail = $flags->detail('k', self::ctx(), 'grey', false);

        self::assertSame('green', $detail->value);
        self::assertSame('cached', $detail->reason);
        self::assertNull($detail->errorCode);
        self::assertSame(1, $detail->variationId);
        self::assertSame(3, self::asked());
    }

    /** The F11 race itself, still reachable when flagTimeout leaves no time to wait it out. */
    public function testAnAnswerFetchedBeforeTheStreamOpenedIsNeverFresh(): void
    {
        $this->onAwait = function (FakeStreamHandle $handle, float $seconds): void {
            $this->now += $seconds;
            $handle->script = [$handle->open(...)];
        };
        $flags = $this->flags(['flagTimeout' => FlagStream::CONNECT_WAIT]);
        self::serve('blue');
        self::serve('blue');

        $flags->value('k', self::ctx(), 'grey', false);
        self::assertCount(1, $this->handles, 'the wait spent the whole budget, so there is no retry');
        $flags->value('k', self::ctx(), 'grey', false);
        $flags->value('k', self::ctx(), 'grey', false);

        self::assertSame(2, self::asked(), 'the second answer, made while connected, is the one cached');
    }

    public function testCloseEndsTheStreamAndLaterReadsAskTheServer(): void
    {
        $flags = $this->flags();
        $this->prime($flags);
        self::serve('blue');

        $flags->close();
        $flags->value('k', self::ctx(), 'grey', false);

        self::assertTrue($this->stream()->closed);
        self::assertCount(1, $this->handles);
        self::assertSame(2, self::asked());
    }

    public function testWithTheStreamOffNoStreamOpensAndEveryReadAsks(): void
    {
        $flags = $this->flags(['flagStream' => false]);
        self::serve('blue');
        self::serve('blue');
        self::failWith();

        $flags->value('k', self::ctx(), 'grey', false);
        $flags->value('k', self::ctx(), 'grey', false);
        $detail = $flags->detail('k', self::ctx(), 'grey', false);

        self::assertSame([], $this->handles);
        self::assertSame(3, self::asked());
        self::assertSame('cached', $detail->reason);
        self::assertSame('blue', $detail->value);
    }

    public function testAllFlagsNeitherStartsTheStreamNorReadsOrFillsTheCache(): void
    {
        $flags = $this->flags();
        self::server()->expect(200, '{"flags":[{"key":"k","value":"blue","variationId":1}]}');
        self::failWith();

        $flags->all(self::ctx());
        self::assertSame([], $this->handles);
        $detail = $flags->detail('k', self::ctx(), 'grey', false);

        self::assertSame('grey', $detail->value);
        self::assertSame('error', $detail->reason);
    }

    // -- last-known value on failure -----------------------------------------

    /** @return iterable<string, array{int}> */
    public static function recoverable(): iterable
    {
        yield '503' => [503];
        yield '500' => [500];
        yield '429' => [429];
        yield '408' => [408];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('recoverable')]
    public function testAnOutageServesTheLastAnswerWithReasonCached(int $status): void
    {
        $flags = $this->flags(['flagStream' => false]);
        self::serve('blue');
        self::failWith($status);

        $flags->value('k', self::ctx(), 'grey', false);
        $detail = $flags->detail('k', self::ctx(), 'grey', false);

        self::assertSame('blue', $detail->value);
        self::assertSame('cached', $detail->reason);
        self::assertNull($detail->error);
    }

    public function testAnUnreadableAnswerServesTheLastAnswer(): void
    {
        $flags = $this->flags(['flagStream' => false]);
        self::serve('blue');
        self::server()->expect(200, '["not","a","flag"]');

        $flags->value('k', self::ctx(), 'grey', false);

        self::assertSame('cached', $flags->detail('k', self::ctx(), 'grey', false)->reason);
    }

    public function testATimeoutServesTheLastAnswer(): void
    {
        $flags = $this->flags(['flagStream' => false, 'flagTimeout' => 0.2]);
        self::serve('blue');
        self::server()->expect(200, '{"key":"k","value":"late"}', [], 1_000);

        $flags->value('k', self::ctx(), 'grey', false);

        self::assertSame('cached', $flags->detail('k', self::ctx(), 'grey', false)->reason);
    }

    public function testAnUnreachableServiceServesTheLastAnswer(): void
    {
        $flags = $this->flags(['flagStream' => false]);
        self::serve('blue');
        $flags->value('k', self::ctx(), 'grey', false);

        $this->config = $this->config->merge(['host' => '127.0.0.1:1']);
        $this->transport->setConfig($this->config);

        self::assertSame('cached', $flags->detail('k', self::ctx(), 'grey', false)->reason);
    }

    /** @return iterable<string, array{int}> */
    public static function notAnOutage(): iterable
    {
        yield '400' => [400];
        yield '401' => [401];
        yield '403' => [403];
    }

    /**
     * A wrong request or a wrong key is not something the cache can paper over, and it says nothing
     * about the flag, so the entry stays for a later outage.
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('notAnOutage')]
    public function testARejectedReadDoesNotFallBackAndDoesNotEraseTheEntry(int $status): void
    {
        $flags = $this->flags(['flagStream' => false]);
        self::serve('blue');
        self::failWith($status);
        self::failWith();

        $flags->value('k', self::ctx(), 'grey', false);
        $rejected = $flags->detail('k', self::ctx(), 'grey', false);
        $outage = $flags->detail('k', self::ctx(), 'grey', false);

        self::assertSame('grey', $rejected->value);
        self::assertSame('error', $rejected->reason);
        self::assertSame('cached', $outage->reason);
    }

    public function testADeletedFlagIsForgottenAndNeverComesBackDuringAnOutage(): void
    {
        $flags = $this->flags(['flagStream' => false]);
        self::serve('blue');
        self::failWith(404);
        self::failWith();

        $flags->value('k', self::ctx(), 'grey', false);
        $gone = $flags->detail('k', self::ctx(), 'grey', false);
        $outage = $flags->detail('k', self::ctx(), 'grey', false);

        self::assertSame('FLAG_NOT_FOUND', $gone->errorCode);
        self::assertSame('grey', $outage->value);
        self::assertSame('GENERAL', $outage->errorCode);
    }

    public function testAKilledFlagIsForgottenAndNeverComesBackDuringAnOutage(): void
    {
        $flags = $this->flags(['flagStream' => false]);
        self::serve('blue');
        self::server()->expect(200, '{"key":"k","value":null,"reason":"killed"}');
        self::failWith();

        $flags->value('k', self::ctx(), 'grey', false);
        $flags->value('k', self::ctx(), 'grey', false);
        $outage = $flags->detail('k', self::ctx(), 'grey', false);

        self::assertSame('grey', $outage->value);
        self::assertSame('error', $outage->reason);
    }

    public function testTheLastAnswerIsServedForTwentyFourHoursAndNoLonger(): void
    {
        $flags = $this->flags(['flagStream' => false]);
        self::serve('blue');
        self::failWith();
        self::failWith();
        self::failWith();
        $flags->value('k', self::ctx(), 'grey', false);

        $this->now += 86_400;
        self::assertSame('cached', $flags->detail('k', self::ctx(), 'grey', false)->reason);
        $this->now += 0.001;
        self::assertSame('error', $flags->detail('k', self::ctx(), 'grey', false)->reason);
        $this->now -= 1;
        self::assertSame('error', $flags->detail('k', self::ctx(), 'grey', false)->reason, 'expired is gone');
    }

    public function testACachedValueIsTypeCheckedAgainstTheNewDefault(): void
    {
        $flags = $this->flags(['flagStream' => false]);
        self::serve('blue');
        self::failWith();
        $flags->value('k', self::ctx(), 'grey', false);

        $detail = $flags->detail('k', self::ctx(), false, false);

        self::assertFalse($detail->value);
        self::assertSame('error', $detail->reason);
        self::assertSame('TYPE_MISMATCH', $detail->errorCode);
    }

    public function testADisableExposureReadSharesTheCacheWithARecordedRead(): void
    {
        $flags = $this->flags(['flagStream' => false]);
        self::serve('blue');
        self::failWith();

        $flags->value('k', self::ctx(), 'grey', false);

        self::assertSame('cached', $flags->detail('k', self::ctx(), 'grey', true)->reason);
    }

    public function testAFreshAnswerFromADisableExposureReadDoesNotAnswerALaterRecordedRead(): void
    {
        $flags = $this->flags();
        $all = '{"flags":[{"key":"k","value":"blue","valueType":"string","variationId":1,"reason":"targeted"}]}';
        self::server()->expect(200, $all);
        self::server()->expect(200, $all);
        $flags->value('k', self::ctx(), 'grey', true);
        $this->stream()->open();
        $flags->value('k', self::ctx(), 'grey', true);
        $before = self::asked();
        self::serve('blue');

        $flags->value('k', self::ctx(), 'grey', false);

        self::assertSame($before + 1, self::asked());
    }

    public function testARecordingReadInAnotherSessionIsNotAnsweredFromTheCache(): void
    {
        $flags = $this->flags();
        $this->prime($flags, 'k', new FlagContext('u-1', null, 's-1'));
        $before = self::asked();
        self::serve('blue');

        $flags->value('k', new FlagContext('u-1', null, 's-2'), 'grey', false);

        self::assertSame($before + 1, self::asked());
    }

    public function testASessionIdOnlyDifferingInWhitespaceOrBlanknessIsTheSameSession(): void
    {
        $flags = $this->flags();
        $this->prime($flags, 'k', new FlagContext('u-1', null, 's-1'));
        $before = self::asked();

        $flags->value('k', new FlagContext('u-1', null, ' s-1 '), 'grey', false);
        self::assertSame($before, self::asked());

        $flags = $this->flags();
        $this->prime($flags, 'k', new FlagContext('u-1', null, '  '));
        $before = self::asked();
        $flags->value('k', new FlagContext('u-1'), 'grey', false);
        self::assertSame($before, self::asked());
    }

    public function testADisableExposureReadStillUsesAFreshEntryFromAnotherSession(): void
    {
        $flags = $this->flags();
        $this->prime($flags, 'k', new FlagContext('u-1', null, 's-1'));
        $before = self::asked();

        $flags->value('k', new FlagContext('u-1', null, 's-2'), 'grey', true);

        self::assertSame($before, self::asked());
    }

    public function testAnUnknownKeyOnADisableExposureReadForgetsTheEntry(): void
    {
        $flags = $this->flags(['flagStream' => false]);
        self::serve('blue');
        self::server()->expect(200, '{"flags":[]}');
        self::failWith();

        $flags->value('k', self::ctx(), 'grey', false);
        $flags->value('k', self::ctx(), 'grey', true);

        self::assertSame('error', $flags->detail('k', self::ctx(), 'grey', false)->reason);
    }

    // -- the cache key is the identity the server buckets on ---------------------

    public function testAnotherUserDoesNotGetMyValue(): void
    {
        $flags = $this->flags(['flagStream' => false]);
        self::serve('blue');
        self::failWith();
        $flags->value('k', self::ctx('u-1'), 'grey', false);

        self::assertSame('grey', $flags->value('k', self::ctx('u-2'), 'grey', false));
    }

    public function testAnotherKeyDoesNotGetThisKeysValue(): void
    {
        $flags = $this->flags(['flagStream' => false]);
        self::serve('blue');
        self::failWith();
        $flags->value('k', self::ctx(), 'grey', false);

        self::assertSame('grey', $flags->value('k2', self::ctx(), 'grey', false));
    }

    public function testAProfileIdWinsOverTheUserIdAsOnTheServer(): void
    {
        $flags = $this->flags(['flagStream' => false]);
        self::serve('blue');
        self::failWith();
        $flags->value('k', self::ctx('u-1', 'p-1'), 'grey', false);

        self::assertSame('blue', $flags->value('k', self::ctx('u-2', 'p-1'), 'grey', false));
    }

    public function testAUserIdEqualToAProfileIdIsADifferentIdentity(): void
    {
        $flags = $this->flags(['flagStream' => false]);
        self::serve('blue');
        self::failWith();
        $flags->value('k', self::ctx('x', 'x'), 'grey', false);

        self::assertSame('grey', $flags->value('k', self::ctx('x'), 'grey', false));
    }

    public function testKeysAndIdsContainingSeparatorsCannotCollide(): void
    {
        $flags = $this->flags(['flagStream' => false]);
        self::serve('blue', 'a');
        self::failWith();
        $flags->value('a', self::ctx('b","user","c'), 'grey', false);

        self::assertSame('grey', $flags->value('a', self::ctx('b'), 'grey', false));
    }

    public function testABlankProfileIdKeysOnTheUser(): void
    {
        $flags = $this->flags(['flagStream' => false]);
        self::serve('blue');
        self::failWith();
        $flags->value('k', self::ctx('u-1', ' '), 'grey', false);

        self::assertSame('blue', $flags->value('k', self::ctx('u-1'), 'grey', false));
    }

    public function testWithoutASourceIdAProfileIdCannotKeySoTheUserDoes(): void
    {
        $flags = $this->flags(['flagStream' => false, 'sourceId' => null]);
        self::serve('blue');
        self::failWith();
        $flags->value('k', self::ctx('u-1', 'p-1'), 'grey', false);

        self::assertSame('blue', $flags->value('k', self::ctx('u-1', 'p-2'), 'grey', false));
    }

    public function testAnotherClientKeepsItsOwnCache(): void
    {
        $first = $this->flags(['flagStream' => false]);
        self::serve('blue');
        $first->value('k', self::ctx(), 'grey', false);
        $second = $this->flags(['flagStream' => false]);
        self::failWith();

        self::assertSame('grey', $second->value('k', self::ctx(), 'grey', false));
    }

    // -- bounded ---------------------------------------------------------------

    public function testDropsTheOldestEntryAndARefreshMakesAnEntryNewAgain(): void
    {
        $flags = $this->flags(['flagStream' => false], 2);
        self::serve('a1', 'a');
        self::serve('b1', 'b');
        self::serve('a2', 'a');
        self::serve('c1', 'c');
        $flags->value('a', self::ctx(), 'x', false);
        $flags->value('b', self::ctx(), 'x', false);
        $flags->value('a', self::ctx(), 'x', false);
        $flags->value('c', self::ctx(), 'x', false);
        self::failWith();
        self::failWith();
        self::failWith();

        self::assertSame('x', $flags->value('b', self::ctx(), 'x', false), 'b was the oldest');
        self::assertSame('a2', $flags->value('a', self::ctx(), 'x', false));
        self::assertSame('c1', $flags->value('c', self::ctx(), 'x', false));
    }

    public function testHoldsExactlyCacheMaxEntries(): void
    {
        $flags = $this->flags(['flagStream' => false], 2);
        self::serve('a1', 'a');
        self::serve('b1', 'b');
        $flags->value('a', self::ctx(), 'x', false);
        $flags->value('b', self::ctx(), 'x', false);
        self::failWith();
        self::failWith();

        self::assertSame('a1', $flags->value('a', self::ctx(), 'x', false));
        self::assertSame('b1', $flags->value('b', self::ctx(), 'x', false));
    }

    public function testAnIdThatIsNotUtf8NeverThrows(): void
    {
        $flags = $this->flags(['flagStream' => false]);

        $detail = $flags->detail('k', self::ctx("\xff"), 'grey', false);

        self::assertSame('grey', $detail->value);
        self::assertSame('error', $detail->reason);
    }
}
