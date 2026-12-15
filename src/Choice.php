<?php

/**
 * Copyright 2026 Intempt Technologies
 * Licensed under the Apache License, Version 2.0.
 */

declare(strict_types=1);

namespace Intempt;

/**
 * One experience answer. Reading `$choice->body` is what records the exposure (plan.md Decisions
 * 6 Dec item 18): the server is always asked with `exposure: false`, and the first read queues one
 * batched `POST /v1/expose`. The body is always present, an empty string included (item 26).
 *
 * `body` is a magic property on purpose: PHP has no getter hook on a public property, and a method
 * would make the exposure depend on the caller remembering to call it.
 *
 * @property-read mixed $body
 */
final class Choice implements \JsonSerializable
{
    private bool $pending;

    /** @param (\Closure(): void)|null $expose queues the exposure; null when there is nothing to record */
    public function __construct(
        public readonly string $name,
        public readonly ?string $group,
        private readonly mixed $rawBody,
        public readonly ?int $experienceId = null,
        public readonly ?int $variantId = null,
        public readonly ?string $reason = null,
        public readonly ?string $variantKey = null,
        private readonly ?\Closure $expose = null,
    ) {
        $this->pending = $expose !== null;
    }

    public function __get(string $name): mixed
    {
        if ($name !== 'body') {
            trigger_error(sprintf('Undefined property: %s::$%s', self::class, $name), E_USER_WARNING);

            return null;
        }
        if ($this->pending && $this->expose !== null) {
            $this->pending = false;
            ($this->expose)();
        }

        return $this->rawBody;
    }

    public function __isset(string $name): bool
    {
        return $name === 'body' && $this->rawBody !== null;
    }

    /** @return array<string, mixed> */
    public function jsonSerialize(): array
    {
        return [
            'name' => $this->name,
            'group' => $this->group,
            'body' => $this->__get('body'),
            'experienceId' => $this->experienceId,
            'variantId' => $this->variantId,
            'variantKey' => $this->variantKey,
            'reason' => $this->reason,
        ];
    }
}
