<?php

declare(strict_types=1);

namespace Osddqd\LaravelTelemetry\Scrub;

use OpenTelemetry\API\Trace\SpanKind;
use OpenTelemetry\API\Trace\StatusCode;
use OpenTelemetry\SDK\Common\Future\CancellationInterface;
use OpenTelemetry\SDK\Common\Future\CompletedFuture;
use OpenTelemetry\SDK\Common\Future\FutureInterface;
use OpenTelemetry\SDK\Trace\SpanDataInterface;
use OpenTelemetry\SDK\Trace\SpanExporterInterface;
use Osddqd\LaravelTelemetry\Resource\ServiceVersionBackfill;
use Osddqd\LaravelTelemetry\Support\Env;

/**
 * The OTLP span exporter behind two filters: {@see Scrub} on everything that leaves, and the spans
 * that would only be noise or one giant bar are not sent.
 *
 * - `Command octane:*`, `Command horizon[:*]`, `Command queue:work|listen` and `Command schedule:work`
 *   are the commands of processes that run until a release or `--max-time` stops them. auto-laravel
 *   opens the span when the command starts and ends it when the process exits, so it would arrive as
 *   one span as long as the process lived, in every p95 of commands. An app adds its own daemons as
 *   artisan names in `TELEMETRY_LONG_RUNNING_COMMANDS` (comma-separated, a trailing `*` matches a prefix).
 * - `receive <queue>` is a worker's poll of an empty queue, one every `block_for` seconds around the
 *   clock; the job itself is the `process <queue>` span. Dropping them here also saves the export
 *   (a flush with nothing to send makes no request).
 * - The requests to `/up`, `/health`, `/healthz`, `/ready` and `/metrics`, and to the routes in
 *   `TELEMETRY_IGNORED_ROUTES` on top of them (a trailing `*` matches a prefix; `none` in the list drops
 *   the defaults): a server span with a matching `http.route` goes with every span of its
 *   trace in the same batch, unless the request failed (status ERROR or a 5xx). Best effort: the
 *   batch is one request under Octane and PHP-FPM, but a span of the trace in another batch is sent.
 */
final class ScrubbingSpanExporter implements SpanExporterInterface
{
    public const string LONG_RUNNING_COMMANDS_ENV = 'TELEMETRY_LONG_RUNNING_COMMANDS';

    public const string IGNORED_ROUTES_ENV = 'TELEMETRY_IGNORED_ROUTES';

    /**
     * @var list<string>
     */
    private const array LONG_RUNNING_COMMANDS = ['octane:*', 'horizon', 'horizon:*', 'queue:work', 'queue:listen', 'schedule:work'];

    /**
     * @var list<string>
     */
    private const array DEFAULT_IGNORED_ROUTES = ['up', 'health', 'healthz', 'ready', 'metrics'];

    private readonly string $longRunningCommands;

    /**
     * Null when no route is ignored.
     */
    private readonly ?string $ignoredRoutes;

    private readonly ServiceVersionBackfill $serviceVersion;

    /**
     * @param  list<string>|null  $longRunningCommands  artisan names; null reads them from the env
     * @param  list<string>|null  $ignoredRoutes  route URIs, leading slash optional; null reads them from the env (or the defaults)
     */
    public function __construct(private readonly SpanExporterInterface $inner, ?array $longRunningCommands = null, ?array $ignoredRoutes = null)
    {
        $this->serviceVersion = ServiceVersionBackfill::fromEnv();
        $this->longRunningCommands = '/^Command '.self::alternatives([
            ...self::LONG_RUNNING_COMMANDS,
            ...($longRunningCommands ?? Env::list(self::LONG_RUNNING_COMMANDS_ENV)),
        ]).'$/';

        $routes = array_map(static fn (string $route): string => ltrim($route, '/'), $ignoredRoutes ?? self::ignoredRoutesFromEnv());
        $this->ignoredRoutes = $routes === [] ? null : '/^'.self::alternatives($routes).'$/';
    }

    /**
     * The defaults plus the env's routes. `none` in the list drops the defaults: alone it ignores no route,
     * and `none,/up` ignores only `/up`.
     *
     * @return list<string>
     */
    private static function ignoredRoutesFromEnv(): array
    {
        $routes = Env::list(self::IGNORED_ROUTES_ENV);

        if (in_array('none', $routes, true)) {
            return array_values(array_diff($routes, ['none']));
        }

        return array_values(array_unique([...self::DEFAULT_IGNORED_ROUTES, ...array_map(static fn (string $route): string => ltrim($route, '/'), $routes)]));
    }

    /**
     * @param  iterable<SpanDataInterface>  $batch
     * @return FutureInterface<bool>
     */
    public function export(iterable $batch, ?CancellationInterface $cancellation = null): FutureInterface
    {
        $batch = is_array($batch) ? $batch : iterator_to_array($batch, false);
        $ignoredTraces = $this->ignoredTraces($batch);
        $kept = [];

        foreach ($batch as $span) {
            if (! isset($ignoredTraces[$span->getTraceId()]) && ! $this->isNoise($span)) {
                $kept[] = new ScrubbedSpanData($span, $this->serviceVersion);
            }
        }

        if ($kept === []) {
            return new CompletedFuture(true);
        }

        return $this->inner->export($kept, $cancellation);
    }

    public function shutdown(?CancellationInterface $cancellation = null): bool
    {
        return $this->inner->shutdown($cancellation);
    }

    public function forceFlush(?CancellationInterface $cancellation = null): bool
    {
        return $this->inner->forceFlush($cancellation);
    }

    private function isNoise(SpanDataInterface $span): bool
    {
        $name = $span->getName();

        return preg_match($this->longRunningCommands, $name) === 1
            || ($span->getKind() === SpanKind::KIND_CONSUMER && str_starts_with($name, 'receive '));
    }

    /**
     * The trace ids of the requests to an ignored route that did not fail.
     *
     * @param  array<SpanDataInterface>  $batch
     * @return array<string, true>
     */
    private function ignoredTraces(array $batch): array
    {
        if ($this->ignoredRoutes === null) {
            return [];
        }

        $traces = [];

        foreach ($batch as $span) {
            if ($span->getKind() !== SpanKind::KIND_SERVER) {
                continue;
            }

            $attributes = $span->getAttributes();
            $route = $attributes->get('http.route');
            $status = $attributes->get('http.response.status_code');

            if (is_string($route)
                && preg_match($this->ignoredRoutes, ltrim($route, '/')) === 1
                && $span->getStatus()->getCode() !== StatusCode::STATUS_ERROR
                && ! (is_int($status) && $status >= 500)) {
                $traces[$span->getTraceId()] = true;
            }
        }

        return $traces;
    }

    /**
     * A regex group of names, where a trailing `*` matches a prefix.
     *
     * @param  list<string>  $names
     */
    private static function alternatives(array $names): string
    {
        $alternatives = array_map(
            static fn (string $name): string => str_ends_with($name, '*')
                ? preg_quote(substr($name, 0, -1), '/').'.+'
                : preg_quote($name, '/'),
            array_values(array_unique($names)),
        );

        return '('.implode('|', $alternatives).')';
    }
}
