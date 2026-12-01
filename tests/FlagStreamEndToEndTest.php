<?php

/**
 * F15 end to end over real sockets: a client caches while its `/flags/stream` is connected, and a
 * `flags_changed` event for a killed flag reaches the next read at once.
 *
 * Copyright 2026 Intempt Technologies
 * Licensed under the Apache License, Version 2.0.
 */

declare(strict_types=1);

namespace Intempt\Tests;

use Intempt\FlagContext;
use Intempt\FlagsClient;

final class FlagStreamEndToEndTest extends TestCase
{
    private static ?FakeServer $streaming = null;

    public static function setUpBeforeClass(): void
    {
        parent::setUpBeforeClass();
        if (self::$streaming === null) {
            self::$streaming = FakeServer::start(3);
            register_shutdown_function(static function (): void {
                self::$streaming?->stop();
                self::$streaming = null;
            });
        }
    }

    protected function setUp(): void
    {
        parent::setUp();
        self::streaming()->reset();
    }

    private static function streaming(): FakeServer
    {
        return self::$streaming ?? throw new \RuntimeException('server not started');
    }

    /** @param array<string, mixed> $options */
    private function flags(array $options = []): FlagsClient
    {
        return new FlagsClient($options + [
            'org' => self::ORG,
            'project' => self::PROJECT,
            'apiKey' => self::API_KEY,
            'sourceId' => self::SOURCE,
            'host' => self::streaming()->host(),
            'scheme' => 'http',
            'logger' => $this->logger,
        ]);
    }

    /** Reads until one is answered from the cache, which only a connected stream allows. */
    private static function readUntilCached(FlagsClient $flags, FlagContext $ctx): int
    {
        for ($i = 0; $i < 100; ++$i) {
            $before = count(self::streaming()->requests());
            self::assertSame('blue', $flags->stringVariation('k', $ctx, 'grey'));
            if (count(self::streaming()->requests()) === $before) {
                return $before;
            }
            usleep(20_000);
        }
        self::fail('no read was ever answered from the cache');
    }

    public function testAKillReachesTheNextReadThroughTheStream(): void
    {
        self::streaming()->expectStream();
        self::streaming()->expectMany(100, 200, '{"key":"k","value":"blue","valueType":"string","variationId":1}');
        $flags = $this->flags();
        $ctx = new FlagContext(userId: 'u-1');

        $asked = self::readUntilCached($flags, $ctx);

        self::streaming()->reset();
        self::streaming()->expect(200, '{"key":"k","value":null,"reason":"killed"}');
        self::streaming()->push("event: flags_changed\ndata: {\"reason\":\"kill\",\"keys\":[\"k\"]}\n\n");
        usleep(100_000);
        $detail = $flags->variationDetail('k', $ctx, 'grey');
        $flags->close();

        self::assertSame(1, $asked);
        self::assertSame('grey', $detail->value);
        self::assertSame('killed', $detail->reason);
        self::assertCount(1, self::streaming()->requests());
    }

    /** Ro-bot flag-stream-cache-F11: the first answer used to be fetched before the stream opened. */
    public function testTheFirstReadWaitsForTheStreamSoTheSecondIsAnsweredFromTheCache(): void
    {
        // Held briefly: the server has three workers and a held stream keeps one busy after close().
        self::streaming()->expectStream(holdMs: 500);
        self::streaming()->expectMany(3, 200, '{"key":"k","value":"blue","valueType":"string","variationId":1}');
        $flags = $this->flags();
        $ctx = new FlagContext(userId: 'u-1', sessionId: 'sess-A');

        self::assertSame('blue', $flags->stringVariation('k', $ctx, 'grey'));
        self::assertSame('blue', $flags->stringVariation('k', $ctx, 'grey'));
        $flags->close();

        self::assertCount(1, self::streaming()->requests());
        self::assertCount(1, self::streaming()->streamRequests());
    }

    public function testARefusedFirstConnectIsRetriedAtOnceAndTheFirstAnswerIsStillCached(): void
    {
        self::streaming()->expectStream(503);
        // Held briefly: the server has three workers and a held stream keeps one busy after close().
        self::streaming()->expectStream(holdMs: 500);
        self::streaming()->expectMany(3, 200, '{"key":"k","value":"blue","valueType":"string","variationId":1}');
        $flags = $this->flags();
        $ctx = new FlagContext(userId: 'u-1', sessionId: 'sess-A');

        $flags->stringVariation('k', $ctx, 'grey');
        $flags->stringVariation('k', $ctx, 'grey');
        $flags->close();

        self::assertCount(1, self::streaming()->requests());
        self::assertCount(2, self::streaming()->streamRequests());
    }

    public function testOneStreamPerClientWithTheClientsCredentials(): void
    {
        self::streaming()->expectStream();
        self::streaming()->expectMany(100, 200, '{"key":"k","value":"blue","valueType":"string","variationId":1}');
        $flags = $this->flags();

        self::readUntilCached($flags, new FlagContext(userId: 'u-1'));
        $flags->close();

        $streams = self::streaming()->streamRequests();
        self::assertCount(1, $streams);
        self::assertSame('GET', $streams[0]['method']);
        self::assertSame('/v1/acme/projects/web/flags/stream', $streams[0]['path']);
        self::assertSame('text/event-stream', $streams[0]['headers']['accept']);
        self::assertStringStartsWith('Basic ', $streams[0]['headers']['authorization']);
    }

    public function testWithTheStreamOffEveryReadAsks(): void
    {
        self::streaming()->expectStream();
        self::streaming()->expectMany(5, 200, '{"key":"k","value":"blue","valueType":"string","variationId":1}');
        $flags = $this->flags(['flagStream' => false]);

        for ($i = 0; $i < 5; ++$i) {
            $flags->stringVariation('k', new FlagContext(userId: 'u-1'), 'grey');
            usleep(20_000);
        }
        $flags->close();

        self::assertCount(5, self::streaming()->requests());
        self::assertSame([], self::streaming()->streamRequests());
    }
}
