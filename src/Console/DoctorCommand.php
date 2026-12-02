<?php

declare(strict_types=1);

namespace Osddqd\LaravelTelemetry\Console;

use Composer\InstalledVersions;
use Illuminate\Console\Command;
use OpenTelemetry\SDK\Common\Configuration\Configuration;
use OpenTelemetry\SDK\Common\Configuration\Defaults;
use OpenTelemetry\SDK\Common\Configuration\Variables;
use OpenTelemetry\SDK\Registry;
use OpenTelemetry\SDK\Sdk;
use Osddqd\LaravelTelemetry\Propagation\SampleUnsampledRemoteParent;
use Osddqd\LaravelTelemetry\Resource\ServiceVersionDetector;
use Osddqd\LaravelTelemetry\Scrub\ScrubbingLogRecordExporterFactory;
use Osddqd\LaravelTelemetry\Scrub\ScrubbingSpanExporterFactory;
use Osddqd\LaravelTelemetry\Support\Env;
use Osddqd\LaravelTelemetry\Transport\ExportDrops;
use Osddqd\LaravelTelemetry\Transport\FailFastTransportFactory;
use Throwable;

/**
 * `php artisan telemetry:doctor`: whether this PHP, with this environment, exports what the package
 * expects. It reads the environment the way the SDK does, so it answers for the process it runs in:
 * run it in the app's container, since the CLI and the web or worker processes can have a different
 * php.ini, and some artisan containers run with the SDK off.
 *
 * A failed check means nothing, or nothing scrubbed, reaches the collector, and the command exits 1.
 * A warning is a setting the package assumes (see the README's recommended environment). The SDK's
 * own variables are read through the SDK's resolver, with its defaults.
 *
 * @phpstan-type Row array{0: string, 1: string, 2: string}
 */
final class DoctorCommand extends Command
{
    protected $signature = 'telemetry:doctor';

    protected $description = 'Check that this process exports telemetry the way laravel-telemetry expects';

    private const string OK = 'ok';

    private const string FAIL = 'FAIL';

    private const string WARN = 'warn';

    public function handle(): int
    {
        $endpoint = self::sdk(Variables::OTEL_EXPORTER_OTLP_TRACES_ENDPOINT)
            ?? self::sdk(Variables::OTEL_EXPORTER_OTLP_ENDPOINT)
            ?? Defaults::OTEL_EXPORTER_OTLP_ENDPOINT;
        $lengthLimit = self::sdk(Variables::OTEL_ATTRIBUTE_VALUE_LENGTH_LIMIT);

        $rows = [
            self::row('ext-opentelemetry', extension_loaded('opentelemetry'), 'loaded', 'not loaded: auto-laravel has no hooks'),
            self::row('ext-protobuf', extension_loaded('protobuf'), 'loaded', 'not loaded: the exporters encode in plain PHP'),
            self::row('OTEL_PHP_AUTOLOAD_ENABLED', self::isTrue(self::sdk(Variables::OTEL_PHP_AUTOLOAD_ENABLED)), 'true', 'not true: the SDK does not start'),
            self::row('SDK enabled', ! Sdk::isDisabled(), 'OTEL_SDK_DISABLED is not true', 'OTEL_SDK_DISABLED=true'),
            self::row(
                'FailFastTransportRegistrar',
                self::registered(static fn (): bool => Registry::transportFactory('http') instanceof FailFastTransportFactory),
                'the http transport is the fail-fast one',
                "the http transport is the SDK's: list the registrar in the app's extra.spi",
            ),
            self::row(
                'ScrubbingExportersRegistrar',
                self::registered(static fn (): bool => Registry::spanExporterFactory('otlp') instanceof ScrubbingSpanExporterFactory
                    && Registry::logRecordExporterFactory('otlp') instanceof ScrubbingLogRecordExporterFactory),
                'the otlp exporters scrub',
                "the otlp exporters are the SDK's: list the registrar in the app's extra.spi",
            ),
            self::collector($endpoint),
            self::breaker($endpoint),
            self::row('zend.exception_ignore_args', (bool) filter_var(ini_get('zend.exception_ignore_args'), FILTER_VALIDATE_BOOL), 'On', 'Off: exception traces carry argument values', self::WARN),
            self::row(
                'OTEL_ATTRIBUTE_VALUE_LENGTH_LIMIT',
                $lengthLimit !== null,
                (string) $lengthLimit,
                'not set: long values are sent whole',
                self::WARN,
            ),
            self::row('OTEL_PHP_LARAVEL_LOG_ATTRIBUTES_FLATTEN', self::isTrue(Env::string('OTEL_PHP_LARAVEL_LOG_ATTRIBUTES_FLATTEN')), 'true', "not true: a log's context is one nested attribute", self::WARN),
            self::sampler(),
            self::serviceVersion(),
            self::batchDelay(),
        ];

        $this->table(['Check', 'Result', 'Detail'], $rows);

        $failed = array_filter($rows, static fn (array $row): bool => $row[1] === self::FAIL);

        return $failed === [] ? self::SUCCESS : self::FAILURE;
    }

