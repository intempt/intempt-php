<?php

/**
 * Copyright 2026 Intempt Technologies
 * Licensed under the Apache License, Version 2.0.
 */

declare(strict_types=1);

namespace Intempt;

/**
 * The one `/flags/stream` connection per client (F15, contract C2): reconnects with a backoff of
 * 1 s doubling to 60 s, reset by a successful open. Node and Python run this on a timer; PHP has
 * none, so the backoff is a deadline that the next pump() checks, and the flag reads pump. A
 * worker that reads no flag does no stream work. A read waits on the stream only through
 * awaitOpen(): bounded, and once per connection.
 *
 * @internal
 */
final class FlagStream
{
    public const BACKOFF_START = 1.0;
    public const BACKOFF_MAX = 60.0;
    public const EVENT = 'flags_changed';

    private ?StreamHandle $handle = null;
    /** Bumped per connection, so callbacks from an ended one are ignored. */
    private int $generation = 0;
    /** The connection awaitOpen() has already waited on. */
    private int $awaited = 0;
    private ?float $retryAt = null;
    private float $delay = self::BACKOFF_START;
    private bool $connected = false;
    private bool $closed = false;
    private int $owner;

    /**
     * @param \Closure(\Closure(): void, \Closure(string, string): void, \Closure(): void): StreamHandle $open
     * @param \Closure(list<string>): void $onChange `[]` means "drop every entry"
     * @param \Closure(bool): void $onState
     * @param \Closure(): float $clock seconds
     * @param (\Closure(): int)|null $pid
     */
    public function __construct(
        private readonly \Closure $open,
        private readonly \Closure $onChange,
        private readonly \Closure $onState,
        private readonly \Closure $clock,
        private ?\Closure $pid = null,
    ) {
        $this->pid ??= static fn (): int => (int) getmypid();
        $this->owner = ($this->pid)();
    }

    public function connected(): bool
    {
        return $this->connected;
    }

    public function start(): void
    {
        $this->adoptAfterFork();
        if ($this->closed || $this->handle !== null || $this->retryAt !== null) {
            return;
        }
        $this->connect();
    }

    /**
     * An answer fetched before the stream is open can never be served as fresh, so without this the
     * first read of every connection is asked again (Ro-bot flag-stream-cache-F11). Once per
     * connection, so a stream that never answers slows one read, not every read until it is dropped.
     */
    public function awaitOpen(float $seconds): void
    {
        if ($this->connected || $this->awaited === $this->generation) {
            return;
        }
        $this->awaited = $this->generation;
        $this->handle?->awaitOpen($seconds);
    }

    public function pump(): void
    {
        $this->adoptAfterFork();
        $this->handle?->pump();
        if (!$this->closed && $this->retryAt !== null && ($this->clock)() >= $this->retryAt) {
            $this->retryAt = null;
            $this->connect();
        }
    }

    public function close(): void
    {
        $this->adoptAfterFork();
        $this->closed = true;
        $this->retryAt = null;
        $handle = $this->handle;
        $this->handle = null;
        ++$this->generation;
        $handle?->close();
        $this->setConnected(false);
    }

    /**
     * The keys a `flags_changed` event names; a malformed one cannot be trusted, so it reads as all.
     *
     * @return list<string>
     */
    public static function keysOf(string $data): array
    {
        $event = json_decode($data, true);
        $keys = is_array($event) ? ($event['keys'] ?? null) : null;
        if (!is_array($keys) || !array_is_list($keys)) {
            return [];
        }
        foreach ($keys as $key) {
            if (!is_string($key)) {
                return [];
            }
        }

        return $keys;
    }

    /**
     * A forked child inherits the parent's connection but must not read it: both processes would
     * consume the same socket. The child starts over with its own.
     */
    private function adoptAfterFork(): void
    {
        $pid = ($this->pid)();
        if ($pid === $this->owner) {
            return;
        }
        $this->owner = $pid;
        // Kept referenced for the life of the process, never closed: freeing the handle makes
        // curl close (and, over TLS, shut down) the socket the parent is still reading.
        static $inherited = [];
        $inherited[] = $this->handle;
        $this->handle = null;
        ++$this->generation;
        $this->retryAt = null;
        $this->delay = self::BACKOFF_START;
        $this->setConnected(false);
    }

    private function connect(): void
    {
        $generation = ++$this->generation;
        try {
            $handle = ($this->open)(
                function () use ($generation): void {
                    if ($generation === $this->generation) {
                        $this->delay = self::BACKOFF_START;
                        $this->setConnected(true);
                    }
                },
                function (string $event, string $data) use ($generation): void {
                    if ($generation === $this->generation && $event === self::EVENT) {
                        ($this->onChange)(self::keysOf($data));
                    }
                },
                function () use ($generation): void {
                    if ($generation === $this->generation) {
                        $this->ended();
                    }
                },
            );
        } catch (\Throwable) {
            // S11: a stream that cannot even be set up is a dropped stream, never a failed read.
            $this->ended();

            return;
        }
        if ($generation === $this->generation) {
            $this->handle = $handle;
        }
    }

    private function ended(): void
    {
        $this->handle = null;
        ++$this->generation;
        $this->setConnected(false);
        if (!$this->closed) {
            $this->retryAt = ($this->clock)() + $this->delay;
            $this->delay = min($this->delay * 2, self::BACKOFF_MAX);
        }
    }

    private function setConnected(bool $connected): void
    {
        if ($this->connected === $connected) {
            return;
        }
        $this->connected = $connected;
        ($this->onState)($connected);
    }
}
