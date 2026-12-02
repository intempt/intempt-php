<?php

/**
 * The `/flags/stream` reader over a real socket. The server end lives in this process: the reader
 * never blocks, so the test can play the server between pumps and decide byte by byte what the
 * reader sees (a heartbeat, a split frame, silence, a refusal, a hang-up).
 *
 * Copyright 2026 Intempt Technologies
 * Licensed under the Apache License, Version 2.0.
 */

declare(strict_types=1);

namespace Intempt\Tests;

use Intempt\Config;
use Intempt\StreamHandle;
use Intempt\Transport;
use PHPUnit\Framework\TestCase as BaseTestCase;

final class SseStreamTest extends BaseTestCase
{
    /** @var resource */
    private $server;
    /** @var resource|null */
    private $conn = null;
    private string $request = '';
    private float $now = 1_000.0;
    private RecordingLogger $logger;
    private int $opens = 0;
    private int $closes = 0;
    /** @var list<array{string, string}> */
    private array $messages = [];

    protected function setUp(): void
    {
        $server = stream_socket_server('tcp://127.0.0.1:0');
        self::assertNotFalse($server);
        $this->server = $server;
        $this->logger = new RecordingLogger();
    }

    protected function tearDown(): void
    {
        if (is_resource($this->conn)) {
            fclose($this->conn);
        }
        fclose($this->server);
    }

    private function open(string $path = '/v1/acme/projects/web/flags/stream'): StreamHandle
    {
        $name = (string) stream_socket_get_name($this->server, false);
        $config = Config::resolve([
            'org' => 'acme',
            'project' => 'web',
            'apiKey' => TestCase::API_KEY,
            'host' => $name,
            'scheme' => 'http',
            'logger' => $this->logger,
        ]);
        $transport = new Transport($config, $config->credentials);

        return $transport->openStream(
            $path,
            function (): void {
                ++$this->opens;
            },
            function (string $event, string $data): void {
                $this->messages[] = [$event, $data];
            },
            function (): void {
                ++$this->closes;
            },
            fn (): float => $this->now,
        );
    }

    private function until(StreamHandle $handle, callable $done, string $what): void
    {
        $deadline = microtime(true) + 5;
        while (!$done()) {
            self::assertLessThan($deadline, microtime(true), 'timed out waiting for ' . $what);
            $handle->pump();
            if ($this->conn === null) {
                $conn = @stream_socket_accept($this->server, 0);
                if ($conn !== false) {
                    stream_set_blocking($conn, false);
                    $this->conn = $conn;
                }
            } else {
                $this->request .= (string) fread($this->conn, 8192);
            }
            usleep(1_000);
        }
    }

    private function accept(StreamHandle $handle): void
    {
        $this->until($handle, fn (): bool => str_contains($this->request, "\r\n\r\n"), 'the request');
    }

    private function send(string $bytes): void
    {
        self::assertIsResource($this->conn);
        fwrite($this->conn, $bytes);
    }

    private function serve(StreamHandle $handle, int $status = 200): void
    {
        $this->accept($handle);
        $this->send(sprintf("HTTP/1.1 %d X\r\nContent-Type: text/event-stream\r\n\r\n", $status));
    }

    /** Pumps until the reader has taken everything the server sent. */
    private function drain(StreamHandle $handle): void
    {
        for ($i = 0; $i < 20; ++$i) {
            $handle->pump();
            usleep(1_000);
        }
    }

    public function testSendsAGetWithTheEventStreamAcceptAndTheCredentials(): void
    {
        $handle = $this->open();
        $this->accept($handle);

        $lines = explode("\r\n", $this->request);
        self::assertSame('GET /v1/acme/projects/web/flags/stream HTTP/1.1', $lines[0]);
        self::assertContains('Accept: text/event-stream', $lines);
        self::assertContains('Cache-Control: no-cache', $lines);
        self::assertContains('Authorization: Basic ' . base64_encode(str_replace('.', ':', TestCase::API_KEY)), $lines);
        self::assertContains('X-Intempt-Lib: intempt-php/' . \Intempt\Version::SDK, $lines);
        $handle->close();
    }

