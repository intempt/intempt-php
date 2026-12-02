<?php

declare(strict_types=1);

namespace Intempt;

/**
 * A value and why it was returned, from variationDetail() (F6).
 *
 * `$reason` is the server's reason passed through unmapped (targeted, not_targeted, not_in_rollout,
 * off, killed, not_client_side, or one added later), `off` when an older server sent none,
 * `cached` when the read failed and the last answer was served (F15), or `error` when the default
 * came back for a known cause. Then `$errorCode` names it in OpenFeature
 * terms: FLAG_NOT_FOUND, TYPE_MISMATCH, TARGETING_KEY_MISSING or GENERAL, and `$error` says how the
 * call itself failed when it did.
 */
final class FlagDetail
{
    public function __construct(
        public readonly mixed $value,
        public readonly string $reason,
        public readonly ?FlagError $error = null,
        /** @var 'FLAG_NOT_FOUND'|'TYPE_MISMATCH'|'TARGETING_KEY_MISSING'|'GENERAL'|null */
        public readonly ?string $errorCode = null,
        public readonly ?int $variationId = null,
        /** The flag's declared type: boolean, string, number or json. */
        public readonly ?string $valueType = null,
        /** The matched rule's 1-based position; 0 when a shipped flag served everyone. */
        public readonly ?int $rule = null,
        public readonly ?string $variant = null,
    ) {
    }
}
