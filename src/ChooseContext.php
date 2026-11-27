<?php

/**
 * Copyright 2026 Intempt Technologies
 * Licensed under the Apache License, Version 2.0.
 */

declare(strict_types=1);

namespace Intempt;

/**
 * Who choose() serves. Not FlagContext: choose-api also spends `sessionId` on once_per_visit, and
 * the flag module stays free of choose().
 *
 * `profileId` pairs with the client's sourceId. When both ids are sent the service buckets on the
 * profile and never reads the userId, so pass one identifier and hold it constant.
 */
final class ChooseContext
{
    public function __construct(
        public readonly ?string $userId = null,
        public readonly ?string $profileId = null,
        public readonly ?string $sessionId = null,
    ) {
    }
}