    /**
     * @return Row
     */
    private static function row(string $name, bool $passed, string $ok, string $notOk, string $level = self::FAIL): array
    {
        return [$name, $passed ? self::OK : $level, $passed ? $ok : $notOk];
    }

    private static function isTrue(?string $value): bool
    {
        return strtolower((string) $value) === 'true';
    }

    /**
     * An SDK variable as the SDK resolves it, unvalidated: a malformed value is shown, not thrown.
     */
    private static function sdk(string $name): ?string
    {
        try {
            $value = Configuration::has($name) ? Configuration::getMixed($name) : null;
        } catch (Throwable) {
            return null;
        }

        return is_scalar($value) ? (string) $value : null;
    }

    /**
     * @param  callable(): bool  $check
     */
    private static function registered(callable $check): bool
    {
        try {
            return $check();
        } catch (Throwable) {
            return false;
        }
    }

    /**
     * A TCP connect to the collector's host and port within the export timeout: what an export needs
     * before it can send anything.
     *
     * @return Row
     */
    private static function collector(string $endpoint): array
    {
        $parts = parse_url($endpoint) ?: [];
        $host = $parts['host'] ?? '';
        $port = $parts['port'] ?? (($parts['scheme'] ?? 'http') === 'https' ? 443 : 80);
        $address = (str_contains($host, ':') && ! str_starts_with($host, '[') ? "[{$host}]" : $host).':'.$port;
        $timeout = self::sdk(Variables::OTEL_EXPORTER_OTLP_TRACES_TIMEOUT) ?? self::sdk(Variables::OTEL_EXPORTER_OTLP_TIMEOUT);
        $timeoutMs = $timeout !== null && preg_match('/^\d+$/', $timeout) === 1 ? (int) $timeout : Defaults::OTEL_EXPORTER_OTLP_TIMEOUT;

        if ($host === '') {
            return ['collector', self::FAIL, "no host in the endpoint {$endpoint}"];
        }

        $socket = @stream_socket_client("tcp://{$address}", $errno, $error, $timeoutMs / 1000);

        if ($socket === false) {
            return ['collector', self::FAIL, "{$address} not reachable within {$timeoutMs} ms: {$error}"];
        }

        fclose($socket);

        return ['collector', self::OK, "{$address} accepts connections"];
    }

    /**
     * @return Row
     */
    private static function breaker(string $endpoint): array
    {
        $marker = FailFastTransportFactory::markerFor($endpoint);
        clearstatcache(true, $marker);
        $openedAt = @filemtime($marker);

        $dropped = self::dropped($endpoint);

        if ($openedAt === false) {
            return ['breaker', self::OK, 'closed'.($dropped === '' ? '' : ", dropped since the container started: {$dropped}")];
        }

        $cooldown = Env::int(FailFastTransportFactory::COOLDOWN_ENV, FailFastTransportFactory::COOLDOWN_SECONDS);

        if ($cooldown === 0) {
            return ['breaker', self::OK, sprintf('off (%s=0), a marker is left from before: %s', FailFastTransportFactory::COOLDOWN_ENV, $marker)];
        }

        $age = time() - $openedAt;
        $state = $age >= 0 && $age < $cooldown ? 'exports are dropped' : 'the cooldown is over, the next export probes the collector';

        return ['breaker', self::WARN, sprintf('opened %d s ago after a failed export (cooldown %d s, %s): %s%s', $age, $cooldown, $state, $marker, $dropped === '' ? '' : "; dropped: {$dropped}")];
    }