    public function testOpensOnA200AndDeliversEachEventWithItsName(): void
    {
        $handle = $this->open();
        $this->serve($handle);
        $this->until($handle, fn (): bool => $this->opens === 1, 'open');

        $this->send(": heartbeat\n\nevent: flags_changed\ndata: {\"keys\":[\"a\"]}\n\n");
        $this->until($handle, fn (): bool => count($this->messages) === 1, 'the event');

        self::assertSame([['flags_changed', '{"keys":["a"]}']], $this->messages);
        self::assertSame(0, $this->closes);
        $handle->close();
    }

    public function testParsesFramesSplitAcrossReadsCrlfLinesAndMultiLineData(): void
    {
        $handle = $this->open();
        $this->serve($handle);
        $this->until($handle, fn (): bool => $this->opens === 1, 'open');

        $this->send("event: flags_chan");
        $this->drain($handle);
        self::assertSame([], $this->messages);
        $this->send("ged\r\ndata:{\"keys\":\r\ndata:  [\"a\"]}\r\nid: 7\r\nretry: 5\r\n\r\n");
        $this->send("data: plain\n\n");
        $this->send("event: only-a-name\n\n");
        $this->until($handle, fn (): bool => count($this->messages) === 2, 'both events');

        self::assertSame([
            ['flags_changed', "{\"keys\":\n [\"a\"]}"],
            ['message', 'plain'],
        ], $this->messages);
        $handle->close();
    }

    public function testTheEventNameDoesNotCarryOverToTheNextFrame(): void
    {
        $handle = $this->open();
        $this->serve($handle);
        $this->send("event: flags_changed\ndata: 1\n\ndata: 2\n\n");
        $this->until($handle, fn (): bool => count($this->messages) === 2, 'both events');

        self::assertSame([['flags_changed', '1'], ['message', '2']], $this->messages);
        $handle->close();
    }

    public function testARefusedStatusClosesWithoutOpeningAndSaysWhyAtDebug(): void
    {
        $handle = $this->open();
        $this->serve($handle, 503);
        $this->send("event: flags_changed\ndata: {\"keys\":[\"a\"]}\n\n");
        $this->until($handle, fn (): bool => $this->closes === 1, 'close');
        $this->drain($handle);

        self::assertSame(0, $this->opens);
        self::assertSame([], $this->messages);
        self::assertSame(1, $this->closes);
        self::assertSame(['[intempt] flag stream refused with 503'], $this->logger->calls['debug']);
        self::assertSame([], $this->logger->calls['warning']);
    }

    public function testTheServerEndingTheStreamClosesItOnce(): void
    {
        $handle = $this->open();
        $this->serve($handle);
        $this->until($handle, fn (): bool => $this->opens === 1, 'open');

        self::assertIsResource($this->conn);
        fclose($this->conn);
        $this->conn = null;
        $this->until($handle, fn (): bool => $this->closes === 1, 'close');
        $this->drain($handle);
        $handle->close();

        self::assertSame(1, $this->closes);
    }

    public function testAnUnreachableServerCloses(): void
    {
        $name = (string) stream_socket_get_name($this->server, false);
        fclose($this->server);
        $server = stream_socket_server('tcp://127.0.0.1:0');
        self::assertNotFalse($server);
        $this->server = $server;
        $config = Config::resolve([
            'org' => 'acme', 'project' => 'web', 'apiKey' => TestCase::API_KEY,
            'host' => $name, 'scheme' => 'http',
        ]);
        $handle = (new Transport($config, $config->credentials))->openStream(
            '/s',
            function (): void {
                ++$this->opens;
            },
            static function (): void {
            },
            function (): void {
                ++$this->closes;
            },
        );

        $deadline = microtime(true) + 5;
        while ($this->closes === 0 && microtime(true) < $deadline) {
            $handle->pump();
            usleep(1_000);
        }

        self::assertSame(1, $this->closes);
        self::assertSame(0, $this->opens);
    }

