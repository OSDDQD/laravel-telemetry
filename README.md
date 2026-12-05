# laravel-telemetry

Production hardening for Laravel apps that export OpenTelemetry through
[`open-telemetry/opentelemetry-auto-laravel`](https://github.com/opentelemetry-php/contrib-auto-laravel)
and the SDK's autoloader. It doesn't instrument anything itself. It changes how the SDK exports what the instrumentation records, and what reaches the collector and Sentry.

| Piece | What it does | How it's switched on |
|---|---|---|
| `FailFastTransportRegistrar` | OTLP/HTTP without retries, behind a breaker: after an export fails on the network, a timeout, a 5xx, a 401, 403 or 404, every export is dropped for `OTEL_EXPORTER_OTLP_FAILURE_COOLDOWN` seconds (default 30, `0` disables it), and one probe at a time, claimed under a lock on the breaker's file, tries again. A 400 or 413 is one bad batch: it leaves the breaker closed. All processes of a container that run as the same user share the state through a file in the temp directory (`otel-export-down-<uid>-<collector hash>`). A marker dated in the future, after the clock was stepped back, counts as expired. It logs (the SDK's diagnostics, stderr by default) one warning when the breaker opens and one info line when a probe closes it, never one per dropped export, and counts what it drops (see [Dropped exports](#dropped-exports)). | `extra.spi` in the app's composer.json |
| `ScrubbingExportersRegistrar` | Wraps the `otlp` span and log exporters. It strips URL credentials (`scheme://user:pass@`, any scheme), query strings (in text too, of a URL of any scheme or a relative one), stack traces, SQL statements, bearer tokens and JWTs, the values MySQL, MariaDB and PostgreSQL quote in errors (duplicate entry, incorrect value, `Key (…)=(…)`), cache keys and secret-named attributes (password, secret, token, API, private and access key, credential, session id, card number, `otp`, `pin`, …), at any depth of a nested value, in a log body too. A Redis `EVAL` or `EVALSHA` keeps only the operation as its `db.query.text`, since a script's arguments can be whole queue payloads; any other Redis command keeps its operation and the shape of its first key, the variable parts as `?` (`HGET cache:user_?:balance`: a part with a digit or `@`, a hex run of 8 or more, anything over 24 characters), so no value, id or e-mail leaves and the collector groups commands by key family. The path segment that holds a secret-named route parameter (`reset/{token}`, `file-{signature}.zip`) is masked in `url.path` and `url.full`, when the path lines up with the route (a trailing slash and the base path of an app in a subdirectory are allowed for). A number under a plural `tokens` (`gen_ai.usage.input_tokens`) is a counter and stays. It drops the lifetime spans of long-running commands, empty-queue `receive` polls, the client spans (Redis, SQL, HTTP) a daemon makes between jobs (in the trace of its lifetime span, once `Queue\RememberDaemonTrace` saw it loop), Redis commands with no parent span and the traces of `TELEMETRY_IGNORED_ROUTES`, and it drops PHP deprecation notices from logs. The same registrar adds `service.version` to the resource from `OTEL_SERVICE_VERSION` and, with `TELEMETRY_SAMPLE_UNSAMPLED_REMOTE_PARENTS=true`, samples the requests of remote parents that are not sampled (see [Environment](#environment)). | `extra.spi` in the app's composer.json |
| `TelemetryServiceProvider` / `FlushTelemetry` | Under Octane, sends each request's spans and logs on `OperationReleased`, once the client is gone. It ends the spans a crashed request left open (status ERROR, `Span left open when the request was released`), so that request's trace is sent whole, and clears their scopes. Octane before 2.24 has no `OperationReleased`: there it does nothing. | Laravel package discovery (no-op without Octane) |
| `Queue\RememberDaemonTrace` | On a daemon's loop (a queue worker's `Looping`, Horizon's `MasterSupervisorLooped` and `SupervisorLooped`), remembers the trace of the process's own `Command …` span, so the scrubbing exporter leaves out what the daemon does between jobs: a worker's pops and restart checks, Horizon's heartbeats and metrics, every second around the clock. A job is a trace of its own and keeps its spans; a job dispatched with no trace context runs in the worker's trace and loses its client spans. | Laravel package discovery |
| `Redis\RecordRedisCommands` | A client span per Redis command. auto-laravel's `RedisCommandWatcher` records Laravel's `CommandExecuted` event, which a connection fires only once `RedisManager::enableEvents()` was called before it was made; this calls it as soon as the manager is built. Connections Horizon makes are covered too; commands sent through `->client()` directly are not. | `TELEMETRY_REDIS_SPANS=true`, wired by `TelemetryServiceProvider` (off while the SDK is disabled) |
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
    "osddqd/laravel-telemetry": "^0.4"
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
| `OTEL_SERVICE_VERSION` | empty | The release the service runs (a git sha or an image tag): becomes the `service.version` resource attribute on every span and log, so traces and errors name the release. Set `SENTRY_RELEASE` to the same value. Empty: no attribute. `service.version=` in `OTEL_RESOURCE_ATTRIBUTES` (which the SDK reads itself) wins over it. Needs `ScrubbingExportersRegistrar`. It works with any `OTEL_PHP_DETECTORS` (the scrubbing exporters fill in a missing `service.version` themselves; listing `laravel_telemetry` is allowed and changes nothing). Metrics are not exported through the scrubbing exporters and keep the SDK's resource. |
| `TELEMETRY_SAMPLE_UNSAMPLED_REMOTE_PARENTS` | `false` | `true` or `1`: a request whose `traceparent` says sampled=0 is traced anyway, in the caller's trace. **Turn it on for public HTTP services**: with the SDK's default `parentbased_always_on` any client can hide its request from traces and span metrics by sending that header. A parent that is local (a span of this process) still decides for its children. It replaces the `tracecontext` propagator with one that sets the sampled flag on a remote parent that lacks it (the sampler itself cannot be swapped), so `OTEL_PROPAGATORS` must include `tracecontext` (the default does), and what the service sends downstream carries sampled=1. Needs `ScrubbingExportersRegistrar`. |
| `TELEMETRY_SECRET_NAMES` | empty | The app's own secret attribute names, as comma-separated fragments (`x-partner-sig,wallet.seed`). A name that contains one, in any case, has its value masked like the built-in names. The fragments are literal text, not patterns. |
| `TELEMETRY_IGNORED_ROUTES` | `/up,/health,/healthz,/ready,/metrics` | Routes whose requests aren't traced, as comma-separated route URIs (`/up,/ready`, leading slash optional, a trailing `*` matches a prefix: `health/*`). Your routes are added to the defaults; `none` in the list drops the defaults (`none` alone ignores no route, `none,/internal/ping` only `/internal/ping`). A server span whose `http.route` matches is dropped with every span of its trace in the same export batch, unless the request failed (status ERROR or a 5xx). Best effort: under Octane and PHP-FPM a batch is one request, but a span of that trace exported in another batch still goes out. |
| `TELEMETRY_PROPAGATE_HOSTS` | empty | Hosts whose `Http::` requests get the trace context, comma-separated: exact (`api.example.com`) or `*.example.com` for any subdomain (not `example.com` itself). Empty: no request gets it. |
| `TELEMETRY_LONG_RUNNING_COMMANDS` | empty | The app's own daemons, as comma-separated artisan names (`orders:daemon,feeds:*`). Their `Command …` spans aren't sent. `octane:*`, `horizon[:*]`, `queue:work`, `queue:listen` and `schedule:work` are always dropped. |
| `TELEMETRY_REDIS_SPANS` | `false` | `true` or `1`: a client span per Redis command (cache, locks, counters, queue pushes), `db.system.name=redis`, with the operation and the shape of the key as `db.query.text`. Costs an event dispatch per command while the SDK is on; Laravel fires none while it is off. Needs the package's provider (package discovery). |

## Scrubbing: one switch

The app's own exports are redacted by `ScrubbingExportersRegistrar`, and only by it: a collector-side filter is a second layer, not a replacement, since what the app sends has already left the process. The switch is one line in the app's `composer.json` (the `extra.spi` block in [Install](#install)), then `composer dump-autoload` (or any `composer install`/`update`). There is no env variable for it, because the SDK reads the registrars from composer's autoloader before the app boots. `php artisan telemetry:doctor` fails while the registrar is not active. Sentry events are scrubbed separately, by the two hooks in `config/sentry.php`.

## Dropped exports

While the breaker is open, exports are dropped. Each drop adds to a counter in a file next to the breaker's marker (`otel-export-down-<uid>-<collector hash>.drops` in the temp directory), shared by all processes of the container and reset when the temp directory is. What is counted are exports, i.e. one batch of spans, logs or metrics each, and the bytes of their uncompressed payload: the transport sees the encoded request, not the items in it.

```php
use Osddqd\LaravelTelemetry\Transport\ExportDrops;

ExportDrops::totals();        // ['traces' => ['batches' => 12, 'bytes' => 48211], 'logs' => [...]]
ExportDrops::breakerOpen();   // bool
ExportDrops::prometheus();    // text exposition, for a /metrics route or a textfile collector
```

`prometheus()` emits the counters `otel_export_dropped_batches_total{signal}` and `otel_export_dropped_bytes_total{signal}` and the gauge `otel_export_breaker_open`. Without an argument the readers look at the collector from `OTEL_EXPORTER_OTLP_ENDPOINT` and the per-signal `OTEL_EXPORTER_OTLP_{TRACES,LOGS,METRICS}_ENDPOINT`; pass an endpoint URL to pick one. Run them in the same container as the exporting process, and as the same user (the marker is per user). `telemetry:doctor` shows the totals in its `breaker` row.

The breaker also writes to the SDK's diagnostics log (stderr unless `OTEL_LOG_LEVEL` or a PSR-3 logger says otherwise): one `warning` when it opens, with the error that opened it, and one `info` when a probe closes it, with the totals so far. Both show at the SDK's default level (`info`); `OTEL_LOG_LEVEL=warning` keeps only the opening.

## Recommended environment

Settings of the SDK, auto-laravel and PHP that this package assumes but doesn't set. They go where the package's own variables go (see above).

| Setting | Value | Why |
|---|---|---|
| `OTEL_EXPORTER_OTLP_TIMEOUT` | short, e.g. `500` when the collector is close | With the breaker, a dead collector then costs one wait per cooldown, not one per request. |
| `OTEL_TRACES_SAMPLER` | `always_on` on public-facing services, or keep the default with `TELEMETRY_SAMPLE_UNSAMPLED_REMOTE_PARENTS=true` | The default `parentbased_always_on` obeys a client's `traceparent`: one sent with sampled=0 hides the request from traces and span metrics. Sample in the collector instead. The flag keeps the parent-based behaviour for local parents and for sampled remote ones. |
| `OTEL_ATTRIBUTE_VALUE_LENGTH_LIMIT` | `4096` | Caps the long values (an SQL text, a serialized payload) that the SDK otherwise sends whole. |
| `OTEL_BSP_SCHEDULE_DELAY`, `OTEL_BSP_MAX_EXPORT_BATCH_SIZE` | `60000`, `2048` | The batch processor exports inline, inside a request or a job, when a batch fills up or a span ends past the delay. What a request or a job recorded is sent when it ends anyway: by `FlushTelemetry` under Octane, at shutdown under FPM, by `Queue\FlushTelemetry` in a queue worker (0.1 had no flush between jobs, so worker containers kept the defaults there). |
| `OTEL_PHP_LARAVEL_LOG_ATTRIBUTES_FLATTEN` | `true` | Without it auto-laravel's log watcher sends a log's whole context as one nested `context` attribute. The scrubbing reaches nested values too, so it doesn't depend on the flag, but flat keys are easier to query. 0.1.0 dropped that nested attribute on export; from 0.1.1 it is sent, scrubbed, with the SDK's dropped-attribute counts intact. |
| `OTEL_RESOURCE_ATTRIBUTES` | standard SDK variable, read as is | Extra resource attributes (`deployment.environment.name=prod`). For the release use `OTEL_SERVICE_VERSION` above. |
| php.ini `zend.exception_ignore_args` | `On` | Keeps argument values (passwords, tokens, models) out of every exception's trace. Check the runtime value with `php -i`: images differ. |

## Upgrading from 0.4 to 0.5

Require `"^0.5"`. Changes on their own:

- A Redis command other than a script keeps its operation and the shape of its first key as `db.query.text` (`ZREM queues:default:reserved`, `GET cache:user_?:balance`): ids, values and the other arguments are gone. Queries that matched the full text see the new one.
- The client spans a daemon makes between jobs (in the trace of its `Command …` span) and Redis commands with no parent span are not sent.

Opt in: `TELEMETRY_REDIS_SPANS=true` for Redis spans.

## Upgrading from 0.3 to 0.4

Require `"^0.4"` (`^0.3` does not reach it). One behaviour changes:

- `TELEMETRY_IGNORED_ROUTES` adds to the default routes (`/up`, `/health`, `/healthz`, `/ready`, `/metrics`) instead of replacing them. If you set it to drop a default (to keep tracing `/metrics`, say), put `none` in the list: `none,/internal/ping` ignores `/internal/ping` only.

`OTEL_SERVICE_VERSION` no longer depends on `OTEL_PHP_DETECTORS`: with a restricted list (`env,sdk`) the scrubbing exporters put the version on spans and logs anyway, and `telemetry:doctor` stops warning about it. An app that already lists `laravel_telemetry` keeps working with no second attribute.

## Upgrading from 0.2 to 0.3

> **On 0.3.x, `OTEL_SERVICE_VERSION` is silently ignored when `OTEL_PHP_DETECTORS` is a list without `all` (for example `env,sdk`)** unless the list includes `laravel_telemetry`. 0.4 does not have that trap; on 0.3 check `service.version` on a real span after the rollout (`php artisan telemetry:doctor` warns).

Require `"^0.3"` (`^0.2` does not reach it). Two things change on their own:

- Requests to `/up`, `/health`, `/healthz`, `/ready` and `/metrics` are no longer traced (unless they fail). Set `TELEMETRY_IGNORED_ROUTES` to your own list, or `none`, to change that.
- The breaker logs its state changes and counts its drops.

Opt in: `OTEL_SERVICE_VERSION`, `TELEMETRY_SAMPLE_UNSAMPLED_REMOTE_PARENTS=true` on public services, and `ExportDrops` for the counters. Both new variables need `ScrubbingExportersRegistrar` to be listed.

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
