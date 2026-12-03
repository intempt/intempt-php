<?php

/**
 * Copyright 2026 Intempt Technologies
 * Licensed under the Apache License, Version 2.0.
 */

declare(strict_types=1);

namespace Intempt;

interface Credentials extends \Stringable
{
    /** The full `Authorization` header value. */
    public function authorizationHeader(): string;
}
