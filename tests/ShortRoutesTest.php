<?php

/**
 * Every call goes to its per-call short path with `Authorization: Source <token>` (C-7.2b, plan.md
 * Decisions 6 Dec items 17-24, 30). Real loopback server; /v1/choose, /v1/feeds and /v1/consents are
 * not on the gateway yet, so the replies here are scripted from the contract, not from a live stack.
 *
 * Copyright 2026 Intempt Technologies
 * Licensed under the Apache License, Version 2.0.
 */

declare(strict_types=1);

namespace Intempt\Tests;

use Intempt\ChooseContext;
use Intempt\FlagContext;

final class ShortRoutesTest extends TestCase
{
    private const CHOOSE_REPLY = [
        'choices' => [[
            'name' => 'hero', 'selectorName' => 'hero', 'group' => 'banner',
            'experienceId' => 11, 'variantId' => 22, 'body' => '<b>hi</b>',
        ]],
        'flags' => [
            'dark-mode' => ['value' => true, 'valueType' => 'boolean', 'variationId' => 5, 'variant' => 'on'],
            'limit' => ['value' => 7, 'valueType' => 'number', 'variationId' => 6, 'variant' => 'seven'],
        ],
    ];

    /** @return list<array<string, mixed>> */
    private function requestsTo(string $path): array
    {
        return array_values(array_filter(
            self::server()->requests(),
            static fn (array $r): bool => $r['path'] === $path
        ));
    }

    /** @return list<string> */
    private function paths(): array
    {
        return array_map(static fn (array $r): string => $r['path'], self::server()->requests());
    }

    private function reply(array $body = self::CHOOSE_REPLY): void
    {
        self::server()->expect(200, json_encode($body, JSON_THROW_ON_ERROR));
    }

    // -- track -----------------------------------------------------------------

    public function testTrackPostsToV1TrackWithTheSourceHeader(): void
    {
        $client = $this->client();
        $client->track('Viewed', ['userId' => 'u-1']);

        $request = self::server()->requests()[0];
        self::assertSame('POST', $request['method']);
        self::assertSame('/v1/track', $request['path']);
        self::assertSame('Source ' . self::TOKEN, $request['headers']['authorization']);
        self::assertSame('Viewed', $request['body']['track'][0]['name']);
        self::assertSame(['track'], array_keys($request['body']));
    }

    public function testTrackNeverUsesAnOrgProjectOrSourceRoute(): void
    {
        $client = $this->client();
        $client->track('A', ['userId' => 'u-1']);
        $client->identify(['userId' => 'u-1', 'traits' => ['a' => 1]]);

        foreach ($this->paths() as $path) {
            self::assertSame('/v1/track', $path);
        }
    }

    public function testTrackedUnauthorizedIsADeliveryFailureNotAThrow(): void
    {
        $seen = [];
        self::server()->expect(401, '{"error":"invalid source token"}');
        $client = $this->client(['onDeliveryFailure' => static function ($failure) use (&$seen): void {
            $seen[] = $failure;
        }]);

        self::assertFalse($client->track('A', ['userId' => 'u-1']));
        self::assertCount(1, $seen);
    }

    // -- choose ----------------------------------------------------------------

    public function testChoosePostsToV1ChooseWithExposureFalseAndNoSourceId(): void
    {
        $this->reply();
        $this->client()->choose(
            new ChooseContext(userId: 'u-1', sessionId: 's-1'),
            names: ['hero'],
            groups: ['banner'],
        );

        $request = self::server()->requests()[0];
        self::assertSame('/v1/choose', $request['path']);
        self::assertSame('Source ' . self::TOKEN, $request['headers']['authorization']);
        self::assertSame([
            'identification' => ['userId' => 'u-1'],
            'names' => ['hero'],
            'groups' => ['banner'],
            'device' => 'all',
            'sessionId' => 's-1',
            'exposure' => false,
        ], $request['body']);
    }

    public function testChooseAsksForExposureFalseEvenWithoutDisableExposure(): void
    {
        $this->reply();
        $this->client()->choose(new ChooseContext(userId: 'u-1'), disableExposure: false);

        self::assertFalse(self::server()->requests()[0]['body']['exposure']);
    }

    public function testChooseAcceptsAProfileIdWithoutAnySourceId(): void
    {
        $this->reply();
        $this->client()->choose(new ChooseContext(profileId: 'p-1'));

        self::assertSame(['profileId' => 'p-1'], self::server()->requests()[0]['body']['identification']);
    }

    public function testChooseReadsSelectorNameIdsAndBody(): void
    {
        $this->reply();
        $choices = $this->client()->choose(new ChooseContext(userId: 'u-1'));

        self::assertSame('hero', $choices[0]->name);
        self::assertSame('banner', $choices[0]->group);
        self::assertSame(11, $choices[0]->experienceId);
        self::assertSame(22, $choices[0]->variantId);
        self::assertSame('<b>hi</b>', $choices[0]->body);
    }

