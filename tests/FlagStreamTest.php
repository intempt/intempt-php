<?php

/**
 * The `/flags/stream` connection state (F15, contract C2), with the socket and the clock faked:
 * PHP has no timer, so every deadline is checked when a read pumps the stream.
 *
 * Copyright 2026 Intempt Technologies
 * Licensed under the Apache License, Version 2.0.
 */

declare(strict_types=1);

namespace Intempt\Tests;

use Intempt\FlagStream;
use PHPUnit\Framework\TestCase as BaseTestCase;

final class FlagStreamTest extends BaseTestCase
{
    private float $now = 1_000.0;
    private int $pid = 100;
    /** @var list<FakeStreamHandle> */
    private array $handles = [];
    /** @var list<list<string>> */
    private array $changes = [];
    /** @var list<bool> */
    private array $states = [];
    /** @var (\Closure(FakeStreamHandle): void)|null applied to the next handle opened, then cleared */
    private ?\Closure $onNextOpen = null;
    private int $throwOnOpen = 0;

    private function stream(): FlagStream
    {
        return new FlagStream(
            function (\Closure $onOpen, \Closure $onMessage, \Closure $onClose): FakeStreamHandle {
                if ($this->throwOnOpen > 0) {
                    --$this->throwOnOpen;

                    throw new \RuntimeException('cannot open');
                }
                $handle = new FakeStreamHandle($onOpen, $onMessage, $onClose);
                if ($this->onNextOpen !== null) {
                    ($this->onNextOpen)($handle);
                    $this->onNextOpen = null;
                }

                return $this->handles[] = $handle;
            },
            function (array $keys): void {
                $this->changes[] = $keys;
            },
            function (bool $connected): void {
                $this->states[] = $connected;
            },
            fn (): float => $this->now,
            fn (): int => $this->pid,
        );
    }

    /** A wait that sees no answer: the whole window passes. */
    private function timesOut(FakeStreamHandle $handle, float $seconds): void
    {
        $this->now += $seconds;
    }

    private function last(): FakeStreamHandle
    {
        return $this->handles[count($this->handles) - 1];
    }

    /** Ends the current connection and returns the seconds until the stream opened the next one. */
    private function retryDelay(FlagStream $stream): float
    {
        $opened = count($this->handles);
        $this->last()->end();
        $start = $this->now;
        while (count($this->handles) === $opened) {
            $this->now += 0.25;
            $stream->pump();
            self::assertLessThan($start + 120, $this->now, 'never reconnected');
        }

        return $this->now - $start;
    }

    public function testStartOpensOneConnectionAndAStartedStreamDoesNotOpenAnother(): void
    {
        $stream = $this->stream();
        self::assertSame([], $this->handles);

        $stream->start();
        $stream->start();
        $this->last()->open();
        $stream->start();

        self::assertCount(1, $this->handles);
    }

    public function testPumpReadsTheOpenConnectionAndDoesNothingBeforeStart(): void
    {
        $stream = $this->stream();
        $stream->pump();
        self::assertSame([], $this->handles);

        $stream->start();
        $stream->pump();
        $stream->pump();

        self::assertSame(2, $this->last()->pumps);
    }

    public function testTheFirstAttemptOpeningWithinItsWindowNeedsNoRetry(): void
    {
        $stream = $this->stream();
        $stream->start();
        $this->last()->opensWhenAwaited = true;

        $stream->awaitOpen(2.0);

        self::assertTrue($stream->connected());
        self::assertCount(1, $this->handles);
        self::assertSame([FlagStream::CONNECT_WAIT], $this->last()->awaits);
        self::assertSame([true], $this->states);
    }

    public function testAFirstAttemptNotOpenAfterItsWindowIsAbandonedForOneImmediateRetryThatIsAwaited(): void
    {
        $stream = $this->stream();
        $stream->start();
        $first = $this->last();
        $first->onAwait = $this->timesOut(...);
        $this->onNextOpen = static function (FakeStreamHandle $retry): void {
            $retry->opensWhenAwaited = true;
        };

        $stream->awaitOpen(2.0);

        self::assertTrue($first->closed, 'the first attempt is abandoned');
        self::assertCount(2, $this->handles);
        self::assertSame([FlagStream::CONNECT_WAIT], $this->last()->awaits);
        self::assertTrue($stream->connected());
        $first->open();
        self::assertSame([true], $this->states, 'the abandoned attempt can no longer report');
    }

