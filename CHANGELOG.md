# Changelog

## 5.1.0 — 2026-12-16

### Added

- `Choose` reads `variantKey` from each `/v1/choose` row (string only, else null) and exposes it as
  `Choice::$variantKey`; the exposure item sends `variantKey` with `variantId` when present. A row without it
  sends the same item as before. `Choice::jsonSerialize()` now includes `variantKey`.

## 5.0.0 — 2026-12-06

### Changed — breaking

- **Init takes only the short source token** (C-7.2b, plan.md Decisions 6 Dec): the 24-character
  lowercase Crockford base32 token created with the source, as `new Intempt($token)` or
  `['token' => $token]`. It is validated on init and sent as `Authorization: Source <token>`.
  `org`, `project`, `apiKey`, `sourceId` and `flagStream` are no longer options and throw by name;
  the API-key and long `a.b.c` token credentials (`ApiKeyCredentials`, `parseClaims`) are removed.
  `Config::$org`, `$project`, `$sourceId`, `$flagStream` and `projectPath()` are gone; `Config::route()`
  replaces the path builder.
- **Every call goes to a short per-call path**, with no org, project or `sourceId` in path or body:
  `POST /v1/track` (body `{track:[...]}` unchanged), `POST /v1/choose`, `POST /v1/expose`,
  `POST /v1/feeds/{feedId}/data`, `POST /v1/consents/data`. The old `/v1/{org}/projects/...` routes
  are no longer used by this version; installed 4.x clients are unaffected.
- **Flags ride on `/v1/choose`.** `variation()`, `variationDetail()`, the typed calls and
  `allFlags()` read the `flags` map of the choose answer (`{key: {value, valueType, variationId,
  variant}}`), always with `exposure: false`. `/flags/evaluate`, `/flags/all`, `/flags/expose` and
  `/flags/stream` are not called. There is no stream and no fresh cache, so every read asks the
  server; the 24 h last-known cache still covers an outage.
- **Exposure is recorded on read.** A flag read, a key read from the `allFlags()` map and a
  `Choice::$body` read each queue one exposure, sent as batched `POST /v1/expose` (at most 100 per
  request) by `flush()`, `close()`, the next `allFlags()` and the exit hook. `$disableExposure`
  records nothing. `choose()` always sends `exposure: false`.
- **`Choice` carries its body always** (an empty string included) and exposes it through a magic
  `body` property so the read can record the exposure; `name` comes from `selectorName` when the
  answer has it. `profileId` no longer needs a `sourceId` anywhere, since there is none.

### Removed

- `ApiKeyCredentials`, `FlagStream`, `SseStream`, `StreamHandle`, the `flagStream` option and the
  `Transport::openStream()` method.

### Not verified live

`/v1/track` was checked against the local gateway; `/v1/choose`, `/v1/expose`, `/v1/feeds` and
`/v1/consents` are not on the gateway yet and are covered by a loopback test server scripted from
the contract.

## 4.0.0 — 2026-12-02

### Changed — breaking

- **`optOut()` discards the buffered events at once** (SDK-API-CONTRACT optOut). Before, they were
  dropped only at send, so an `optIn()` before the next flush still sent events captured before the
  `optOut()`. A batch already being sent is dropped by the send-time gate.
- **Flags read the flag routes; `variation()` no longer reads experiments or
  personalizations** (D20, F32). `variation()`, `variationDetail()` and the typed
  calls read `POST …/flags/evaluate`, which records the exposure; with
  `$disableExposure` they read `POST …/flags/all` for that one key, which records
  nothing. `/optimization/choose-api` is never used for a flag, and there is no
  fallback to it. A key that names an experiment or a personalization now returns
  the default: read those with `choose()`.