    public function testAnEmptyBodyIsKeptAsEmpty(): void
    {
        $this->reply(['choices' => [['name' => 'hero', 'experienceId' => 1, 'variantId' => 2, 'body' => '']]]);
        $choices = $this->client()->choose(new ChooseContext(userId: 'u-1'));

        self::assertSame('', $choices[0]->body);
    }

    public function testReadingTheBodyQueuesOneBatchedExposure(): void
    {
        $this->reply();
        $client = $this->client();
        $choices = $client->choose(new ChooseContext(userId: 'u-1', sessionId: 's-1'));

        self::assertCount(1, self::server()->requests(), 'choose alone exposes nothing');
        $choices[0]->body;
        $choices[0]->body;
        $client->flush();

        $expose = $this->requestsTo('/v1/expose');
        self::assertCount(1, $expose);
        self::assertSame('Source ' . self::TOKEN, $expose[0]['headers']['authorization']);
        self::assertSame([
            'identification' => ['userId' => 'u-1'],
            'sessionId' => 's-1',
            'exposures' => [['experienceId' => 11, 'variantId' => 22]],
        ], $expose[0]['body']);
    }

    public function testReadingTheBodyForwardsTheVariantKey(): void
    {
        $this->reply(['choices' => [[
            'name' => 'hero', 'group' => 'banner', 'body' => '<b>hi</b>',
            'experienceId' => 11, 'variantId' => 22, 'variantKey' => 'hero-key-1',
        ]]]);
        $client = $this->client();
        $choices = $client->choose(new ChooseContext(userId: 'u-1', sessionId: 's-1'));

        self::assertSame('hero-key-1', $choices[0]->variantKey);
        $choices[0]->body;
        $client->flush();

        $expose = $this->requestsTo('/v1/expose');
        self::assertCount(1, $expose);
        self::assertSame([
            'identification' => ['userId' => 'u-1'],
            'sessionId' => 's-1',
            'exposures' => [[
                'experienceId' => 11,
                'variantId' => 22,
                'variantKey' => 'hero-key-1',
            ]],
        ], $expose[0]['body']);
    }

    public function testAChoiceWithoutAVariantKeyKeepsTheExposureShape(): void
    {
        $this->reply();
        $client = $this->client();
        $choices = $client->choose(new ChooseContext(userId: 'u-1', sessionId: 's-1'));
        $choices[0]->body;
        $client->flush();

        $expose = $this->requestsTo('/v1/expose');
        self::assertCount(1, $expose);
        self::assertSame(['experienceId' => 11, 'variantId' => 22], $expose[0]['body']['exposures'][0]);
    }

    public function testDisableExposureReadsRecordNothing(): void
    {
        $this->reply();
        $client = $this->client();
        $choices = $client->choose(new ChooseContext(userId: 'u-1'), disableExposure: true);
        $choices[0]->body;
        $client->flush();

        self::assertSame(['/v1/choose'], $this->paths());
    }

    public function testAChoiceWithoutIdsExposesNothing(): void
    {
        $this->reply(['choices' => [['name' => 'hero', 'body' => 'x']]]);
        $client = $this->client();
        $client->choose(new ChooseContext(userId: 'u-1'))[0]->body;
        $client->flush();

        self::assertSame(['/v1/choose'], $this->paths());
    }

    public function testChooseFailureStillReturnsNoChoices(): void
    {
        self::server()->expect(500, '{}');

        self::assertSame([], $this->client()->choose(new ChooseContext(userId: 'u-1')));
    }

    // -- flags -----------------------------------------------------------------

    public function testAFlagReadAsksV1ChooseWithExposureFalseAndReadsFlagsFromTheAnswer(): void
    {
        $this->reply();
        $client = $this->client();

        self::assertTrue($client->boolVariation('dark-mode', new FlagContext(userId: 'u-1', sessionId: 's-1'), false));

        $request = self::server()->requests()[0];
        self::assertSame('/v1/choose', $request['path']);
        self::assertFalse($request['body']['exposure']);
        self::assertSame(['userId' => 'u-1'], $request['body']['identification']);
        self::assertArrayNotHasKey('sourceId', $request['body']['identification']);
    }

    public function testAFlagReadSendsOneBatchedExposureWithTheVariationId(): void
    {
        $this->reply();
        $client = $this->client();
        $client->boolVariation('dark-mode', new FlagContext(userId: 'u-1', sessionId: 's-1'), false);
        $client->flush();

        $expose = $this->requestsTo('/v1/expose');
        self::assertCount(1, $expose);
        self::assertSame([
            'identification' => ['userId' => 'u-1'],
            'sessionId' => 's-1',
            'exposures' => [['key' => 'dark-mode', 'variationId' => 5]],
        ], $expose[0]['body']);
    }

    public function testDisableExposureOnAFlagRecordsNothing(): void
    {
        $this->reply();
        $client = $this->client();
        $client->boolVariation('dark-mode', new FlagContext(userId: 'u-1'), false, disableExposure: true);
        $client->flush();

        self::assertSame(['/v1/choose'], $this->paths());
    }

