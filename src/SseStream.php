<?php

/**
 * Copyright 2026 Intempt Technologies
 * Licensed under the Apache License, Version 2.0.
 */

declare(strict_types=1);

namespace Intempt;

/**
 * A long-lived GET read as server-sent events on its own curl multi handle, so it never shares a
 * socket with the flag reads and a pump never blocks. `onClose` fires exactly once: a refused
 * status, a transport failure, the server ending it, or IDLE seconds without a byte (heartbeat
 * comments included). close() ends it without firing `onClose`.
 *
 * @internal Opened through Transport::openStream().
 */
final class SseStream implements StreamHandle
{
    /** Three missed 15 s heartbeats (contract C2): the stream is treated as dead and reopened. */
    public const IDLE = 45.0;

    private ?\CurlMultiHandle $multi;
    private ?\CurlHandle $easy;
    private bool $finished = false;
    private bool $opened = false;
    private float $lastByteAt;
    private string $buffer = '';
    private string $event = '';
    /** @var list<string> */
    private array $data = [];

    /**
     * @param list<string> $headers
     * @param \Closure(): void $onOpen
     * @param \Closure(string, string): void $onMessage
     * @param \Closure(): void $onClose
     * @param \Closure(): float $clock
     */
    public function __construct(
        string $url,
        array $headers,
        private readonly Logger $logger,
        private readonly \Closure $onOpen,
        private readonly \Closure $onMessage,
        private readonly \Closure $onClose,
        private readonly \Closure $clock,
    ) {
        // Armed before any answer, unlike Node: a server that accepts and never answers must not
        // hold the stream slot forever with no timer behind it.
        $this->lastByteAt = ($this->clock)();
        $easy = curl_init();
        $multi = curl_multi_init();
        curl_setopt_array($easy, [
            CURLOPT_URL => $url,
            CURLOPT_HTTPGET => true,
            CURLOPT_HTTPHEADER => $headers,
            CURLOPT_NOSIGNAL => true,
            CURLOPT_HEADERFUNCTION => fn (\CurlHandle $handle, string $line): int => $this->header($handle, $line),
            CURLOPT_WRITEFUNCTION => fn (\CurlHandle $handle, string $chunk): int => $this->body($chunk),
        ]);
        curl_multi_add_handle($multi, $easy);
        $this->easy = $easy;
        $this->multi = $multi;
    }

    public function pump(): void
    {
        if ($this->multi === null) {
            return;
        }
        do {
            $status = curl_multi_exec($this->multi, $running);
        } while ($status === CURLM_CALL_MULTI_PERFORM);
        if ($status !== CURLM_OK || curl_multi_info_read($this->multi) !== false) {
            $this->finish(true);

            return;
        }
        if (($this->clock)() - $this->lastByteAt > self::IDLE) {
            $this->finish(true);
        }
    }

    public function awaitOpen(float $seconds): void
    {
        // Wall time, not the injected clock: this waits on a real socket, and a test clock that
        // does not move would never let it end.
        $deadline = microtime(true) + $seconds;
        $this->pump();
        while ($this->multi !== null && !$this->opened && ($left = $deadline - microtime(true)) > 0) {
            // Returns at once while curl has no socket yet (name lookup), which would spin.
            if (curl_multi_select($this->multi, $left) < 1) {
                usleep(1_000);
            }
            $this->pump();
        }
    }

    public function close(): void
    {
        $this->finish(false);
    }

    private function header(\CurlHandle $handle, string $line): int
    {
        $this->lastByteAt = ($this->clock)();
        if (trim($line) !== '') {
            return strlen($line);
        }
        $status = (int) curl_getinfo($handle, CURLINFO_RESPONSE_CODE);
        if ($status !== 200) {
            $this->logger->debug(sprintf('[intempt] flag stream refused with %d', $status));

            // A length other than the one given aborts the transfer, so no body is ever read.
            return 0;
        }
        $this->opened = true;
        ($this->onOpen)();

        return strlen($line);
    }

    private function body(string $chunk): int
    {
        $this->lastByteAt = ($this->clock)();
        $this->buffer .= $chunk;
        while (($at = strpos($this->buffer, "\n")) !== false) {
            $line = rtrim(substr($this->buffer, 0, $at), "\r");
            $this->buffer = substr($this->buffer, $at + 1);
            $this->line($line);
        }

        return strlen($chunk);
    }

    private function line(string $line): void
    {
        if ($line === '') {
            if ($this->data !== []) {
                ($this->onMessage)($this->event !== '' ? $this->event : 'message', implode("\n", $this->data));
            }
            $this->event = '';
            $this->data = [];
        } elseif (str_starts_with($line, 'event:')) {
            $this->event = trim(substr($line, 6));
        } elseif (str_starts_with($line, 'data:')) {
            $data = substr($line, 5);
            $this->data[] = str_starts_with($data, ' ') ? substr($data, 1) : $data;
        }
    }

    private function finish(bool $notify): void
    {
        if ($this->finished) {
            return;
        }
        $this->finished = true;
        if ($this->multi !== null && $this->easy !== null) {
            curl_multi_remove_handle($this->multi, $this->easy);
        }
        // Dropping the references closes the socket; curl_close() is a no-op since PHP 8.0.
        $this->easy = null;
        $this->multi = null;
        if ($notify) {
            ($this->onClose)();
        }
    }
}
