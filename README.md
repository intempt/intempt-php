# Intempt PHP SDK

Server-side client for [Intempt](https://intempt.com). **Data in, decisions out.**

- **In** — events, identity, consent, commerce
- **Out** — recommendations from your feeds

This is a server library, not a browser one. It holds no per-user state: every call
takes its identifier explicitly.

```bash
composer require intempt/intempt-php
```

Requires PHP 8.1 or newer, with `ext-curl` and `ext-json`. No package dependencies.

## Quick start

```php
use Intempt\Intempt;

$intempt = new Intempt(getenv('INTEMPT_SOURCE_TOKEN'));   // the 24-character source token

$intempt->track('purchase', [
    'userId' => 'user@example.com',
    'properties' => ['total' => 99.99],
]);

$feed = $intempt->recommend([
    'userId' => 'user@example.com',
    'feedId' => '5292',
    'fields' => ['id', 'title'],
]);
```

The token is the only credential: it is created with the source, it identifies your
org, project and source, and every request sends it as `Authorization: Source <token>`.
Use a **server** (backend) source and keep its token out of apps and pages.
By default each call sends one request and returns when the server responds.

## API

| call | returns | endpoint |
| ---- | ------- | -------- |
| `new Intempt($config)` | client | — |
| `track($event, $options)` | `bool` | `POST /v1/track` |
| `trackBatch($events)` | `bool` | `POST /v1/track`, chunked |
| `identify($options)` | `bool` | `POST /v1/track` (reserved `Identify`) |
| `group($options)` | `bool` | `POST /v1/track` (reserved `Identify`) |
| `consent->grant($options)` | `bool` | `POST /v1/consents/data` |
| `consent->revoke($options)` | `bool` | `POST /v1/consents/data` |
| `ecommerce->productViewed($options)` | `void` | `POST /v1/track` |
| `ecommerce->addedToCart($options)` | `void` | `POST /v1/track` |
| `ecommerce->ordered($options)` | `void` | `POST /v1/track` |
| `recommend($options)` | `mixed` | `POST /v1/feeds/{id}/data` |
| `variation($key, $context, $default, $disableExposure = false)` | `mixed` | `POST /v1/choose` (`flags` of the answer); exposure sent on read as `POST /v1/expose`, none with `$disableExposure` |
| `variationDetail($key, $context, $default, $disableExposure = false)` | `FlagDetail` | as `variation` |
| `boolVariation` / `stringVariation` / `numberVariation` / `jsonVariation` | typed value | as `variation` |
| `allFlags($context)` | `FlagMap` | `POST /v1/choose`; first read of each served key queues one exposure for `POST /v1/expose`, sent after the response or by `flush()` |
| `choose($context, $names, $groups, $disableExposure = false)` | `list<Choice>` | `POST /v1/choose` (always `exposure: false`); reading `$choice->body` queues the exposure |
| `optIn()` / `optOut()` / `isOptedIn()` / `hasOptedOut()` | — | — |
| `flush()` / `close()` | `array{sent, failed}` | — |
| `setConfig($patch)` / `config()` / `buffered()` | — | — |

A caller mistake (bad name, missing identifier, closed client) throws.
`track`, `trackBatch`, `identify` and `group` return `bool` — accepted (queued in batch
mode, answered 2xx in direct mode) or not — and never throw for a delivery problem;
those reach `onDeliveryFailure` (see the delivery policy below).
A flag read never throws, except on a closed client: a bad key, an unanswerable context
and a service problem all return `$default` (S11), a failed call reaches the `onFlagError`
option as a `FlagError`, and `variationDetail()` says why: the server's `reason`
(`targeted`, `not_targeted`, `not_in_rollout`, `off`, `killed`, ...), `variationId`,
`valueType`, `rule` and `variant`, or `reason: 'error'` with an `errorCode` of
`FLAG_NOT_FOUND`, `TYPE_MISMATCH`, `TARGETING_KEY_MISSING` or `GENERAL`. Flag reads and
`choose()` time out after `flagTimeout` (seconds, default 2), not `timeout`.
`FlagsClient` is the same flag surface without the tracking client.

**Flags and exposure.** A flag read is one `POST /v1/choose`, sent with `exposure: false`; the
value comes from the `flags` map of the answer, so a read always asks the server (there is no
stream and no fresh cache). When a read fails (timeout, network, 5xx, 429, unreadable answer)
the last answer for that key and person is served for up to 24 h with `reason: 'cached'`, at
most 10,000 entries per client. The exposure is recorded when your code reads the value: a
flag read queues one, `allFlags()` queues one per key you read from the map, and reading
`$choice->body` queues one for that choice. Queued exposures go out as batched
`POST /v1/expose` (at most 100 per request, one visitor per request) from `flush()`,
`close()`, the next `allFlags()` and a shutdown hook that under PHP-FPM calls
`fastcgi_finish_request()` first, so the response is not held. `$disableExposure` records
nothing. A choice always carries its `body`, an empty string included.
`choose()` returns `[]` on a service problem (a 401/403 also reaches `onFlagError` with kind `auth`) and throws `IntemptConfigException` for a bad
context or name. `consent->grant` and
`consent->revoke` are always sent at once, batch mode or not, and return `true` only when
the server answered 2xx; a failure returns `false`, is logged at error level and reaches
`onDeliveryFailure` once. `recommend()` throws
`IntemptApiException` on failure.

## Identifiers

`userId` and `accountId` on tracking calls; flag, choose and consent calls also take a
`profileId`. The source is never sent: the gateway resolves it from the token.

`masterId` is deliberately absent: it is assigned after identity resolution and cannot be
read from a server.

## Batching, and the PHP caveat

**Leave batching off under PHP-FPM.** A typical FPM process handles one request and
dies, so an in-memory buffer has nowhere to live and `flush()` has nothing useful to
do. Turn it on only in a long-running process — a worker, a queue consumer, Swoole,
RoadRunner:

```php
use Intempt\BatchOptions;

$intempt = new Intempt([
    // …
    'batch' => new BatchOptions(size: 50, flushMs: 5_000, maxQueue: 10_000),
]);
```

`close()` drains for at most 30 seconds, then logs and reports (`dropped`) the events
it gave up on. `flush()` is **not** bounded.

**While the server is unreachable.** PHP has no timer, so `flushMs` is the wait after a
batch that never reached the server: for that long, reaching `size` sends nothing, so a
dead host is not hit on every `track()`. The first `track()` that reaches `size` after the
wait makes the next attempt; an explicit `flush()`, `close()` or the exit hook (`flushOnExit`)
tries at once. The kept batch is reported once, as `transport`. Meanwhile `maxQueue` bounds
memory: when it is reached the **oldest** waiting event is dropped and reported `dropped`,
and the new event is queued (`track()` returns `true`).

### Delivery policy

| outcome | behaviour |
| ------- | --------- |
| 2xx | sent |
| 503, 429 | resend **once** after `Retry-After`, clamped to 1–60 s (1 s when absent); a wait past 5 s drops instead of sleeping, because the wait would run inside your request |
| any other status (400, 401–404, 408, 413, 500, 502, 504…) | drop, report |
| timeout after the request was written | drop, report — it may have landed, so a resend could duplicate |
| server never reached (DNS, refused, connect timeout) | batch mode: keep the batch for the next attempt (above); direct mode and consent: drop, report |

"Report" means a log line plus `onDeliveryFailure`, which hears each batch's final
outcome once (`DeliveryFailure`: `kind` transport/terminal/dropped, `status`,
`eventCount`, `eventIds`, `retryAfter` seconds, `terminal`). Nothing is thrown for a
delivery problem, in either mode (INT-7436, INT-7444).

## Credentials

The SDK accepts one credential, the 24-character source token (lowercase letters and
digits, no dots). It is held outside the object graph and is redacted in `print_r`,
`var_dump`, `var_export`, `json_encode` and `__toString`. Org, project, API-key and
long-token initialisation were removed in 5.0.0, and passing `org`, `project`, `apiKey`,
`sourceId` or `flagStream` throws.

**Set `zend.exception_ignore_args=1` in production.** PHP copies call arguments into
every stack trace, so your own `new Intempt('…')` frame carries the token into every
later exception, including `getTraceAsString()`. No SDK can fix that from the inside.

## Timestamps

`timestamp` accepts a `DateTimeInterface` or epoch milliseconds. It **is** a backfill
mechanism between 2010 and 2040; below that the request is rejected, and **above 2040
the server silently replaces your value with its own clock**. Sending seconds where
milliseconds were meant lands in that upper band and looks like it just happened.

## Not in this SDK

Console and configuration operations belong to the CLI and MCP server. Experiments and
personalizations resolve a web experience against a page, and a server has no page.

## License

Apache 2.0. Contains code derived from
[mixpanel-php](https://github.com/mixpanel/mixpanel-php), also Apache 2.0; see
[NOTICE](./NOTICE) for what was taken and what was changed.
