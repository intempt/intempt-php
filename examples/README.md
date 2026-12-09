# Samples

Two of them. Both are executed by the test suite on every CI run, so neither can
drift from the SDK without turning something red.

| | what it is | start here if |
| --- | --- | --- |
| [`bare/send.php`](bare/send.php) | one client, one of each call, then close | you are evaluating the SDK or checking a credential |
| [`basic/app.php`](basic/app.php) | an HTTP server that instruments itself | you are wiring the SDK into a real service |

## Credentials

Both read the same environment. `INTEMPT_SOURCE_TOKEN` is required; the rest are
optional.

```bash
export INTEMPT_SOURCE_TOKEN=abcdefghjkmnpqrstvwxyz01   # the 24-character token of your source
export INTEMPT_FEED_ID=5292                            # optional, enables recommend
```

The token is the only credential: the gateway resolves organisation, project and
source from it. Init refuses anything else.

Set `zend.exception_ignore_args=1` in production. PHP copies call arguments into
every stack trace, so the `new Intempt(['token' => …])` frame carries the token
into every later exception. No SDK can fix that from the inside.

## bare/send.php

```bash
php examples/bare/send.php
```

Sends its requests and exits: identify, track, group, three commerce calls, a
consent record, the flag and choose reads, and the feed read when `INTEMPT_FEED_ID` is set. Every call sends
one request and returns when the server answers, so the events are in the console
by the time it exits.

Exit codes: `0` sent, `1` the API refused something, `2` bad arguments or missing
environment.

Batching is deliberately off here. Under PHP-FPM a process handles one request
and dies, so an in-memory buffer has nowhere to live — turn batching on only in a
worker, a queue consumer, Swoole or RoadRunner.

## basic/app.php

```bash
php -S 127.0.0.1:8080 examples/basic/app.php

# then, in another shell
curl -X POST localhost:8080/signup   -d 'user=ada@example.com'
curl -X POST localhost:8080/purchase -d 'user=ada@example.com&sku=21&qty=2'
curl        'localhost:8080/recommend?user=ada@example.com'
curl -X POST localhost:8080/forget   -d 'user=ada@example.com'
```

The point is the shape, not the routes: one client per request, an identifier on
every call, and every failure surfaced rather than swallowed.

## Pointing them somewhere else

Both honour `INTEMPT_HOST` and `INTEMPT_SCHEME`, which is how the test suite runs
them against a loopback server. A sample nobody can point elsewhere is a sample
nobody can test, including whoever wrote it.

```bash
INTEMPT_HOST=127.0.0.1:8931 INTEMPT_SCHEME=http php examples/bare/send.php
```
