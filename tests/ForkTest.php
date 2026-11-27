<?php

/**
 * A process forked with pcntl_fork inherits the client: its buffered events and its keep-alive
 * connection. Each buffered event must reach the server once, so the child drops what it
 * inherited (the parent still sends it) and sends only what it queues itself.
 *
 * Run in a subprocess, never by forking PHPUnit: the forked child would run the suite's own
 * shutdown functions on exit, one of which stops the fake server.
 *
 * Copyright 2026 Intempt Technologies
 * Licensed under the Apache License, Version 2.0.
 */

declare(strict_types=1);

namespace Intempt\Tests;

final class ForkTest extends TestCase
{
    /** The script's exit code when pcntl is missing, so the test is skipped rather than passed. */
    private const NO_PCNTL = 3;

    private function runForked(string $options, string $body): void
    {
        $script = (string) tempnam(sys_get_temp_dir(), 'intempt-fork');
        file_put_contents($script, sprintf(
            <<<'PHP'
                <?php
                require %s;
                if (!function_exists('pcntl_fork')) {
                    exit(%d);
                }
                $client = new Intempt\Intempt([
                    'org' => %s, 'project' => %s, 'apiKey' => %s, 'sourceId' => %s,
                    'host' => %s, 'scheme' => 'http',
                ] + %s);
                $context = new Intempt\FlagContext(userId: 'u-1', sessionId: 'fork-1');
                %s
                PHP,
            var_export(dirname(__DIR__) . '/vendor/autoload.php', true),
            self::NO_PCNTL,
            var_export(self::ORG, true),
            var_export(self::PROJECT, true),
            var_export(self::API_KEY, true),
            var_export(self::SOURCE, true),
            var_export(self::server()->host(), true),
            $options,
            $body,
        ));

        exec(sprintf('%s %s 2>&1', escapeshellarg(PHP_BINARY), escapeshellarg($script)), $output, $status);
        @unlink($script);

        if ($status === self::NO_PCNTL) {
            self::markTestSkipped('the pcntl extension is not loaded');
        }
        self::assertSame(0, $status, implode("\n", $output));
    }

    /** @return list<string> */
    private function sent(string $route, \Closure $names): array
    {
        $path = sprintf('/v1/%s/projects/%s%s', self::ORG, self::PROJECT, $route);
        $out = [];
        foreach (self::server()->requests() as $request) {
            if ($request['path'] === $path) {
                array_push($out, ...$names($request['body']));
            }
        }
        sort($out);

        return $out;
    }

    public function testAnEventBufferedBeforeAForkIsSentOnceAndTheChildSendsItsOwn(): void
    {
        self::server()->expectMany(2, 200);

        $this->runForked(
            "['batch' => new Intempt\\BatchOptions(size: 10, flushMs: 60_000, maxQueue: 100, flushOnExit: true)]",
            <<<'PHP'
                $client->track('before', ['userId' => 'u-1']);
                $pid = pcntl_fork();
                if ($pid === 0) {
                    $client->track('child', ['userId' => 'u-1']);
                    exit(0);
                }
                pcntl_waitpid($pid, $status);
                exit(pcntl_wexitstatus($status));
                PHP
        );

        self::assertSame(
            ['before', 'child'],
            $this->sent(
                sprintf('/sources/%s/track', self::SOURCE),
                static fn (array $body): array => array_column($body['track'], 'name')
            )
        );
    }
}
