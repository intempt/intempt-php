<?php

/**
 * C-SDK-VISITOR-KEY: calls made for a visitor carry `X-Intempt-Session`, the sha256 hex of the
 * userId (else the profileId), never the raw id, so the gateway limiter keys per end user.
 *
 * Copyright 2026 Intempt Technologies
 * Licensed under the Apache License, Version 2.0.
 */

declare(strict_types=1);

namespace Intempt\Tests;

use Intempt\ChooseContext;
use Intempt\FlagContext;

final class VisitorKeyTest extends TestCase
{
    /** @return list<string|null> one entry per request to $path */
    private function headersFor(string $path): array
    {
        $out = [];
        foreach (self::server()->requests() as $request) {
            if ($request['path'] === $path) {
                $out[] = $request['headers']['x-intempt-session'] ?? null;
            }
        }

        return $out;
    }

    public function testExposeSendsTheHashOfTheUserIdNeverTheRawId(): void
    {
        self::server()->expect(200, '{"choices":[],"flags":{"f":{"value":true,"valueType":"boolean","variationId":101,"variant":"on"}}}');
        $client = $this->client();
        $map = $client->allFlags(new FlagContext(userId: 'u-1', profileId: 'p-1'));
        $map['f'];
        $client->flush();

        self::assertSame([hash('sha256', 'u-1')], $this->headersFor('/v1/expose'));
        self::assertStringNotContainsString('u-1', json_encode(self::server()->requests()[1]['headers'], JSON_THROW_ON_ERROR));
    }

    public function testExposeFallsBackToTheProfileId(): void
    {
        self::server()->expect(200, '{"choices":[],"flags":{"f":{"value":true,"valueType":"boolean","variationId":101,"variant":"on"}}}');
        $client = $this->client();
        $client->allFlags(new FlagContext(profileId: 'p-1'))['f'];
        $client->flush();

        self::assertSame([hash('sha256', 'p-1')], $this->headersFor('/v1/expose'));
    }

    public function testTwoVisitorsBecomeTwoExposeRequestsWithOneHeaderEach(): void
    {
        self::server()->expect(200, '{"choices":[],"flags":{"f":{"value":true,"valueType":"boolean","variationId":101,"variant":"on"}}}');
        self::server()->expect(200, '{}');
        self::server()->expect(200, '{"choices":[],"flags":{"f":{"value":true,"valueType":"boolean","variationId":101,"variant":"on"}}}');
        self::server()->expect(200, '{}');
        $client = $this->client();
        $client->allFlags(new FlagContext(userId: 'a'))['f'];
        $client->allFlags(new FlagContext(userId: 'b'))['f'];
        $client->flush();

        $headers = $this->headersFor('/v1/expose');
        sort($headers);
        $expected = [hash('sha256', 'a'), hash('sha256', 'b')];
        sort($expected);
        self::assertSame($expected, $headers);
    }

    public function testChooseSendsTheVisitorKey(): void
    {
        self::server()->expect(200, '{"choices":[]}');
        $this->client()->choose(new ChooseContext(userId: 'u-1'), names: ['hero']);

        self::assertSame([hash('sha256', 'u-1')], $this->headersFor('/v1/choose'));
    }

    public function testFlagReadsSendTheVisitorKey(): void
    {
        self::server()->expect(200, '{"choices":[],"flags":{}}');
        $this->client()->allFlags(new FlagContext(profileId: 'p-1'));

        self::assertSame([hash('sha256', 'p-1')], $this->headersFor('/v1/choose'));
    }

    public function testRecommendSendsTheUserKeyAndAnAccountSendsNone(): void
    {
        self::server()->expect(200, '{}');
        self::server()->expect(200, '{}');
        $client = $this->client();
        $client->recommend(['userId' => 'u-1', 'feedId' => '4', 'fields' => ['id']]);
        $client->recommend(['accountId' => 'acc', 'feedId' => '4', 'fields' => ['id']]);

        self::assertSame([hash('sha256', 'u-1'), null], $this->headersFor('/v1/feeds/4/data'));
    }
}
