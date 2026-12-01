<?php

/**
 * Copyright 2026 Intempt Technologies
 * Licensed under the Apache License, Version 2.0.
 */

declare(strict_types=1);

namespace Intempt\Tests;

use Intempt\StreamHandle;

/** One scripted `/flags/stream` connection: the test fires its callbacks by hand. */
final class FakeStreamHandle implements StreamHandle
{
    public int $pumps = 0;
    public bool $closed = false;
    /** @var list<\Closure(): void> run one per pump, so a test can land an event mid-read */
    public array $script = [];
    /** @var list<float> the bound of each awaitOpen() call */
    public array $awaits = [];
    /** Whether awaitOpen() sees the server answer within the bound. */
    public bool $opensWhenAwaited = false;
    /** @var (\Closure(self, float): void)|null run inside awaitOpen(), to play the server during the wait */
    public ?\Closure $onAwait = null;

    public function __construct(
        public readonly \Closure $onOpen,
        public readonly \Closure $onMessage,
        public readonly \Closure $onClose,
    ) {
    }

    public function pump(): void
    {
        ++$this->pumps;
        $step = array_shift($this->script);
        if ($step !== null) {
            $step();
        }
    }

    public function close(): void
    {
        $this->closed = true;
    }

    public function awaitOpen(float $seconds): void
    {
        $this->awaits[] = $seconds;
        if ($this->onAwait !== null) {
            ($this->onAwait)($this, $seconds);
        }
        if ($this->opensWhenAwaited) {
            $this->open();
        }
    }

    public function open(): void
    {
        ($this->onOpen)();
    }

    public function event(string $event, string $data): void
    {
        ($this->onMessage)($event, $data);
    }

    public function end(): void
    {
        ($this->onClose)();
    }
}
