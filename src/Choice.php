<?php

/**
 * Copyright 2026 Intempt Technologies
 * Licensed under the Apache License, Version 2.0.
 */

declare(strict_types=1);

namespace Intempt;

/**
 * One served experience or personalization. Production choose-api sends only name, group and body;
 * experienceId, variantId and reason are present only on audience-service builds that send them.
 */
final class Choice
{
    public function __construct(
        public readonly string $name,
        public readonly ?string $group,
        public readonly mixed $body,
        public readonly ?int $experienceId = null,
        public readonly ?int $variantId = null,
        public readonly ?string $reason = null,
    ) {
    }
}