    public function testARefusedFirstAttemptIsRetriedAtOnceWithoutBackoff(): void
    {
        $stream = $this->stream();
        $stream->start();
        $this->last()->onAwait = static fn (FakeStreamHandle $handle): mixed => $handle->end();
        $this->onNextOpen = static function (FakeStreamHandle $retry): void {
            $retry->opensWhenAwaited = true;
        };

        $stream->awaitOpen(2.0);

        self::assertCount(2, $this->handles);
        self::assertTrue($stream->connected());
    }

    public function testAnOpenerThatThrowsOnTheFirstAttemptIsRetriedAtOnce(): void
    {
        $this->throwOnOpen = 1;
        $stream = $this->stream();
        $stream->start();
        self::assertSame([], $this->handles);

        $stream->awaitOpen(2.0);

        self::assertCount(1, $this->handles);
        self::assertSame([FlagStream::CONNECT_WAIT], $this->last()->awaits);
    }

    public function testARetryThatTimesOutIsAbandonedAndTheStreamFallsBackToItsOneSecondBackoff(): void
    {
        $stream = $this->stream();
        $stream->start();
        $this->last()->onAwait = $this->timesOut(...);
        $this->onNextOpen = function (FakeStreamHandle $retry): void {
            $retry->onAwait = $this->timesOut(...);
        };

        $stream->awaitOpen(2.0);

        self::assertCount(2, $this->handles);
        self::assertTrue($this->last()->closed, 'the retry is abandoned');
        self::assertFalse($stream->connected());
        $this->now += 0.999;
        $stream->pump();
        self::assertCount(2, $this->handles);
        $this->now += 0.001;
        $stream->pump();
        self::assertCount(3, $this->handles);
        self::assertSame(2.0, $this->retryDelay($stream));
    }

    public function testARefusedRetryFallsBackToTheOneSecondBackoff(): void
    {
        $stream = $this->stream();
        $stream->start();
        $this->last()->onAwait = static fn (FakeStreamHandle $handle): mixed => $handle->end();
        $this->onNextOpen = static function (FakeStreamHandle $retry): void {
            $retry->onAwait = static fn (FakeStreamHandle $handle): mixed => $handle->end();
        };

        $stream->awaitOpen(2.0);

        self::assertCount(2, $this->handles);
        self::assertFalse($stream->connected());
        $this->now += 0.999;
        $stream->pump();
        self::assertCount(2, $this->handles);
        $this->now += 0.001;
        $stream->pump();
        self::assertCount(3, $this->handles);
    }

    public function testTheRetryWindowIsWhatIsLeftOfTheBudget(): void
    {
        $stream = $this->stream();
        $stream->start();
        $this->last()->onAwait = $this->timesOut(...);

        $stream->awaitOpen(0.7);

        self::assertCount(2, $this->handles);
        self::assertEqualsWithDelta(0.2, $this->last()->awaits[0], 1e-9);
    }

    public function testABudgetSpentOnTheFirstAttemptLeavesItInFlightWithNoRetry(): void
    {
        $stream = $this->stream();
        $stream->start();
        $this->last()->onAwait = $this->timesOut(...);

        $stream->awaitOpen(0.4);

        self::assertCount(1, $this->handles);
        self::assertSame([0.4], $this->last()->awaits);
        self::assertFalse($this->last()->closed);
        $this->last()->open();
        self::assertTrue($stream->connected());
    }

    public function testOnlyTheFirstAwaitOfAClientWaitsAndLaterReconnectsAreNeverWaitedFor(): void
    {
        $stream = $this->stream();
        $stream->start();
        $this->last()->opensWhenAwaited = true;
        $stream->awaitOpen(2.0);
        $this->last()->end();
        $this->now += 1;
        $stream->pump();
        $stream->awaitOpen(2.0);
        $stream->awaitOpen(2.0);

        self::assertCount(2, $this->handles);
        self::assertSame([], $this->last()->awaits);
    }

