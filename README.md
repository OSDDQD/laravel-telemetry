# laravel-telemetry

Production hardening for Laravel apps that export OpenTelemetry through
[`open-telemetry/opentelemetry-auto-laravel`](https://github.com/opentelemetry-php/contrib-auto-laravel)
and the SDK's autoloader. It doesn't instrument anything itself. It changes how the SDK exports what the instrumentation records, and what reaches the collector and Sentry.

| Piece | What it does | How it's switched on |
|---|---|---|
| `FailFastTransportRegistrar` | OTLP/HTTP without retries, behind a breaker: after an export fails on the network, a timeout, a 5xx, a 401, 403 or 404, every export is dropped for `OTEL_EXPORTER_OTLP_FAILURE_COOLDOWN` seconds (default 30, `0` disables it), and one probe at a time, claimed under a lock on the breaker's file, tries again. A 400 or 413 is one bad batch: it leaves the breaker closed. All processes of a container that run as the same user share the state through a file in the temp directory (`otel-export-down-<uid>-<collector hash>`). A marker dated in the future, after the clock was stepped back, counts as expired. | `extra.spi` in the app's composer.json |
| `ScrubbingExportersRegistrar` | Wraps the `otlp` span and log exporters. It strips URL credentials (`scheme://user:pass@`, any scheme), query strings (in text too, of a URL of any scheme or a relative one), stack traces, SQL statements, bearer tokens and JWTs, the values MySQL, MariaDB and PostgreSQL quote in errors (duplicate entry, incorrect value, `Key (…)=(…)`), cache keys and secret-named attributes (password, secret, token, API, private and access key, credential, session id, card number, `otp`, `pin`, …), at any depth of a nested value, in a log body too. A Redis `EVAL` or `EVALSHA` keeps only the operation as its `db.query.text`, since a script's arguments can be whole queue payloads, and a `ZREM`, `SREM` or `LREM` keeps its operation and key (the queue deletes a finished job by its payload). The path segment that holds a secret-named route parameter (`reset/{token}`, `file-{signature}.zip`) is masked in `url.path` and `url.full`, when the path lines up with the route (a trailing slash and the base path of an app in a subdirectory are allowed for). A number under a plural `tokens` (`gen_ai.usage.input_tokens`) is a counter and stays. It drops the lifetime spans of long-running commands, empty-queue `receive` polls and the traces of `TELEMETRY_IGNORED_ROUTES`, and it drops PHP deprecation notices from logs. | `extra.spi` in the app's composer.json |
| `TelemetryServiceProvider` / `FlushTelemetry` | Under Octane, sends each request's spans and logs on `OperationReleased`, once the client is gone. It ends the spans a crashed request left open (status ERROR, `Span left open when the request was released`), so that request's trace is sent whole, and clears their scopes. Octane before 2.24 has no `OperationReleased`: there it does nothing. | Laravel package discovery (no-op without Octane) |
| `Queue\FlushTelemetry` | In a queue worker (`queue:work`, Horizon), sends the spans and logs a job recorded on `Looping`, before the worker takes the next job, and on `WorkerStopping`. It leaves the worker's own command span open. | Laravel package discovery |
| `Http\PropagateTraceContext` | Adds the trace context headers (`traceparent`) to `Http::` requests to the hosts in `TELEMETRY_PROPAGATE_HOSTS`, so the app's own services join the caller's trace. auto-laravel propagates into queue payloads and responses only. It covers Laravel's HTTP client, not Guzzle or curl used directly. auto-laravel doesn't make its client span current, so the downstream server span is a sibling of that client span. | `TELEMETRY_PROPAGATE_HOSTS`, wired by `TelemetryServiceProvider` (off while the SDK is disabled) |
| `php artisan telemetry:doctor` | Checks the process it runs in and prints a table: the `opentelemetry` and `protobuf` extensions, `OTEL_PHP_AUTOLOAD_ENABLED`, the SDK not disabled, both registrars active and the collector reachable (a TCP connect to the endpoint's host and port within the OTLP timeout). It exits 1 when one of these fails. It warns about an open breaker (with its age) and about the [recommended settings](#recommended-environment) that are missing. Run it in the app's container, the way the app runs: the CLI's php.ini can differ from the web's or the worker's, and some artisan containers run with the SDK disabled. | Laravel package discovery |
| `Sentry\AttachTraceId` | Sentry `before_send`: tags the event with the current `trace_id` and `span_id`, writes the event id onto that span (`sentry.event_id`), and drops the request's query string and URL credentials. | `config/sentry.php` |
| `Sentry\ScrubSentryEvent` | Does the same as `AttachTraceId`, plus drops the request's headers, cookies and body and the local variables of every stack frame, and scrubs exception and breadcrumb texts, message parameters, extra data and contexts. | `config/sentry.php` |

## Install

The package is not on Packagist:

```json
"repositories": [
    { "type": "vcs", "url": "https://github.com/OSDDQD/laravel-telemetry.git" }
],
"require": {
    "osddqd/laravel-telemetry": "^0.2"
}
```

It brings the OpenTelemetry pieces it works with: `open-telemetry/sdk`, `open-telemetry/exporter-otlp` and `open-telemetry/opentelemetry-auto-laravel`. The app doesn't have to require them itself. The `opentelemetry` PHP extension, which auto-laravel's hooks run on, is not a composer package: install it in the image (`pecl install opentelemetry`), and `protobuf` with it for faster OTLP encoding.

Opt in to the registrars. The SDK runs them from composer's autoloader, before Laravel boots, through the
[`tbachert/spi`](https://github.com/Nevay/spi) plugin:

```json
"extra": {
    "spi": {
        "OpenTelemetry\\SDK\\RegistrarInterface": [
            "Osddqd\\LaravelTelemetry\\Registrar\\FailFastTransportRegistrar",
            "Osddqd\\LaravelTelemetry\\Registrar\\ScrubbingExportersRegistrar"
        ]
    }
},
"config": {
    "allow-plugins": { "tbachert/spi": true }
}
```

Sentry hooks, in `config/sentry.php` (array callables survive `config:cache`):

```php
'before_send' => [\Osddqd\LaravelTelemetry\Sentry\ScrubSentryEvent::class, 'handle'],
'before_breadcrumb' => [\Osddqd\LaravelTelemetry\Sentry\ScrubSentryEvent::class, 'breadcrumb'],
```

## Environment

The package reads its variables the way the SDK reads `OTEL_*`: the process environment, then `$_SERVER`, then php.ini (`TELEMETRY_LONG_RUNNING_COMMANDS = "orders:daemon"` in an ini file works too). The app's `.env` is not one of them: the registrars and the exporters they build run from composer's autoloader, before Laravel loads `.env`. Set every `OTEL_*` and `TELEMETRY_*` variable in the real environment of the process (compose `environment:`, the container's env) or in php.ini.

| Variable | Default | Meaning |
|---|---|---|
| `OTEL_EXPORTER_OTLP_FAILURE_COOLDOWN` | `30` | Seconds to drop exports after a failed one; `0` turns the breaker off. |
| `TELEMETRY_SECRET_NAMES` | empty | The app's own secret attribute names, as comma-separated fragments (`x-partner-sig,wallet.seed`). A name that contains one, in any case, has its value masked like the built-in names. The fragments are literal text, not patterns. |
| `TELEMETRY_IGNORED_ROUTES` | empty | Routes whose requests aren't traced, as comma-separated route URIs (`/up,/ready`, leading slash optional, a trailing `*` matches a prefix: `health/*`). A server span whose `http.route` matches is dropped with every span of its trace in the same export batch, unless the request failed (status ERROR or a 5xx). Best effort: under Octane and PHP-FPM a batch is one request, but a span of that trace exported in another batch still goes out. |
| `TELEMETRY_PROPAGATE_HOSTS` | empty | Hosts whose `Http::` requests get the trace context, comma-separated: exact (`api.example.com`) or `*.example.com` for any subdomain (not `example.com` itself). Empty: no request gets it. |
| `TELEMETRY_LONG_RUNNING_COMMANDS` | empty | The app's own daemons, as comma-separated artisan names (`orders:daemon,feeds:*`). Their `Command …` spans aren't sent. `octane:*`, `horizon[:*]`, `queue:work`, `queue:listen` and `schedule:work` are always dropped. |

## Recommended environment

Settings of the SDK, auto-laravel and PHP that this package assumes but doesn't set. They go where the package's own variables go (see above).

| Setting | Value | Why |
|---|---|---|
| `OTEL_EXPORTER_OTLP_TIMEOUT` | short, e.g. `500` when the collector is close | With the breaker, a dead collector then costs one wait per cooldown, not one per request. |
| `OTEL_TRACES_SAMPLER` | `always_on` on public-facing services | The default `parentbased_always_on` obeys a client's `traceparent`: one sent with sampled=0 hides the request from traces and span metrics. Sample in the collector instead. |
| `OTEL_ATTRIBUTE_VALUE_LENGTH_LIMIT` | `4096` | Caps the long values (an SQL text, a serialized payload) that the SDK otherwise sends whole. |
| `OTEL_BSP_SCHEDULE_DELAY`, `OTEL_BSP_MAX_EXPORT_BATCH_SIZE` | `60000`, `2048` | The batch processor exports inline, inside a request or a job, when a batch fills up or a span ends past the delay. What a request or a job recorded is sent when it ends anyway: by `FlushTelemetry` under Octane, at shutdown under FPM, by `Queue\FlushTelemetry` in a queue worker (0.1 had no flush between jobs, so worker containers kept the defaults there). |
| `OTEL_PHP_LARAVEL_LOG_ATTRIBUTES_FLATTEN` | `true` | Without it auto-laravel's log watcher sends a log's whole context as one nested `context` attribute. The scrubbing reaches nested values too, so it doesn't depend on the flag, but flat keys are easier to query. 0.1.0 dropped that nested attribute on export; from 0.1.1 it is sent, scrubbed, with the SDK's dropped-attribute counts intact. |
| `OTEL_RESOURCE_ATTRIBUTES` | `service.version=<release id>` | When the deploy has a release id to pass: traces and errors then name the release. |
| php.ini `zend.exception_ignore_args` | `On` | Keeps argument values (passwords, tokens, models) out of every exception's trace. Check the runtime value with `php -i`: images differ. |

## Upgrading from 0.1 to 0.2

Require `"^0.2"`. Nothing has to be configured; these change on their own:

- Queue workers send what each job recorded before the next one (`Queue\FlushTelemetry`), so worker containers can take the recommended `OTEL_BSP_SCHEDULE_DELAY` and `OTEL_BSP_MAX_EXPORT_BATCH_SIZE` too.
- A path segment that holds a secret-named route parameter reads `<redacted>` in `url.path` and `url.full`, a Redis `EVAL` or `EVALSHA` keeps only its operation as `db.query.text`, and a `ZREM`, `SREM` or `LREM` its operation and key. Queries and dashboards that match those values see the new ones.
- Sentry events carry a `span_id` tag next to `trace_id`, and the span gets the event id (`sentry.event_id`). `ScrubSentryEvent` also drops the local variables of stack frames and scrubs message parameters, extra data and contexts.
- `php artisan telemetry:doctor` is new: run it in the app's container after the upgrade.
- The package requires `open-telemetry/sdk`, `open-telemetry/exporter-otlp` and `open-telemetry/opentelemetry-auto-laravel` itself. The app's own requires of them can go, unless it pins their versions on purpose.

Opt in where it fits: `TELEMETRY_SECRET_NAMES` for the app's own secret attribute names, `TELEMETRY_IGNORED_ROUTES` for health checks, `TELEMETRY_PROPAGATE_HOSTS` for the app's own services called through `Http::`.

## Development

There's no PHP on the host? Run it in a container:

```sh
docker run --rm --entrypoint '' -v $PWD:/app -w /app base/php8.5 composer install
docker run --rm --entrypoint '' -v $PWD:/app -w /app base/php8.5 vendor/bin/pest
docker run --rm --entrypoint '' -v $PWD:/app -w /app base/php8.5 vendor/bin/pint --test
```

Releases are git tags (`v0.1.0`); consumers pin `^0.x`.