    public function testNoFlagRouteOrStreamIsEverCalled(): void
    {
        $this->reply();
        $this->reply();
        $client = $this->client(['scheme' => 'http']);
        $client->variation('limit', new FlagContext(userId: 'u-1'), 0);
        $client->allFlags(new FlagContext(userId: 'u-1'))['limit'];
        $client->flush();

        foreach ($this->paths() as $path) {
            self::assertStringNotContainsString('/flags/', $path);
        }
        self::assertSame([], self::server()->streamRequests());
    }

    public function testAllFlagsIsOneChooseAndExposesOnlyTheKeysRead(): void
    {
        $this->reply();
        $client = $this->client();
        $map = $client->allFlags(new FlagContext(userId: 'u-1'));
        self::assertCount(2, $map);
        $map['limit'];
        $client->flush();

        self::assertCount(1, $this->requestsTo('/v1/choose'));
        $expose = $this->requestsTo('/v1/expose');
        self::assertSame([['key' => 'limit', 'variationId' => 6]], $expose[0]['body']['exposures']);
    }

    public function testFlagReadsAcceptAProfileIdWithoutASourceId(): void
    {
        $this->reply();
        $value = $this->client()->boolVariation('dark-mode', new FlagContext(profileId: 'p-1'), false);

        self::assertTrue($value);
    }

    public function testAFlagMissingFromTheAnswerReturnsTheDefault(): void
    {
        $this->reply();
        $detail = $this->client()->variationDetail('nope', new FlagContext(userId: 'u-1'), 'fallback');

        self::assertSame('fallback', $detail->value);
        self::assertSame('FLAG_NOT_FOUND', $detail->errorCode);
    }

    public function testAnOutageReturnsTheLastKnownValue(): void
    {
        $this->reply();
        self::server()->expect(500, '{}');
        $client = $this->client();
        $context = new FlagContext(userId: 'u-1');
        $client->boolVariation('dark-mode', $context, false);

        self::assertTrue($client->boolVariation('dark-mode', $context, false));
    }

    // -- exposure batching -----------------------------------------------------

    public function testExposuresAreSentInBatchesOfAtMostOneHundred(): void
    {
        $flags = [];
        for ($i = 1; $i <= 150; $i++) {
            $flags['f' . $i] = ['value' => true, 'valueType' => 'boolean', 'variationId' => $i];
        }
        $this->reply(['choices' => [], 'flags' => $flags]);
        $client = $this->client();
        $map = $client->allFlags(new FlagContext(userId: 'u-1'));
        foreach (array_keys($flags) as $key) {
            $map[$key];
        }
        $client->flush();

        $sizes = array_map(
            static fn (array $r): int => count($r['body']['exposures']),
            $this->requestsTo('/v1/expose')
        );
        self::assertSame([100, 50], $sizes);
    }

    public function testExposureGroupsAreNeverMixedAcrossVisitors(): void
    {
        $this->reply();
        $this->reply();
        $client = $this->client();
        $client->boolVariation('dark-mode', new FlagContext(userId: 'u-1'), false);
        $client->boolVariation('dark-mode', new FlagContext(userId: 'u-2'), false);
        $client->flush();

        $users = array_map(
            static fn (array $r): string => $r['body']['identification']['userId'],
            $this->requestsTo('/v1/expose')
        );
        self::assertSame(['u-1', 'u-2'], $users);
    }

    // -- recommend and consent -------------------------------------------------

    public function testRecommendPostsToTheFeedPathWithoutASourceId(): void
    {
        self::server()->expect(200, '{"items":[]}');
        $this->client()->recommend(['feedId' => 'f 1', 'userId' => 'u-1', 'fields' => ['title'], 'limit' => 3]);

        $request = self::server()->requests()[0];
        self::assertSame('/v1/feeds/f%201/data', $request['path']);
        self::assertSame('Source ' . self::TOKEN, $request['headers']['authorization']);
        self::assertSame(
            ['id' => 'u-1', 'type' => 'user', 'fields' => ['title'], 'limit' => 3],
            $request['body']
        );
    }

    public function testConsentPostsToV1ConsentsDataWithoutASourceId(): void
    {
        $client = $this->client();
        self::assertTrue($client->consent->grant(['profileId' => 'p-1', 'category' => 'marketing']));

        $request = self::server()->requests()[0];
        self::assertSame('/v1/consents/data', $request['path']);
        self::assertSame('Source ' . self::TOKEN, $request['headers']['authorization']);
        self::assertSame('accept', $request['body']['action']);
        self::assertSame('p-1', $request['body']['profileId']);
        self::assertArrayNotHasKey('sourceId', $request['body']);
    }

    public function testEveryRequestCarriesTheLibHeader(): void
    {
        $this->reply();
        $this->client()->choose(new ChooseContext(userId: 'u-1'));

        self::assertStringStartsWith(
            'intempt-php/',
            self::server()->requests()[0]['headers']['x-intempt-lib']
        );
    }
}