    public function testAwaitOpenAfterCloseDoesNothing(): void
    {
        $stream = $this->stream();
        $stream->start();
        $stream->close();

        $stream->awaitOpen(2.0);

        self::assertCount(1, $this->handles);
        self::assertSame([], $this->last()->awaits);
    }

    public function testRetriesAfterOneSecondDoublingToASixtySecondCeiling(): void
    {
        $stream = $this->stream();
        $stream->start();

        $delays = [];
        for ($i = 0; $i < 8; ++$i) {
            $delays[] = $this->retryDelay($stream);
        }

        self::assertSame([1.0, 2.0, 4.0, 8.0, 16.0, 32.0, 60.0, 60.0], $delays);
    }

    public function testDoesNotReconnectBeforeTheDelayHasPassed(): void
    {
        $stream = $this->stream();
        $stream->start();
        $this->last()->end();

        $this->now += 0.99;
        $stream->pump();
        $stream->start();

        self::assertCount(1, $this->handles);
    }

    public function testStartsOverAtOneSecondAfterAConnectionWasMade(): void
    {
        $stream = $this->stream();
        $stream->start();
        $this->retryDelay($stream);
        $this->retryDelay($stream);
        $this->last()->open();

        self::assertSame(1.0, $this->retryDelay($stream));
    }

    public function testReportsConnectedOnlyBetweenOpenAndClose(): void
    {
        $stream = $this->stream();
        $stream->start();
        self::assertFalse($stream->connected());

        $this->last()->open();
        self::assertTrue($stream->connected());
        $this->last()->open();

        $this->last()->end();
        self::assertFalse($stream->connected());

        self::assertSame([true, false], $this->states);
    }

    public function testCloseIsFinalClosesTheConnectionAndNeverReconnects(): void
    {
        $stream = $this->stream();
        $stream->start();
        $this->last()->open();

        $stream->close();
        $this->now += 3_600;
        $stream->pump();
        $stream->start();

        self::assertTrue($this->last()->closed);
        self::assertFalse($stream->connected());
        self::assertCount(1, $this->handles);
        self::assertSame([true, false], $this->states);
    }

    public function testCloseCancelsAPendingReconnect(): void
    {
        $stream = $this->stream();
        $stream->start();
        $this->last()->end();
        $stream->close();
        $this->now += 3_600;
        $stream->pump();

        self::assertCount(1, $this->handles);
    }

    public function testAClosedConnectionIsNotPumpedAgain(): void
    {
        $stream = $this->stream();
        $stream->start();
        $handle = $this->last();
        $handle->end();
        $stream->pump();

        self::assertSame(0, $handle->pumps);
    }

    public function testAFlagsChangedEventBecomesItsKeys(): void
    {
        $stream = $this->stream();
        $stream->start();
        $this->last()->open();

        $this->last()->event('flags_changed', '{"reason":"kill","keys":["a","b"]}');
        $this->last()->event('heartbeat', '{"keys":["c"]}');
        $this->last()->event('message', '{"keys":["d"]}');

        self::assertSame([['a', 'b']], $this->changes);
    }

    /** @return iterable<string, array{string}> */
    public static function malformed(): iterable
    {
        yield 'not json' => ['nope'];
        yield 'no keys' => ['{"reason":"kill"}'];
        yield 'keys not a list' => ['{"keys":"a"}'];
        yield 'a key not a string' => ['{"keys":["a",1]}'];
        yield 'a json array' => ['["a"]'];
        yield 'a json scalar' => ['7'];
        yield 'keys an object' => ['{"keys":{"x":"a"}}'];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('malformed')]
    public function testAMalformedEventDropsEverything(string $data): void
    {
        $stream = $this->stream();
        $stream->start();

        $this->last()->event('flags_changed', $data);

        self::assertSame([[]], $this->changes);
    }

    public function testAnEmptyKeyListIsPassedOnAsDropEverything(): void
    {
        $stream = $this->stream();
        $stream->start();

        $this->last()->event('flags_changed', '{"keys":[]}');

        self::assertSame([[]], $this->changes);
    }

