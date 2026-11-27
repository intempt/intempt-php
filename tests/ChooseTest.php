<?php

/**
 * choose(): experiments and personalizations over `POST /optimization/choose-api` (D13: one call,
 * no mode in the name; D18: no type filter; D19: bounded by flagTimeout).
 *
 * Every runtime failure returns [] after one log line; only a malformed call raises.
 *
 * Copyright 2026 Intempt Technologies
 * Licensed under the Apache License, Version 2.0.
 */

declare(strict_types=1);

namespace Intempt\Tests;

use Intempt\Choice;
use Intempt\ChooseContext;
use Intempt\IntemptConfigException;

final class ChooseTest extends TestCase
{
    /** @return array<string, mixed> */
    private function sentBody(int $index = 0): array
    {
        $body = self::server()->requests()[$index]['body'];
        self::assertIsArray($body);

        return $body;
    }

    // -- the request -----------------------------------------------------------

    public function testSendsNamesGroupsSessionIdDeviceAndSourceIdAndNoExposureFlag(): void
    {
        self::server()->expect(200, '{"choices":[]}');
        $this->client()->choose(
            new ChooseContext(userId: 'u-1', sessionId: 's-1'),
            names: ['hero'],
            groups: ['banner'],
        );

        $request = self::server()->requests()[0];
        self::assertSame(
            sprintf('/v1/%s/projects/%s/optimization/choose-api', self::ORG, self::PROJECT),
            $request['path']
        );
        self::assertSame([
            'identification' => ['userId' => 'u-1', 'sourceId' => self::SOURCE],
            'names' => ['hero'],
            'groups' => ['banner'],
            'device' => 'all',
            'sessionId' => 's-1',
        ], $this->sentBody());
    }

    public function testSendsBothIdsAndLetsTheServerDecide(): void
    {
        self::server()->expect(200, '{"choices":[]}');
        $this->client()->choose(new ChooseContext(userId: 'u-1', profileId: 'p-1'), names: ['hero']);

        self::assertSame(
            ['userId' => 'u-1', 'profileId' => 'p-1', 'sourceId' => self::SOURCE],
            $this->sentBody()['identification']
        );
    }

    public function testSendsOnlyUserIdWhenThatIsAllThereIs(): void
    {
        self::server()->expect(200, '{"choices":[]}');
        $this->client(['sourceId' => null])->choose(new ChooseContext(userId: 'u-1'), names: ['hero']);

        self::assertSame(['userId' => 'u-1'], $this->sentBody()['identification']);
    }

    public function testAcceptsAProfileIdAloneWhenASourceIdIsConfigured(): void
    {
        self::server()->expect(200, '{"choices":[]}');
        $this->client()->choose(new ChooseContext(profileId: 'p-1'), names: ['hero']);

        self::assertSame(['profileId' => 'p-1', 'sourceId' => self::SOURCE], $this->sentBody()['identification']);
    }

    public function testSendsExposureFalseOnlyForDisableExposure(): void
    {
        self::server()->expectMany(2, 200, '{"choices":[]}');
        $client = $this->client();
        $client->choose(new ChooseContext(userId: 'u-1'), names: ['hero'], disableExposure: true);
        $client->choose(new ChooseContext(userId: 'u-1'), names: ['hero'], disableExposure: false);

        self::assertFalse($this->sentBody(0)['exposure']);
        self::assertArrayNotHasKey('exposure', $this->sentBody(1));
    }

    public function testOmitsNamesGroupsAndSessionIdWhenNotGivenAndStillSends(): void
    {
        self::server()->expect(200, '{"choices":[]}');
        $this->client()->choose(new ChooseContext(userId: 'u-1'));

        self::assertSame([
            'identification' => ['userId' => 'u-1', 'sourceId' => self::SOURCE],
            'device' => 'all',
        ], $this->sentBody());
    }

    // -- the reply -------------------------------------------------------------

