<?php

/**
 * Copyright 2026 Intempt Technologies
 * Licensed under the Apache License, Version 2.0.
 */

declare(strict_types=1);

namespace Intempt;

/**
 * One open `/flags/stream` connection. PHP has no background reader, so the connection only moves
 * when pump() or awaitOpen() is called; pump() reads what has arrived and never waits.
 *
 * @internal
 */
interface StreamHandle
{
    public function pump(): void;

    /** Pumps until the server has answered, the connection has ended, or $seconds have passed. */
    public function awaitOpen(float $seconds): void;

    /** Final, and fires no close callback. */
    public function close(): void;
}
