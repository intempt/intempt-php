<?php

/**
 * The last-known flag cache: every read asks `POST /v1/choose`, and the last answer for a key is
 * served for 24 h only when that read fails with an outage (timeout, network, server, parse). The
 * flag route is a real socket; the clock is faked.
 *
 * Copyright 2026 Intempt Technologies
 * Licensed under the Apache License, Version 2.0.
 */

declare(strict_types=1);

namespace Intempt\Tests;

use Intempt\Config;
use Intempt\Exposures;
use Intempt\FlagContext;
use Intempt\Flags;
use Intempt\Transport;

final class FlagCacheTest extends TestCase
{
    private float $now = 1_000.0;
    private Config $config;
    private Transport $transport;

    /** @param array<string, mixed> $options */
    private function flags(array $options = [], int $cacheMax = Flags::CACHE_MAX): Flags
    {
        $this->config = Config::resolve(array_merge([
            'token' => self::TOKEN,
            'host' => self::server()->host(),
            'scheme' => 'http',
            'logger' => $this->logger,
        ], $options));

        $this->transport = new Transport($this->config, $this->config->credentials);
        $configClosure = fn (): Config => $this->config;

        return new Flags(
            $this->transport,
            $configClosure,
            new Exposures($this->transport, $configClosure),
            fn (): float => $this->now,
            $cacheMax,
        );
    }

    private static function ctx(string $userId = 'u-1', ?string $profileId = null): FlagContext
    {
        return new FlagContext(userId: $userId, profileId: $profileId);
    }

    private static function serve(mixed $value, string $key = 'k'): void
    {
        self::server()->expect(200, json_encode(['choices' => [], 'flags' => [$key => [
            'value' => $value,
            'valueType' => is_bool($value) ? 'boolean' : 'string',
            'variationId' => 1,
            'variant' => 'on',
        ]]], JSON_THROW_ON_ERROR));
    }

    private static function failWith(int $status = 503): void
    {
        self::server()->expect($status, '{}');
    }

    private static function asked(): int
    {
        return count(array_filter(
            self::server()->requests(),
            static fn (array $r): bool => $r['path'] === '/v1/choose'
        ));
    }

    public function testTheCacheConstantsAreTheContract(): void
    {
        self::assertSame(10_000, Flags::CACHE_MAX);
        self::assertSame(86_400.0, Flags::CACHE_TTL);
    }

    public function testEveryReadAsksTheServerEvenWithAWarmCache(): void
    {
        $flags = $this->flags();
        self::serve('blue');
        self::serve('green');

        self::assertSame('blue', $flags->value('k', self::ctx(), 'grey', false));
        self::assertSame('green', $flags->value('k', self::ctx(), 'grey', false));

        self::assertSame(2, self::asked());
    }

    public function testACallerMistakeDoesNotAsk(): void
    {
        $flags = $this->flags();
        $flags->value('bad key', self::ctx(), 'grey', false);
        $flags->value('k', new FlagContext(), 'grey', false);

        self::assertSame(0, self::asked());
    }

    public function testAnOutageServesTheLastAnswerWithItsFields(): void
    {
        $flags = $this->flags();
        self::serve('blue');
        self::failWith();
        $flags->value('k', self::ctx(), 'grey', false);

        $detail = $flags->detail('k', self::ctx(), 'grey', false);

        self::assertSame('blue', $detail->value);
        self::assertSame('cached', $detail->reason);
        self::assertNull($detail->errorCode);
        self::assertSame(1, $detail->variationId);
        self::assertSame('on', $detail->variant);
    }

    public function testAnAnswerWithoutTheKeyForgetsTheEntry(): void
    {
        $flags = $this->flags();
        self::serve('blue');
        self::server()->expect(200, '{"choices":[],"flags":{}}');
        self::failWith();

        $flags->value('k', self::ctx(), 'grey', false);
        $flags->value('k', self::ctx(), 'grey', false);

        self::assertSame('error', $flags->detail('k', self::ctx(), 'grey', false)->reason);
    }

    public function testAnAllFlagsReadNeitherReadsNorFillsTheCache(): void
    {
        $flags = $this->flags();
        self::serve('blue');
        self::failWith();

        $flags->all(self::ctx());
        $detail = $flags->detail('k', self::ctx(), 'grey', false);

        self::assertSame('grey', $detail->value);
        self::assertSame('error', $detail->reason);
    }

    public function testADisableExposureReadSharesTheCacheWithARecordedRead(): void
    {
        $flags = $this->flags();
        self::serve('blue');
        self::failWith();

        $flags->value('k', self::ctx(), 'grey', false);

        self::assertSame('cached', $flags->detail('k', self::ctx(), 'grey', true)->reason);
    }

    public function testAnUnknownKeyOnADisableExposureReadForgetsTheEntry(): void
    {
        $flags = $this->flags();
        self::serve('blue');
        self::server()->expect(200, '{"choices":[],"flags":{}}');
        self::failWith();

        $flags->value('k', self::ctx(), 'grey', false);
        $flags->value('k', self::ctx(), 'grey', true);

        self::assertSame('error', $flags->detail('k', self::ctx(), 'grey', false)->reason);
    }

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
        $flags = $this->flags([]);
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
        $flags = $this->flags([]);
        self::serve('blue');
        self::server()->expect(200, '["not","a","flag"]');

