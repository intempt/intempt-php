<?php

declare(strict_types=1);

namespace Intempt;

/**
 * Who is being evaluated.
 *
 * `profileId` is the anonymous/device identifier. Supplying the same value before and after a
 * person signs in is what keeps their assignment stable across the transition.
 *
 * **Precedence is not the order of these arguments.** The gateway supplies the source from the
 * token, so the service always has one: it tests `profileId` non-blank FIRST and only falls through
 * to `userId`. A context carrying both segments on the PROFILE and the `userId` is never read.
 * Supply one deliberately (`EXP-ASSIGN-005`).
 *
 * **There is no `accountId`, and that is not an omission.** The serving endpoint's `Identification`
 * carries exactly `profileId` and `userId` (the source comes from the token). An account-only
 * request satisfies neither branch above, so the service throws before it evaluates anything — and this SDK absorbs a service
 * failure by design, so such a caller would receive their default for every flag, forever, behind a
 * single WARN line. A declared parameter that silently disables the SDK is worse than no parameter,
 * so a caller who passes one now gets an immediate `Error: Unknown named parameter $accountId` at
 * the call site, which is a programming error they can fix.
 *
 * `sessionId` is optional and scopes exposure counting. Omitting it is not free: the service files
 * every exposure under a session literally named `default`, and a `ONCE_PER_VISIT` experience then
 * serves an entity once and never again, because the stored session always equals the incoming one.
 *
 * **An identity is required, and it is checked.** An empty context or a blank `userId` and
 * `profileId` is answered 400. The flag
 * calls check `hasIdentity()` first and return the default with `TARGETING_KEY_MISSING` and one
 * warning per key (S11), so the mistake is visible without a request or a throw.
 */
final class FlagContext
{
    public function __construct(
        public readonly ?string $userId = null,
        public readonly ?string $profileId = null,
        public readonly ?string $sessionId = null,
    ) {
    }

    /**
     * Whether the service can answer this context at all: a non-blank userId, or a non-blank
     * profileId with a source id. Blankness is checked, not truthiness, because the service's own
     * test is `isBlank()`.
     */
    public function hasIdentity(): bool
    {
        return Validate::present($this->userId) || Validate::present($this->profileId);
    }
}