    /**
     * What the breaker dropped, as `traces 3 exports (1200 bytes), logs 1 exports (80 bytes)`; empty when nothing.
     */
    private static function dropped(string $endpoint): string
    {
        $parts = [];

        foreach (ExportDrops::totals($endpoint) as $signal => $count) {
            $parts[] = sprintf('%s %d exports (%d bytes)', $signal, $count['batches'], $count['bytes']);
        }

        return implode(', ', $parts);
    }

    /**
     * @return Row
     */
    private static function sampler(): array
    {
        $sampler = self::sdk(Variables::OTEL_TRACES_SAMPLER) ?? Defaults::OTEL_TRACES_SAMPLER;

        if ($sampler === 'parentbased_always_on'
            && self::registered(static fn (): bool => Registry::textMapPropagator('tracecontext') instanceof SampleUnsampledRemoteParent)) {
            return ['OTEL_TRACES_SAMPLER', self::OK, "{$sampler} with ".SampleUnsampledRemoteParent::ENV.': a remote parent that is not sampled is sampled anyway'];
        }

        return str_starts_with($sampler, 'parentbased_')
            ? ['OTEL_TRACES_SAMPLER', self::WARN, "{$sampler}: a client's traceparent with sampled=0 hides its request; on public services set ".SampleUnsampledRemoteParent::ENV.'=true or use always_on']
            : ['OTEL_TRACES_SAMPLER', self::OK, $sampler];
    }

    /**
     * `OTEL_SERVICE_VERSION` only reaches the resource through the `laravel_telemetry` detector: it needs
     * the scrubbing registrar, and an `OTEL_PHP_DETECTORS` that is `all` (the default) or lists it.
     *
     * @return Row
     */
    private static function serviceVersion(): array
    {
        $name = ServiceVersionDetector::ENV;
        $version = Env::string($name);

        if ($version === null) {
            return [$name, self::OK, 'not set: spans carry no service.version (unless OTEL_RESOURCE_ATTRIBUTES has one)'];
        }

        if (! self::registered(static fn (): bool => Registry::resourceDetector(ServiceVersionDetector::NAME) instanceof ServiceVersionDetector)) {
            return [$name, self::WARN, "{$version} is set but never reaches service.version: ScrubbingExportersRegistrar is not active"];
        }

        $detectors = array_map(trim(...), explode(',', strtolower(self::sdk(Variables::OTEL_PHP_DETECTORS) ?? 'all')));

        if (! array_intersect(['all', ServiceVersionDetector::NAME], $detectors)) {
            return [$name, self::WARN, sprintf('%s is set but never reaches service.version: OTEL_PHP_DETECTORS=%s lacks %s, add it', $version, implode(',', $detectors), ServiceVersionDetector::NAME)];
        }

        return [$name, self::OK, "service.version={$version}"];
    }

    /**
     * @return Row
     */
    private static function batchDelay(): array
    {
        $delay = self::sdk(Variables::OTEL_BSP_SCHEDULE_DELAY);

        if ($delay === null && InstalledVersions::isInstalled('laravel/octane')) {
            return ['OTEL_BSP_SCHEDULE_DELAY', self::WARN, 'the default 5000 ms under Octane: a request that ends past it exports inline; FlushTelemetry sends each request anyway'];
        }

        return ['OTEL_BSP_SCHEDULE_DELAY', self::OK, $delay ?? 'default (no Octane)'];
    }
}