        $flags->value('k', self::ctx(), 'grey', false);

        self::assertSame('cached', $flags->detail('k', self::ctx(), 'grey', false)->reason);
    }

    public function testATimeoutServesTheLastAnswer(): void
    {
        $flags = $this->flags(['flagTimeout' => 0.2]);
        self::serve('blue');
        self::server()->expect(200, '{"choices":[],"flags":{"k":{"value":"late"}}}', [], 1_000);

        $flags->value('k', self::ctx(), 'grey', false);

        self::assertSame('cached', $flags->detail('k', self::ctx(), 'grey', false)->reason);
    }

    public function testAnUnreachableServiceServesTheLastAnswer(): void
    {
        $flags = $this->flags([]);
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
        yield '404' => [404];
    }

    /**
     * A wrong request or a wrong key is not something the cache can paper over, and it says nothing
     * about the flag, so the entry stays for a later outage.
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('notAnOutage')]
    public function testARejectedReadDoesNotFallBackAndDoesNotEraseTheEntry(int $status): void
    {
        $flags = $this->flags([]);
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

    public function testAKilledFlagIsForgottenAndNeverComesBackDuringAnOutage(): void
    {
        $flags = $this->flags([]);
        self::serve('blue');
        self::server()->expect(200, '{"choices":[],"flags":{"k":{"value":null,"reason":"killed"}}}');
        self::failWith();

        $flags->value('k', self::ctx(), 'grey', false);
        $flags->value('k', self::ctx(), 'grey', false);
        $outage = $flags->detail('k', self::ctx(), 'grey', false);

        self::assertSame('grey', $outage->value);
        self::assertSame('error', $outage->reason);
    }

    public function testTheLastAnswerIsServedForTwentyFourHoursAndNoLonger(): void
    {
        $flags = $this->flags([]);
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
        $flags = $this->flags([]);
        self::serve('blue');
        self::failWith();
        $flags->value('k', self::ctx(), 'grey', false);

        $detail = $flags->detail('k', self::ctx(), false, false);

        self::assertFalse($detail->value);
        self::assertSame('error', $detail->reason);
        self::assertSame('TYPE_MISMATCH', $detail->errorCode);
    }

    // -- the cache key is the identity the server buckets on ---------------------

    public function testAnotherUserDoesNotGetMyValue(): void
    {
        $flags = $this->flags([]);
        self::serve('blue');
        self::failWith();
        $flags->value('k', self::ctx('u-1'), 'grey', false);

        self::assertSame('grey', $flags->value('k', self::ctx('u-2'), 'grey', false));
    }

    public function testAnotherKeyDoesNotGetThisKeysValue(): void
    {
        $flags = $this->flags([]);
        self::serve('blue');
        self::failWith();
        $flags->value('k', self::ctx(), 'grey', false);

        self::assertSame('grey', $flags->value('k2', self::ctx(), 'grey', false));
    }

    public function testBothIdsKeyTheEntryBecauseTheServerPrefersTheProfile(): void
    {
        $flags = $this->flags([]);
        self::serve('blue');
        self::failWith();
        self::failWith();
        self::failWith();
        $flags->value('k', self::ctx('u-1', 'p-1'), 'grey', false);

        self::assertSame('blue', $flags->value('k', self::ctx('u-1', 'p-1'), 'grey', false));
        self::assertSame('grey', $flags->value('k', self::ctx('u-1', 'p-2'), 'grey', false));
        self::assertSame('grey', $flags->value('k', self::ctx('u-2', 'p-1'), 'grey', false));
    }

    public function testAUserIdEqualToAProfileIdIsADifferentIdentity(): void
    {
        $flags = $this->flags([]);
        self::serve('blue');
        self::failWith();
        $flags->value('k', self::ctx('', 'x'), 'grey', false);

        self::assertSame('grey', $flags->value('k', self::ctx('x'), 'grey', false));
    }

    public function testKeysAndIdsContainingSeparatorsCannotCollide(): void
    {
        $flags = $this->flags([]);
        self::serve('blue', 'a');
        self::failWith();
        $flags->value('a', self::ctx('b","user","c'), 'grey', false);

        self::assertSame('grey', $flags->value('a', self::ctx('b'), 'grey', false));
    }

    public function testABlankProfileIdKeysOnTheUser(): void
    {
        $flags = $this->flags([]);
        self::serve('blue');
        self::failWith();
        $flags->value('k', self::ctx('u-1', ' '), 'grey', false);

        self::assertSame('blue', $flags->value('k', self::ctx('u-1'), 'grey', false));
    }

    public function testAnotherClientKeepsItsOwnCache(): void
    {
        $first = $this->flags([]);
        self::serve('blue');
        $first->value('k', self::ctx(), 'grey', false);
        $second = $this->flags([]);
        self::failWith();

        self::assertSame('grey', $second->value('k', self::ctx(), 'grey', false));
    }

    // -- bounded ---------------------------------------------------------------

    public function testDropsTheOldestEntryAndARefreshMakesAnEntryNewAgain(): void
    {
        $flags = $this->flags([], 2);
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
        $flags = $this->flags([], 2);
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
        $flags = $this->flags([]);

        $detail = $flags->detail('k', self::ctx("\xff"), 'grey', false);

        self::assertSame('grey', $detail->value);
        self::assertSame('error', $detail->reason);
    }
}
