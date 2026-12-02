<?php

/**
 * Copyright 2026 Intempt Technologies
 * Licensed under the Apache License, Version 2.0.
 */

declare(strict_types=1);

namespace Intempt;

/**
 * The version on the wire (X-Intempt-Lib). Its own class so the transport does not load the
 * tracking client (F33); `Intempt::VERSION` aliases it and the release workflow reads that.
 */
final class Version
{
    public const SDK = '3.1.0';
}
