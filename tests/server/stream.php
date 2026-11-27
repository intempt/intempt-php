<?php

/**
 * `GET .../flags/stream` for the test double: a scripted SSE answer that relays what the test
 * appends to `stream-inbox`. Kept apart from the reply queue, so a client's background stream
 * never takes a reply a test queued for a flag read.
 *
 * Copyright 2026 Intempt Technologies
 * Licensed under the Apache License, Version 2.0.
 */

declare(strict_types=1);

/** @var string $dir */
/** @var array<string, string> $headers */
/** @var string $lockFile */

$lock = fopen($lockFile, 'c');
if ($lock !== false) {
    flock($lock, LOCK_EX);
}
file_put_contents($dir . '/stream-requests.jsonl', json_encode([
    'method' => $_SERVER['REQUEST_METHOD'] ?? '',
    'path' => $_SERVER['REQUEST_URI'] ?? '',
    'headers' => $headers,
]) . "\n", FILE_APPEND);
$streams = json_decode((string) @file_get_contents($dir . '/streams.json'), true) ?: [];
$script = array_shift($streams);
file_put_contents($dir . '/streams.json', json_encode(array_values($streams)));
if ($lock !== false) {
    flock($lock, LOCK_UN);
    fclose($lock);
}

if ($script === null || (int) $script['status'] !== 200) {
    http_response_code($script === null ? 404 : (int) $script['status']);
    echo '{}';

    return;
}

header('Content-Type: text/event-stream');
header('Cache-Control: no-cache');
while (ob_get_level() > 0) {
    ob_end_flush();
}
echo ": hb\n\n";
flush();

$inbox = $dir . '/stream-inbox';
$offset = 0;
$deadline = microtime(true) + ((int) $script['holdMs']) / 1000;
while (microtime(true) < $deadline && connection_aborted() === 0) {
    clearstatcache(true, $inbox);
    $size = (int) @filesize($inbox);
    if ($size > $offset) {
        $bytes = (string) file_get_contents($inbox, false, null, $offset);
        $offset += strlen($bytes);
        echo $bytes;
        flush();
    }
    usleep(10_000);
}