    public function testParsesTheProductionReplyOfNameGroupAndBody(): void
    {
        self::server()->expect(200, json_encode(['choices' => [
            ['name' => 'hero', 'group' => 'banner', 'body' => ['title' => 'Hi']],
            ['name' => 'cta', 'body' => 'Buy'],
        ]], JSON_THROW_ON_ERROR));
        $choices = $this->client()->choose(new ChooseContext(userId: 'u-1'), names: ['hero', 'cta']);

        self::assertEquals([
            new Choice('hero', 'banner', ['title' => 'Hi']),
            new Choice('cta', null, 'Buy'),
        ], $choices);
        self::assertNull($choices[0]->experienceId);
        self::assertNull($choices[0]->variantId);
        self::assertNull($choices[0]->reason);
    }

    public function testKeepsVariantIdExperienceIdAndReasonWhenTheServerSendsThem(): void
    {
        self::server()->expect(200, json_encode(['choices' => [[
            'name' => 'hero', 'group' => 'g', 'body' => 1,
            'experienceId' => 1003, 'variantId' => 1100, 'reason' => 'targeted',
        ], [
            'name' => 'typed-wrong', 'group' => 5, 'body' => 2,
            'experienceId' => '1003', 'variantId' => '1100', 'reason' => 9,
        ]]], JSON_THROW_ON_ERROR));
        $choices = $this->client()->choose(new ChooseContext(userId: 'u-1'), names: ['hero']);

        self::assertEquals(new Choice('hero', 'g', 1, 1003, 1100, 'targeted'), $choices[0]);
        self::assertEquals(new Choice('typed-wrong', null, 2), $choices[1]);
    }

    public function testIgnoresUnservedAndSkipsAChoiceWithoutAStringName(): void
    {
        self::server()->expect(200, json_encode([
            'choices' => [['name' => 'a', 'body' => 1], ['body' => 2], ['name' => 7, 'body' => 3], 'x'],
            'unserved' => [['name' => 'flag-row', 'reason' => 'off']],
        ], JSON_THROW_ON_ERROR));
        $choices = $this->client()->choose(new ChooseContext(userId: 'u-1'));

        self::assertCount(1, $choices);
        self::assertSame('a', $choices[0]->name);
    }

    // -- failure returns [] -------------------------------------------------------

    /** @return array<string, array{0: int, 1: string}> */
    public static function failures(): array
    {
        return [
            '500 warns' => [500, 'warning'],
            '400 warns' => [400, 'warning'],
            '401 is an error' => [401, 'error'],
            '403 is an error' => [403, 'error'],
        ];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('failures')]
    public function testAFailedRequestReturnsNoChoicesAndLogsTheCause(int $status, string $level): void
    {
        self::server()->expect($status, '{}');

        self::assertSame([], $this->client()->choose(new ChooseContext(userId: 'u-1'), names: ['hero']));
        $lines = $this->logger->matching($level, 'choose: request failed');
        self::assertCount(1, $lines);
        self::assertStringContainsString((string) $status, $lines[0]);
    }

    public function testANetworkErrorReturnsNoChoices(): void
    {
        self::assertSame([], $this->client(['host' => '127.0.0.1:1'])->choose(new ChooseContext(userId: 'u-1')));
        self::assertTrue($this->logger->has('warning', 'choose: request failed'));
    }

    /** @return array<string, array{0: string}> */
    public static function repliesWithoutChoices(): array
    {
        return [
            'not JSON' => ['<html>gateway</html>'],
            'no choices' => ['{}'],
            'choices not a list' => ['{"choices":{"a":1}}'],
        ];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('repliesWithoutChoices')]
    public function testAReplyWithoutAChoicesListReturnsNoChoicesAndWarns(string $body): void
    {
        self::server()->expect(200, $body);

        self::assertSame([], $this->client()->choose(new ChooseContext(userId: 'u-1')));
        self::assertTrue($this->logger->has('warning', 'choose: reply has no choices array'));
    }

    public function testATimeoutIsBoundedByFlagTimeoutNotTimeout(): void
    {
        self::server()->expect(200, '{"choices":[]}', delayMs: 1_500);
        $client = $this->client(['timeout' => 10, 'flagTimeout' => 0.2]);

        $started = microtime(true);
        self::assertSame([], $client->choose(new ChooseContext(userId: 'u-1')));
        self::assertLessThan(1.2, microtime(true) - $started);
        self::assertTrue($this->logger->has('warning', 'timed out'));
    }