- **`allFlags()` returns a `FlagMap`, not an array.** It reads `POST …/flags/all`
  and records nothing; the first read of each served key from the map
  (`$flags['k']`, `get()`, `foreach`, `toArray()`, `json_encode`) queues one
  `POST …/flags/expose` for that map. `isset()`, `has()`, `keys()` and
  `count()` queue nothing. Code that used `array_keys($flags)` uses `$flags->keys()`.
  The read never waits on the network: the queue is sent by `flush()`, `close()`,
  the next `allFlags()` on the same client, and at exit by a shutdown hook that
  under PHP-FPM calls `fastcgi_finish_request()` first, so the response is not
  held (the app's shutdown functions run before it). Each send is bounded by
  `flagTimeout`; a timeout or network error ends that pass and keeps the rest for
  the next one, and what `close()` or exit still cannot send is logged as not
  recorded.
- **`jsonVariation()` takes and returns `mixed`, not `array`** (F30 #4, as Node,
  Python and Swift). A served string, number or boolean is returned instead
  of the default; an object is still an associative array. The value is typed
  against the default as every read is: an array default asks for any JSON value
  unless the server declares another `valueType`, a scalar default asks for that
  scalar type, a `null` default accepts anything, and a flag that serves `null`
  returns the default. Code that typed the result as `array` checks it.
- **No flag call throws for a caller mistake** (S11). A key that is empty or does not
  match `^[a-zA-Z0-9_-]+$` returns the default with `errorCode: FLAG_NOT_FOUND`; a
  context with no usable identity returns it with `TARGETING_KEY_MISSING`; neither
  sends a request, and each warns once per key. Both used to throw
  `IntemptConfigException`. A closed client still throws.
- **Flag reads time out after `flagTimeout`** (seconds, default 2), not `timeout`
  (S11 #3).

### Deprecated

- **`waitForInitialization()`** does nothing (there is nothing to load); removed in the next major.

### Added

- **`choose($context, $names, $groups, $disableExposure)`** for experiments and
  personalizations over `POST …/optimization/choose-api` (D13), returning
  `list<Choice>` (`name`, `group`, `body`, and `experienceId`, `variantId`, `reason`
  when the server sends them). A failed call returns `[]` and logs; a bad context or
  name throws. Bounded by `flagTimeout` (D19). New `ChooseContext`.
- **`FlagDetail` carries the answer** (F6): the server's `reason` passed through
  unmapped (`targeted`, `not_targeted`, `not_in_rollout`, `off`, `killed`, ...),
  `variationId`, `valueType`, `rule`, `variant`, and `errorCode` (`FLAG_NOT_FOUND`
  on a 404, `TYPE_MISMATCH`, `TARGETING_KEY_MISSING`, `GENERAL`).
- **Typed reads check the server's `valueType`** as well as the PHP type (F30): a
  mismatch returns the default with `TYPE_MISMATCH`.
- **`FlagsClient`**: the flag surface on its own transport, without the tracking
  client (F33).
- **`flagTimeout` option**, also accepted by `setConfig()`.
- **`FlagsClient::flush()`** sends the queued flag exposures; `Intempt::flush()`
  sends them as well as the event buffer.

- **Flag stream and cache** (F15, the Node and Python contract): one
  `GET …/flags/stream` per client; while it is connected an answer younger than 60 s
  is served from memory, and a `flags_changed` event drops the changed keys at once (a
  malformed event drops every entry). Reconnects with a backoff of 1 s doubling to
  60 s; 45 s without a byte drops the connection. A failed read (timeout, network,
  5xx, 429, unreadable answer) serves the last answer for up to 24 h with
  `reason: 'cached'`; a 404 or an unserved flag forgets it. At most 10,000 entries per
  client. PHP has no background thread: the stream moves when a flag read runs.
  **Exposure counts change in long-running processes:** a repeat read answered from
  memory sends no `/flags/evaluate`, so the server records no exposure for it (as in
  Node).
- **`flagStream` option** (fixed at construction): on by default for the CLI SAPI,
  off under PHP-FPM, CGI and mod_php, where a client lives for one request and every
  check asks the server.

### Fixed

- **The first flag read of a client is cached.** The stream opened during the
  first read and was connected only after that read's `/flags/evaluate` answered,
  and an answer fetched before the stream was open is never served as fresh, so
  the second read asked the server again (Ro-bot flag-stream-cache-F11: 3
  evaluates where 2 were expected). The first read now waits for the stream's
  first connection before asking. A connection not open within 0.5 s, or refused,
  is dropped for one immediate retry, waited for up to another 0.5 s; if that
  fails too, the read asks as before (its answer is not served as fresh) and the
  stream reconnects with its normal backoff. The whole wait never exceeds
  `flagTimeout`, happens once per client, and later reconnects are never waited
  for. The same in the Node and Java SDKs.
- **A process forked with `pcntl_fork` no longer sends what it inherited.** The
  child got the parent's queued flag exposures and buffered events, and sent them
  from `flush()`, `close()` or its inherited shutdown hook while the parent sent
  them too, so each was counted twice. The child now drops them on its first
  queue, flush or exit (the parent sends them; nothing is reported dropped) and
  sends only what it queues itself. It also opens its own HTTP connection instead
  of writing on the parent's keep-alive one, and `close()` in the child no longer
  closes the parent's flag stream connection. The fork is detected by a change of
  process id, as PHP has no at-fork hook.

## 3.1.0 — 2026-11-17

### Added

- **`hasOptedOut()`** (INT-5411), the inverse of `isOptedIn()`, as the public docs
  already show it.

### Fixed

- **Dates in properties and attributes are sent as ISO-8601 strings** (INT-5413). A
  `DateTimeInterface` anywhere in `properties`, `traits` or `attributes`, nested
  arrays included, is sent as UTC `Y-m-d\TH:i:s.v\Z` (e.g. `2026-03-01T15:15:30.123Z`),
  as the Swift, JS, Node and RN SDKs do. It was sent as PHP's
  `{"date","timezone_type","timezone"}` object. The `timestamp` option is unchanged
  (epoch milliseconds).
- **`ordered()` keeps every product line** (INT-5410). Each line now gets its own
  `eventId`; the lines shared one, and the server kept only one of them.

## 3.0.0 — 2026-11-13

### Changed

- **Delivery is sent once — breaking for anyone relying on retries or on exceptions**
  (INT-7436, INT-7444). 503 and 429 get exactly one resend after `Retry-After`,
  clamped to 1–60 s (1 s when absent); a wait past 5 s drops instead of sleeping
  inside the caller's request. Every other status, and a timeout after the request
  was written, drops the batch. A request that never reached the server is kept for
  the next flush in batch mode and dropped in direct mode. Removed: exponential
  backoff, the 5-failure breaker, and 413 halving.
- **Delivery problems are reported, not thrown — breaking in direct mode.** `track`,
  `trackBatch`, `identify`, `group`, commerce and consent no longer throw
  `IntemptApiException`. `track`, `trackBatch`, `identify` and `group` return `bool`
  (accepted or not). A new `onDeliveryFailure` option receives a `DeliveryFailure`
  once per batch on its final outcome (`kind` transport/terminal/dropped, `status`,
  `eventCount`, `eventIds`, `retryAfter`, `terminal`); a listener that throws is
  logged and ignored. `flush()` and `close()` return `['sent' => int, 'failed' => int]`.
  Caller mistakes still throw `IntemptConfigException`; `recommend()` still throws.
- **BREAKING: `consent->grant()` and `consent->revoke()` return `bool`** (was `void`;
  ruling R2). A delivery failure returns `false`, logs at error level and fires
  `onDeliveryFailure` once; it is never thrown and never silent. A never-reached consent
  request is dropped and reported `dropped`, as in direct mode.
- **BREAKING: a never-reached batch waits `flushMs` before the next width-triggered send,
  and a full queue drops the oldest event** (ruling R4). `flushMs` was accepted and ignored;
  it is now the wait after a kept batch, during which `track()` starts no network attempt.
  An explicit `flush()`, `close()` or the exit hook still tries at once. At `maxQueue` the
  oldest waiting event is dropped and reported `dropped` and the new one is queued
  (`track()` returns `true`); previously the new event was dropped.

### Added

- **Flag errors are visible** (INT-7454). A new `onFlagError` option receives a
  `FlagError` (`key`, `kind` auth/bad_request/server/timeout/network/parse,
  `status`) whenever a flag call falls back to the default; a hook that throws is
  logged and ignored. A 401/403 logs at error level once per client, naming the
  key prefix and sourceId, then at debug. `variationDetail($key, $context, $default)`
  is public and returns `FlagDetail` with `reason: 'error'` and the `FlagError` on
  failure; a 200 with no choice, or with no `choices` field, still reads `off`
  (INT-7457). A 200 whose `choices` is present but not a list is kind `parse`, as in
  intempt-node. Nothing throws.

- **Evaluation is separate from exposure** (INT-7456, SDK side). `allFlags()` sends
  `exposure: false` (evaluate only). Single-flag reads still record the exposure
  (field absent, so older backends behave as before) and take
  `disableExposure: true` per call for pre-render/prefetch. Needs the
  audience-service change to take effect; an older backend ignores the field.

## 2.1.0 — 2026-11-12

### Changed

- **`sourceId` is validated at construction** (INT-7455). It must be a positive
  64-bit integer as a string of digits (`^[1-9][0-9]{0,18}$`, at most
  9223372036854775807), which is what the API parses. A value such as `"abc"`,
  `"0"` or a 20-digit id used to pass and then fail every track and consent
  call; it now throws.
- **Consent is sent while opted out** (INT-7437, ruling D-5). After `optOut()`
  consent records were dropped silently, so a person who had opted out could not
  withdraw consent. Grant and revoke are now sent regardless of opt-out, as the
  client SDKs do; tracking writes stay suppressed.

## 2.0.0 — 2026-09-03

### Removed

- **`alias()` — breaking.** Linking two user identities is the platform's job,
  not the caller's. Ingestion already converges two user ids that ever share an
  identifier — device, email, phone — onto one root, with nobody declaring
  anything. `alias()` only reached the case of two ids that never co-occur,
  which is an id-scheme migration and belongs in a server-side backfill. A
  wrong call permanently fused two real people and there is no unmerge.
  `identify()` is unchanged and remains the stitch trigger.

## 1.1.0 — 2026-09-01

### Added — reading flags

`variation`, `boolVariation`, `stringVariation`, `numberVariation`,
`jsonVariation`, `allFlags` and `waitForInitialization`, plus the `FlagContext`
value object. Evaluation is server-side: the SDK sends an identity and a set of
keys to `/optimization/choose-api` and returns what comes back. It derives
nothing locally, which is enforced by a CI guard rather than by convention —
an SDK cannot re-derive a draw it did not witness, so any client-side bucket
arithmetic would disagree with the platform for some people, silently.

Every read returns the caller's default when the service cannot answer, in the
caller's own type. A failure is one WARN line, never an exception, because a
flag read sits on the request path and a personalization outage must not become
an outage of the thing being personalized.

### Deliberately absent

- **`variationDetail()` and a public `FlagDetail`.** The serving response
  carries no reason, so the only honest reason this SDK could return is
  "unknown" for every call. Withheld until the platform sends one, rather than
  shipped returning a constant a caller would reasonably act on.
- **`FlagContext::accountId`.** Accepted in an earlier draft and removed before
  release: the service identifies by `sourceId` / `profileId` / `userId` only,
  so an account-only caller would have had every flag return its default
  forever, with nothing raised.

### Validated at the call site, not absorbed

A flag read returns your default when Intempt cannot answer. It does **not**
do that for a mistake you can fix, because absorbing one produces an
integration that looks healthy while every key reads its default forever:

- **A context the service cannot resolve raises.** It needs either a `userId`,
  or a `profileId` together with a `sourceId` configured on the client — the
  serving endpoint resolves an entity by one or the other and rejects anything
  else. An empty context, a blank `userId`, or a `profileId` with no configured
  `sourceId` all used to reach the service, be rejected there, and come back as
  a silent default.
- **A key raises unless it matches `^[a-zA-Z0-9_-]+$`.** The service applies the
  same expression and answers a violation with a 400.

### Known limitations, recorded rather than hidden

- **`allFlags()` records an exposure on every running Server experiment**,
  including keys the caller never reads. The endpoint has no suppress field, so
  no SDK can avoid it. Prefer `variation()` per key where denominators matter.
- **`userId` is ignored when `profileId` is present.** The service tests
  `sourceId` + `profileId` first. The precedence is the caller's to choose;
  it is documented so it can be chosen deliberately.
- **A key must match `^[a-zA-Z0-9_-]+$`.** Checked locally now, so a key the
  service would reject fails loudly at the call site instead of resolving to a
  default.

### Corrects 1.0.0

1.0.0 listed **Experiments and personalizations** under *Deliberately absent*,
reasoning that "they resolve a web experience against a page, and a server has
no page". That is true of the `web` channel and false of `api`, which is a
first-class server-side experience type — which is why this release exists.
The 1.0.0 text is left as written rather than edited, since it is what shipped.

### Fixed

- `scripts/check-no-local-bucketing.mjs` reported success on a tree it had
  never read: a missing source root produced zero files, zero breaches and
  exit 0. A missing root and a zero-file scan are both errors now, reported
  before the allowlist checks, and the pass line states the file count. The CI
  job asserts both vacuous shapes fail.

## 1.0.1 — 2026-08-18

- Fix: `tests/FakeServer.php` and `tests/ExampleAppTest.php` referenced the
  pcntl-only `SIGTERM` constant without pcntl being an installed extension,
  fataling the suite in any environment matching CI's extension set
  (`curl`, `json`). Replaced with the literal `15`.
- Fix: `examples/bare/send.php` and `examples/basic/app.php` hardcoded
  `require __DIR__.'/../../vendor/autoload.php'`, which only resolves when
  the example runs from within this repo. Installed as a real Composer
  dependency, that path lands one level short of the consumer's own
  `vendor/autoload.php` and fatals. Both now try the repo-relative and the
  installed-package-relative path.

## 1.0.0 — 2026-08-16

First release. Server-side SDK, Apache 2.0, derived from mixpanel-php; see
[NOTICE](./NOTICE) for what was taken and what changed.

### The surface

`track`, `trackBatch`, `identify`, `group`, `alias`, `consent.grant/revoke`,
`ecommerce->productViewed/addedToCart/ordered`, `recommend`,
`optIn`/`optOut`/`isOptedIn`, `flush`, `close`, `setConfig`, `config`,
`buffered`.

Identical to `intempt-node` and `intempt-python` allowing for language idiom, so a
customer switching languages gets the same delivery semantics for the same call.
The shared contract is in [ARCHITECTURE.md](./ARCHITECTURE.md).

### Deliberately absent

- **Experiments and personalizations.** They resolve a web experience against a
  page, and a server has no page. Browser SDK territory.
- **`profileId` and `masterId`.** The only identifiers are `userId` and
  `accountId`, both values the caller already owns.
- **Console and configuration operations.** Journeys, dashboards, segments and
  brand belong to the CLI and MCP server.

### Delivery guarantees

- Every method raises on failure. Nothing is swallowed.
- Retry policy: 413 halves the batch width and recovers by doubling after ten
  full-width successes; 429 honours `Retry-After`; 5xx/408/timeout back off
  exponentially, floored at 100ms and capped at 10 minutes; other 4xx drop the
  batch; five consecutive failures stop batching and report what is stranded.
- `close()` is bounded at 30 seconds and says how many events it abandoned.
  `flush()` is unbounded.
- Opt-out is enforced in the send path, so events buffered before `opt_out()`
  are discarded rather than transmitted by a later flush.
- A platform id never goes through `(int)`. A 19-digit snowflake exceeds float
  precision and a numeric round trip addresses a different source.
- Consent timestamps are epoch **seconds**; `/track` is milliseconds.
- Delivery is at-least-once. Ingestion has no idempotency key, so a retry after
  a lost response duplicates rows.