    public function testCallbacksFromAnEndedConnectionAreIgnored(): void
    {
        $stream = $this->stream();
        $stream->start();
        $old = $this->last();
        $this->retryDelay($stream);

        $old->open();
        $old->event('flags_changed', '{"keys":["a"]}');
        $old->end();

        self::assertFalse($stream->connected());
        self::assertSame([], $this->changes);
        self::assertSame([], $this->states);
        self::assertCount(2, $this->handles);
        $this->now += 3_600;
        $stream->pump();
        self::assertCount(2, $this->handles);
    }

    public function testCallbacksAfterCloseAreIgnored(): void
    {
        $stream = $this->stream();
        $stream->start();
        $handle = $this->last();
        $stream->close();

        $handle->open();
        $handle->event('flags_changed', '{"keys":["a"]}');

        self::assertFalse($stream->connected());
        self::assertSame([], $this->changes);
    }

    public function testAForkedChildAbandonsTheParentsConnectionAndOpensItsOwn(): void
    {
        $stream = $this->stream();
        $stream->start();
        $parent = $this->last();
        $parent->open();

        $this->pid = 101;
        $stream->pump();

        self::assertFalse($stream->connected());
        self::assertSame([true, false], $this->states);
        self::assertFalse($parent->closed, "closing the parent's socket from the child ends the parent's stream");
        self::assertSame(0, $parent->pumps);

        $stream->start();
        self::assertCount(2, $this->handles);
        $parent->event('flags_changed', '{"keys":["a"]}');
        self::assertSame([], $this->changes);
    }

    public function testAForkedChildForgetsThePendingBackoff(): void
    {
        $stream = $this->stream();
        $stream->start();
        $this->retryDelay($stream);
        $this->retryDelay($stream);
        $this->last()->end();

        $this->pid = 101;
        $stream->start();

        self::assertCount(4, $this->handles);
        self::assertSame(1.0, $this->retryDelay($stream));
    }

    public function testAForkedChildsCloseLeavesTheParentsConnectionOpen(): void
    {
        $stream = $this->stream();
        $stream->start();
        $parent = $this->last();
        $parent->open();

        $this->pid = 101;
        $stream->close();

        self::assertFalse($parent->closed, "closing the parent's socket from the child ends the parent's stream");
        self::assertFalse($stream->connected());
        $stream->start();
        self::assertCount(1, $this->handles, 'a closed stream reconnected');
    }

    public function testTheForkCheckAlsoRunsOnStart(): void
    {
        $stream = $this->stream();
        $stream->start();
        $this->last()->open();

        $this->pid = 101;
        $stream->start();

        self::assertCount(2, $this->handles);
        self::assertFalse($stream->connected());
    }

    public function testAnOpenerThatThrowsIsADroppedStreamRetriedWithBackoff(): void
    {
        $opens = 0;
        $stream = new FlagStream(
            function () use (&$opens): never {
                ++$opens;

                throw new \RuntimeException('no curl');
            },
            static function (): void {
            },
            static function (): void {
            },
            fn (): float => $this->now,
        );

        $stream->start();
        $stream->start();
        $this->now += 0.99;
        $stream->pump();
        self::assertSame(1, $opens);
        $this->now += 0.01;
        $stream->pump();
        self::assertSame(2, $opens);
        self::assertFalse($stream->connected());
    }

    public function testAConnectionThatEndsWhileItIsBeingOpenedIsNotKept(): void
    {
        $handles = [];
        $stream = new FlagStream(
            function (\Closure $onOpen, \Closure $onMessage, \Closure $onClose) use (&$handles): FakeStreamHandle {
                $handle = $handles[] = new FakeStreamHandle($onOpen, $onMessage, $onClose);
                if (count($handles) === 1) {
                    $onClose();
                }

                return $handle;
            },
            static function (): void {
            },
            static function (): void {
            },
            fn (): float => $this->now,
        );

        $stream->start();
        $stream->pump();
        self::assertSame(0, $handles[0]->pumps);
        $this->now += 1;
        $stream->pump();
        self::assertCount(2, $handles);
    }
}