    public function testIsNotCutShortByAShorterTrackingTimeout(): void
    {
        self::server()->expect(200, '{"choices":[{"name":"a","body":1}]}', delayMs: 300);
        $client = $this->client(['timeout' => 0.1, 'flagTimeout' => 2]);

        self::assertCount(1, $client->choose(new ChooseContext(userId: 'u-1')));
    }

    // -- validation raises ---------------------------------------------------------

    /** @return array<string, array{0: ChooseContext, 1: array<string, mixed>}> */
    public static function unanswerable(): array
    {
        return [
            'empty' => [new ChooseContext(), []],
            'a blank userId' => [new ChooseContext(userId: ' '), []],
            'only a sessionId' => [new ChooseContext(sessionId: 's'), []],
            'a profileId without a configured sourceId' => [new ChooseContext(profileId: 'p-1'), ['sourceId' => null]],
        ];
    }

    /** @param array<string, mixed> $overrides */
    #[\PHPUnit\Framework\Attributes\DataProvider('unanswerable')]
    public function testAnUnanswerableContextRaisesAndSendsNothing(ChooseContext $context, array $overrides): void
    {
        try {
            $this->client($overrides)->choose($context);
            self::fail('an unanswerable context must raise');
        } catch (IntemptConfigException $e) {
            self::assertStringContainsString(
                'choose: context needs either userId, or profileId together with a sourceId',
                $e->getMessage()
            );
        }
        self::assertCount(0, self::server()->requests());
    }

    /** @return array<string, array{0: string, 1: list<mixed>, 2: string}> */
    public static function badEntries(): array
    {
        return [
            'a dot in a name' => ['names', ['hero.v2'], '"hero.v2"'],
            'an empty name' => ['names', [''], '""'],
            'a space in a group' => ['groups', ['a b'], '"a b"'],
            'a non-string name' => ['names', [7], '7'],
        ];
    }

    /** @param list<mixed> $values */
    #[\PHPUnit\Framework\Attributes\DataProvider('badEntries')]
    public function testABadEntryRaisesNamingTheFieldAndTheValue(string $field, array $values, string $shown): void
    {
        try {
            $this->client()->choose(new ChooseContext(userId: 'u-1'), ...[$field => $values]);
            self::fail('a bad entry must raise');
        } catch (IntemptConfigException $e) {
            self::assertStringContainsString('choose: ' . $field . ' entries must match ^[a-zA-Z0-9_-]+$', $e->getMessage());
            self::assertStringContainsString($shown, $e->getMessage());
        }
        self::assertCount(0, self::server()->requests());
    }

    public function testAcceptsLettersDigitsUnderscoreAndHyphenInNamesAndGroupsTogether(): void
    {
        self::server()->expect(200, '{"choices":[]}');
        $this->client()->choose(new ChooseContext(userId: 'u-1'), names: ['Hero_v2-B9'], groups: ['g-1']);

        self::assertSame(['Hero_v2-B9'], $this->sentBody()['names']);
    }

    public function testListsAreSentAsJsonArraysEvenWhenKeyed(): void
    {
        self::server()->expect(200, '{"choices":[]}');
        $this->client()->choose(new ChooseContext(userId: 'u-1'), names: [3 => 'a', 7 => 'b']);

        self::assertSame(['a', 'b'], $this->sentBody()['names']);
    }

    public function testRaisesOnAClosedClient(): void
    {
        $client = $this->client();
        $client->close();

        $this->expectException(IntemptConfigException::class);
        $client->choose(new ChooseContext(userId: 'u-1'));
    }

    // -- one client, two routes ------------------------------------------------------

    public function testVariationHitsOnlyFlagsEvaluateAndChooseOnlyChooseApi(): void
    {
        self::server()->expect(200, '{"key":"k","value":true}');
        self::server()->expect(200, '{"choices":[]}');
        $client = $this->client();
        $client->variation('k', new \Intempt\FlagContext(userId: 'u-1'), false);
        $client->choose(new ChooseContext(userId: 'u-1'), names: ['hero']);

        $paths = array_column(self::server()->requests(), 'path');
        self::assertStringEndsWith('/flags/evaluate', $paths[0]);
        self::assertStringEndsWith('/optimization/choose-api', $paths[1]);
    }
}
