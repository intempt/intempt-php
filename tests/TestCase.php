<?php

/**
 * Test harness: a real HTTP server on loopback.
 *
 * Deliberately not a mocking library. Mocking curl would prove what the SDK
 * *intends* to send; a real socket proves what actually goes over the wire —
 * header framing, connection reuse, timeouts and JSON round-tripping.
 *
 * Copyright 2026 Intempt Technologies
 * Licensed under the Apache License, Version 2.0.
 */

declare(strict_types=1);

namespace Intempt\Tests;

use Intempt\BatchOptions;
use Intempt\Intempt;
use PHPUnit\Framework\TestCase as BaseTestCase;

abstract class TestCase extends BaseTestCase
{
    /** 24 chars of lowercase Crockford base32: the only credential the SDK accepts. */
    public const TOKEN = 'abcdefghjkmnpqrstvwxyz01';

    protected static ?FakeServer $server = null;
    protected RecordingLogger $logger;
    /** @var list<Intempt> */
    private array $clients = [];

    public static function setUpBeforeClass(): void
    {
        if (self::$server === null) {
            self::$server = FakeServer::start();
            // One server for the whole run, torn down at exit. Without this the
            // php -S process outlives the suite and holds its port.
            register_shutdown_function(static function (): void {
                self::$server?->stop();
                self::$server = null;
            });
        }
    }

    protected function setUp(): void
    {
        $this->logger = new RecordingLogger();
        self::server()->reset();
    }

    protected function tearDown(): void
    {
        foreach ($this->clients as $client) {
            // Best effort: a test that already closed the client must not fail
            // here instead of where it actually asserted.
            try {
                $client->close();
            } catch (\Throwable) {
            }
        }
        $this->clients = [];
    }

    protected static function server(): FakeServer
    {
        return self::$server ?? throw new \RuntimeException('server not started');
    }

    /** @param array<string, mixed> $overrides */
    protected function client(array $overrides = []): Intempt
    {
        $client = new Intempt(array_merge([
            'token' => self::TOKEN,
            'host' => self::server()->host(),
            'scheme' => 'http',
            'logger' => $this->logger,
        ], $overrides));
        $this->clients[] = $client;

        return $client;
    }

    /** @param array<string, mixed> $overrides */
    protected function batchedClient(array $overrides = []): Intempt
    {
        return $this->client(array_merge([
            'batch' => new BatchOptions(
                size: 10,
                flushMs: 60_000,
                maxQueue: 1_000,
                flushOnExit: false
            ),
        ], $overrides));
    }

    protected function trackPath(): string
    {
        return '/v1/track';
    }
}
