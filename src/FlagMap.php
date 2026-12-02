<?php

/**
 * Copyright 2026 Intempt Technologies
 * Licensed under the Apache License, Version 2.0.
 */

declare(strict_types=1);

namespace Intempt;

/**
 * The flags allFlags() returned, key => value, read-only.
 *
 * `/flags/all` records no exposure, so this map reports it: the first read of each served key queues
 * one `/flags/expose` for this map (F32), which Flags sends after the response, never during the
 * read. Counting the prefetch would mark every page load as exposed and dilute the experiment. What
 * counts as a read:
 *
 *  - `$flags['k']`, `$flags['k'] ?? $x`, get(): records that key;
 *  - foreach, toArray(), json_encode(): read every value, so record every served key they reach;
 *  - isset(), has(), keys(), count(): record nothing.
 *
 * A key that was not served (null value) or came without a variationId records nothing.
 *
 * @implements \ArrayAccess<string, mixed>
 * @implements \IteratorAggregate<string, mixed>
 */
final class FlagMap implements \ArrayAccess, \IteratorAggregate, \Countable, \JsonSerializable
{
    /**
     * @param array<string, mixed> $values
     * @param array<string, int> $served key => variationId, removed once reported
     * @param \Closure(string, int): void $expose
     */
    public function __construct(
        private readonly array $values,
        private array $served,
        private readonly \Closure $expose,
    ) {
    }

    /** The served value, or $defaultValue when the key is absent or served nothing. */
    public function get(string $key, mixed $defaultValue = null): mixed
    {
        $served = $this->served[$key] ?? null;
        if ($served !== null) {
            unset($this->served[$key]);
            ($this->expose)($key, $served);
        }

        return $this->values[$key] ?? $defaultValue;
    }

    public function has(string $key): bool
    {
        return array_key_exists($key, $this->values);
    }

    /** @return list<string> */
    public function keys(): array
    {
        // A digit-only key such as "2024" is an int array key in PHP; the flag key is a string.
        return array_map('strval', array_keys($this->values));
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        $out = [];
        foreach ($this->keys() as $key) {
            $out[$key] = $this->get($key);
        }

        return $out;
    }

    public function offsetExists(mixed $offset): bool
    {
        return $this->has((string) $offset);
    }

    public function offsetGet(mixed $offset): mixed
    {
        return $this->get((string) $offset);
    }

    public function offsetSet(mixed $offset, mixed $value): never
    {
        throw new \LogicException('FlagMap is read-only');
    }

    public function offsetUnset(mixed $offset): never
    {
        throw new \LogicException('FlagMap is read-only');
    }

    /** @return \Generator<string, mixed> */
    public function getIterator(): \Generator
    {
        foreach ($this->keys() as $key) {
            yield $key => $this->get($key);
        }
    }

    public function count(): int
    {
        return count($this->values);
    }

    /** @return array<string, mixed> */
    public function jsonSerialize(): array
    {
        return $this->toArray();
    }
}
