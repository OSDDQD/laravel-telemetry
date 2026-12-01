<?php

declare(strict_types=1);

namespace Osddqd\LaravelTelemetry\Console;

use Composer\InstalledVersions;
use Illuminate\Console\Command;
use OpenTelemetry\SDK\Registry;
use OpenTelemetry\SDK\Sdk;
use Osddqd\LaravelTelemetry\Scrub\ScrubbingLogRecordExporterFactory;
use Osddqd\LaravelTelemetry\Scrub\ScrubbingSpanExporterFactory;
use Osddqd\LaravelTelemetry\Support\Env;
use Osddqd\LaravelTelemetry\Transport\FailFastTransportFactory;
use Throwable;

/**
 * `php artisan telemetry:doctor`: whether this PHP, with this environment, exports what the package
 * expects. It reads the environment the way the SDK does, so it answers for the process it runs in:
 * run it in the app's container, since the CLI and the web or worker processes can have a different
 * php.ini, and some artisan containers run with the SDK off.
 *
 * A failed check means nothing, or nothing scrubbed, reaches the collector, and the command exits 1.
 * A warning is a setting the package assumes (see the README's recommended environment).
 */
final class DoctorCommand extends Command
{
    protected $signature = 'telemetry:doctor';

    protected $description = 'Check that this process exports telemetry the way laravel-telemetry expects';

    private const string OK = 'ok';

    private const string FAIL = 'FAIL';

    private const string WARN = 'warn';

    private const string DEFAULT_ENDPOINT = 'http://localhost:4318';

    private const int DEFAULT_TIMEOUT_MS = 10000;

    public function handle(): int
    {
        $endpoint = Env::string('OTEL_EXPORTER_OTLP_TRACES_ENDPOINT') ?? Env::string('OTEL_EXPORTER_OTLP_ENDPOINT') ?? self::DEFAULT_ENDPOINT;

        $rows = [
            self::check('ext-opentelemetry', extension_loaded('opentelemetry'), 'loaded', 'not loaded: auto-laravel has no hooks'),
            self::check('ext-protobuf', extension_loaded('protobuf'), 'loaded', 'not loaded: the exporters encode in plain PHP'),
            self::check('OTEL_PHP_AUTOLOAD_ENABLED', self::isTrue('OTEL_PHP_AUTOLOAD_ENABLED'), 'true', 'not true: the SDK does not start'),
            self::check('SDK enabled', ! Sdk::isDisabled(), 'OTEL_SDK_DISABLED is not true', 'OTEL_SDK_DISABLED=true'),
            self::check(
                'FailFastTransportRegistrar',
                self::registered(static fn (): bool => Registry::transportFactory('http') instanceof FailFastTransportFactory),
                'the http transport is the fail-fast one',
                "the http transport is the SDK's: list the registrar in the app's extra.spi",
            ),
            self::check(
                'ScrubbingExportersRegistrar',
                self::registered(static fn (): bool => Registry::spanExporterFactory('otlp') instanceof ScrubbingSpanExporterFactory
                    && Registry::logRecordExporterFactory('otlp') instanceof ScrubbingLogRecordExporterFactory),
                'the otlp exporters scrub',
                "the otlp exporters are the SDK's: list the registrar in the app's extra.spi",
            ),
            self::check(
                'opentelemetry-auto-laravel',
                InstalledVersions::isInstalled('open-telemetry/opentelemetry-auto-laravel'),
                'installed',
                'not installed: nothing instruments the app',
            ),
            self::collector($endpoint),
            self::breaker($endpoint),
            self::warning('zend.exception_ignore_args', (bool) filter_var(ini_get('zend.exception_ignore_args'), FILTER_VALIDATE_BOOL), 'On', 'Off: exception traces carry argument values'),
            self::warning('OTEL_ATTRIBUTE_VALUE_LENGTH_LIMIT', Env::string('OTEL_ATTRIBUTE_VALUE_LENGTH_LIMIT') !== null, (string) Env::string('OTEL_ATTRIBUTE_VALUE_LENGTH_LIMIT'), 'not set: long values are sent whole'),
            self::warning('OTEL_PHP_LARAVEL_LOG_ATTRIBUTES_FLATTEN', self::isTrue('OTEL_PHP_LARAVEL_LOG_ATTRIBUTES_FLATTEN'), 'true', "not true: a log's context is one nested attribute"),
            self::sampler(),
            self::batchDelay(),
        ];

        $this->table(['Check', 'Result', 'Detail'], $rows);

        $failed = array_filter($rows, static fn (array $row): bool => $row[1] === self::FAIL);

        return $failed === [] ? self::SUCCESS : self::FAILURE;
    }

