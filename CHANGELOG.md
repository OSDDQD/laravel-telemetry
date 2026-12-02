# Changelog

## 0.4.0 - 2026-12-02

### Changed

- **`TELEMETRY_IGNORED_ROUTES` adds to the default routes** (`/up,/health,/healthz,/ready,/metrics`) instead of replacing them. To drop the defaults, put `none` in the list: `none` alone ignores no route, `none,/internal/ping` ignores only `/internal/ping`. This is why the release is 0.4: an app that set the variable to drop one of the defaults must now say `none`.
- `OTEL_SERVICE_VERSION` reaches `service.version` whatever `OTEL_PHP_DETECTORS` lists. The scrubbing exporters fill in a missing `service.version` on the resource of every span and log they send (`Resource\ServiceVersionBackfill`), so an app with `OTEL_PHP_DETECTORS=env,sdk` no longer loses the version without a sign. A `service.version` already on the resource (the `laravel_telemetry` detector, `OTEL_RESOURCE_ATTRIBUTES`) is kept, so existing configs that list `laravel_telemetry` get no second attribute. Metrics keep the SDK's resource.
- `telemetry:doctor` no longer warns about an `OTEL_PHP_DETECTORS` list without `laravel_telemetry`; it still warns when the scrubbing registrar is not active.

## 0.3.1 - 2026-12-02

### Changed

- `telemetry:doctor` warns when `OTEL_SERVICE_VERSION` is set but cannot reach `service.version`: the scrubbing registrar is not active, or `OTEL_PHP_DETECTORS` is a list without `all` and without `laravel_telemetry`. The README says so prominently.

## 0.3.0 - 2026-12-02

### Added

- `OTEL_SERVICE_VERSION` sets the `service.version` resource attribute (`ServiceVersionDetector`, registered by `ScrubbingExportersRegistrar`). `service.version` in `OTEL_RESOURCE_ATTRIBUTES` still wins.
- `TELEMETRY_SAMPLE_UNSAMPLED_REMOTE_PARENTS=true` traces requests whose remote `traceparent` says sampled=0, keeping parent-based decisions for local parents (`Propagation\SampleUnsampledRemoteParent`). Off by default; public HTTP services should turn it on.
- The fail-fast breaker logs one warning when it opens and one info line when it closes, and counts the exports it drops per signal. `Transport\ExportDrops::totals()`, `breakerOpen()` and `prometheus()` read the counters; `telemetry:doctor` shows them.
- `Support\Env::bool()` (internal).

### Changed

- `TELEMETRY_IGNORED_ROUTES` defaults to `/up,/health,/healthz,/ready,/metrics` instead of nothing. Setting it replaces the list; `none` ignores no route.
- `telemetry:doctor` accepts `parentbased_always_on` together with `TELEMETRY_SAMPLE_UNSAMPLED_REMOTE_PARENTS`.
- README: a section on switching scrubbing on, and on the drop counters.

## 0.2.1 and earlier

See the git history and the upgrade notes in the README.
