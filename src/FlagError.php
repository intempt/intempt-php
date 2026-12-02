<?php

/**
 * Why a flag call fell back to the default (INT-7454, CONTRACT-R2 §S3).
 *
 * `kind`: auth (401/403), bad_request (other 4xx), server (5xx and 429), timeout
 * (no answer in time, or 408), network (never reached the service), parse (a
 * `/flags/evaluate` answer that is not a JSON object, or a `/flags/all` answer whose `flags`
 * is absent or not a list). `key` is null for allFlags().
 *
 * Copyright 2026 Intempt Technologies
 * Licensed under the Apache License, Version 2.0.
 */

declare(strict_types=1);

namespace Intempt;

final class FlagError
{
    /** @param 'auth'|'bad_request'|'server'|'timeout'|'network'|'parse' $kind */
    public function __construct(
        public readonly ?string $key,
        public readonly string $kind,
        public readonly ?int $status = null,
    ) {
    }
}