    /**
     * @return array{0: string, 1: string, 2: string}
     */
    private static function check(string $name, bool $passed, string $ok, string $failed): array
    {
        return [$name, $passed ? self::OK : self::FAIL, $passed ? $ok : $failed];
    }

    /**
     * @return array{0: string, 1: string, 2: string}
     */
    private static function warning(string $name, bool $passed, string $ok, string $warning): array
    {
        return [$name, $passed ? self::OK : self::WARN, $passed ? $ok : $warning];
    }

    private static function isTrue(string $name): bool
    {
        return strtolower((string) Env::string($name)) === 'true';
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
     * @return array{0: string, 1: string, 2: string}
     */
    private static function collector(string $endpoint): array
    {
        $parts = parse_url($endpoint) ?: [];
        $host = $parts['host'] ?? '';
        $port = $parts['port'] ?? (($parts['scheme'] ?? 'http') === 'https' ? 443 : 80);
        $address = (str_contains($host, ':') && ! str_starts_with($host, '[') ? "[{$host}]" : $host).':'.$port;
        $timeoutMs = Env::int('OTEL_EXPORTER_OTLP_TRACES_TIMEOUT', Env::int('OTEL_EXPORTER_OTLP_TIMEOUT', self::DEFAULT_TIMEOUT_MS));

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
     * @return array{0: string, 1: string, 2: string}
     */
    private static function breaker(string $endpoint): array
    {
        $marker = FailFastTransportFactory::markerFor($endpoint);
        clearstatcache(true, $marker);
        $openedAt = @filemtime($marker);

        if ($openedAt === false) {
            return ['breaker', self::OK, 'closed'];
        }

        $cooldown = Env::int(FailFastTransportFactory::COOLDOWN_ENV, FailFastTransportFactory::COOLDOWN_SECONDS);

        return ['breaker', self::WARN, sprintf('opened %d s ago after a failed export (cooldown %d s): %s', time() - $openedAt, $cooldown, $marker)];
    }

    /**
     * @return array{0: string, 1: string, 2: string}
     */
    private static function sampler(): array
    {
        $sampler = Env::string('OTEL_TRACES_SAMPLER') ?? 'parentbased_always_on';

        return str_starts_with($sampler, 'parentbased_')
            ? ['OTEL_TRACES_SAMPLER', self::WARN, "{$sampler}: a client's traceparent with sampled=0 hides its request; use always_on on public services"]
            : ['OTEL_TRACES_SAMPLER', self::OK, $sampler];
    }

    /**
     * @return array{0: string, 1: string, 2: string}
     */
    private static function batchDelay(): array
    {
        $delay = Env::string('OTEL_BSP_SCHEDULE_DELAY');

        if ($delay === null && InstalledVersions::isInstalled('laravel/octane')) {
            return ['OTEL_BSP_SCHEDULE_DELAY', self::WARN, 'the default 5000 ms under Octane: a request that ends past it exports inline; FlushTelemetry sends each request anyway'];
        }

        return ['OTEL_BSP_SCHEDULE_DELAY', self::OK, $delay ?? 'default (no Octane)'];
    }
}