    public function testFortyFiveSilentSecondsCloseTheStream(): void
    {
        $handle = $this->open();
        $this->serve($handle);
        $this->until($handle, fn (): bool => $this->opens === 1, 'open');

        $this->now += 45;
        $handle->pump();
        self::assertSame(0, $this->closes, '45 s is still inside the window');

        $this->now += 0.001;
        $handle->pump();
        self::assertSame(1, $this->closes);
        $handle->pump();
        self::assertSame(1, $this->closes);
    }

    public function testAHeartbeatCommentKeepsTheStreamAlive(): void
    {
        $handle = $this->open();
        $this->serve($handle);
        $this->until($handle, fn (): bool => $this->opens === 1, 'open');

        $this->now += 40;
        $this->send(": hb\n\n");
        $this->drain($handle);
        $this->now += 40;
        $handle->pump();

        self::assertSame(0, $this->closes);
        $handle->close();
    }

    /**
     * Bytes that sat in the socket while the worker was busy elsewhere are read before the
     * watchdog looks: they prove the server was alive, so they must not count as silence.
     */
    public function testBufferedBytesAreReadBeforeTheWatchdogJudges(): void
    {
        $handle = $this->open();
        $this->serve($handle);
        $this->until($handle, fn (): bool => $this->opens === 1, 'open');

        $this->send("event: flags_changed\ndata: {\"keys\":[\"a\"]}\n\n");
        usleep(50_000);
        $this->now += 3_600;
        $handle->pump();

        self::assertCount(1, $this->messages);
        self::assertSame(0, $this->closes);
        $handle->close();
    }

    public function testAServerThatNeverAnswersIsGivenUpAfterFortyFiveSeconds(): void
    {
        $handle = $this->open();
        $this->accept($handle);

        $this->now += 45.001;
        $handle->pump();

        self::assertSame(1, $this->closes);
        self::assertSame(0, $this->opens);
    }

    public function testAwaitOpenBlocksUntilTheServerAnswers(): void
    {
        $handle = $this->open();
        $this->accept($handle);
        $this->send("HTTP/1.1 200 OK\r\nContent-Type: text/event-stream\r\n\r\n");

        $handle->awaitOpen(5.0);

        self::assertSame(1, $this->opens);
        $handle->close();
    }

    public function testAwaitOpenGivesUpAfterTheBoundWhenTheServerIsSilent(): void
    {
        $handle = $this->open();
        $this->accept($handle);

        $start = microtime(true);
        $handle->awaitOpen(0.2);
        $took = microtime(true) - $start;

        self::assertGreaterThanOrEqual(0.19, $took);
        self::assertLessThan(1.0, $took);
        self::assertSame(0, $this->opens);
        self::assertSame(0, $this->closes);
        $handle->close();
    }

    public function testAwaitOpenReturnsAtOnceWhenTheServerRefuses(): void
    {
        $handle = $this->open();
        $this->serve($handle, 503);

        $start = microtime(true);
        $handle->awaitOpen(5.0);

        self::assertLessThan(1.0, microtime(true) - $start);
        self::assertSame(0, $this->opens);
        self::assertSame(1, $this->closes);
    }

    public function testCloseEndsTheConnectionWithoutReportingIt(): void
    {
        $handle = $this->open();
        $this->serve($handle);
        $this->until($handle, fn (): bool => $this->opens === 1, 'open');

        $handle->close();
        $this->send("event: flags_changed\ndata: {\"keys\":[\"a\"]}\n\n");
        $handle->pump();
        $this->now += 3_600;
        $handle->pump();
        $handle->close();

        self::assertSame(0, $this->closes);
        self::assertSame([], $this->messages);
        self::assertIsResource($this->conn);
        $deadline = microtime(true) + 2;
        stream_set_blocking($this->conn, true);
        stream_set_timeout($this->conn, 2);
        while (!feof($this->conn) && microtime(true) < $deadline) {
            fread($this->conn, 8192);
        }
        self::assertTrue(feof($this->conn), 'the socket stays open after close()');
    }
}
