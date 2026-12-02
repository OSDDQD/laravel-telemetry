<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Artisan;
use OpenTelemetry\API\Trace\Propagation\TraceContextPropagator;
use OpenTelemetry\SDK\Registry;
use Osddqd\LaravelTelemetry\Registrar\FailFastTransportRegistrar;
use Osddqd\LaravelTelemetry\Registrar\ScrubbingExportersRegistrar;
use Osddqd\LaravelTelemetry\Transport\ExportDrops;
use Osddqd\LaravelTelemetry\Transport\FailFastTransportFactory;

/**
 * Runs the doctor: its exit code, and its rows by check.
 *
 * @return array{0: int, 1: array<string, array{0: string, 1: string}>}
 */
function doctor(): array
{
    $code = Artisan::call('telemetry:doctor');
    $rows = [];

    foreach (explode("\n", Artisan::output()) as $line) {
        if (preg_match('/^\|\s*(.+?)\s*\|\s*(ok|FAIL|warn)\s*\|\s*(.*?)\s*\|$/', $line, $match) === 1) {
            $rows[$match[1]] = [$match[2], $match[3]];
        }
    }

    return [$code, $rows];
}

/**
 * The status of each check, by check.
 *
 * @param  array<string, array{0: string, 1: string}>  $rows
 * @return array<string, string>
 */
function statuses(array $rows): array
{
    return array_map(fn (array $row): string => $row[0], $rows);
}

it('fails and names what is missing while the SDK is off and no registrar is on', function () {
    withEnv(['OTEL_SDK_DISABLED' => 'true', 'OTEL_PHP_AUTOLOAD_ENABLED' => null], function () {
        [$code, $rows] = doctor();

        expect($code)->toBe(1)
            ->and(statuses($rows))->toMatchArray([
                'OTEL_PHP_AUTOLOAD_ENABLED' => 'FAIL',
                'SDK enabled' => 'FAIL',
                'FailFastTransportRegistrar' => 'FAIL',
                'ScrubbingExportersRegistrar' => 'FAIL',
            ]);
    });
});

it('passes the checks the app has met', function () {
    withSavedRegistry(function () {
        (new FailFastTransportRegistrar)->register();
        (new ScrubbingExportersRegistrar)->register();

        withEnv(['OTEL_SDK_DISABLED' => 'false', 'OTEL_PHP_AUTOLOAD_ENABLED' => 'true'], function () {
            expect(statuses(doctor()[1]))->toMatchArray([
                'OTEL_PHP_AUTOLOAD_ENABLED' => 'ok',
                'SDK enabled' => 'ok',
                'FailFastTransportRegistrar' => 'ok',
                'ScrubbingExportersRegistrar' => 'ok',
                'ext-opentelemetry' => extension_loaded('opentelemetry') ? 'ok' : 'FAIL',
                'ext-protobuf' => extension_loaded('protobuf') ? 'ok' : 'FAIL',
            ]);
        });
    });
});

it('connects to the collector to see that it is there', function () {
    $server = stream_socket_server('tcp://127.0.0.1:0');
    $address = (string) stream_socket_get_name($server, false);

    $env = ['OTEL_EXPORTER_OTLP_ENDPOINT' => "http://{$address}", 'OTEL_EXPORTER_OTLP_TRACES_ENDPOINT' => null, 'OTEL_EXPORTER_OTLP_TIMEOUT' => '500'];
    $up = withEnv($env, fn (): array => doctor()[1]['collector']);
    fclose($server);
    $down = withEnv($env, fn (): array => doctor()[1]['collector']);

    expect($up[0])->toBe('ok')
        ->and($up[1])->toContain($address)
        ->and($down[0])->toBe('FAIL')
        ->and($down[1])->toContain($address);
});

it('warns about the settings the package assumes, and is quiet once they are set', function () {
    $assumed = ['zend.exception_ignore_args', 'OTEL_ATTRIBUTE_VALUE_LENGTH_LIMIT', 'OTEL_PHP_LARAVEL_LOG_ATTRIBUTES_FLATTEN', 'OTEL_TRACES_SAMPLER', 'OTEL_BSP_SCHEDULE_DELAY'];
    $ignoreArgs = ini_get('zend.exception_ignore_args');
    $run = fn (): array => array_intersect_key(statuses(doctor()[1]), array_flip($assumed));

    try {
        ini_set('zend.exception_ignore_args', '0');
        $unset = withEnv(array_fill_keys(array_slice($assumed, 1), null), $run);

        ini_set('zend.exception_ignore_args', '1');
        $set = withEnv([
            'OTEL_ATTRIBUTE_VALUE_LENGTH_LIMIT' => '4096',
            'OTEL_PHP_LARAVEL_LOG_ATTRIBUTES_FLATTEN' => 'true',
            'OTEL_TRACES_SAMPLER' => 'always_on',
            'OTEL_BSP_SCHEDULE_DELAY' => '60000',
        ], $run);
    } finally {
        ini_set('zend.exception_ignore_args', (string) $ignoreArgs);
    }

    expect($unset)->toBe(array_fill_keys($assumed, 'warn'))
        ->and($set)->toBe(array_fill_keys($assumed, 'ok'));
});

it('warns while the breaker holds exports back', function () {
    withEnv(['OTEL_EXPORTER_OTLP_ENDPOINT' => 'http://127.0.0.1:9', 'OTEL_EXPORTER_OTLP_TRACES_ENDPOINT' => null, 'OTEL_EXPORTER_OTLP_TIMEOUT' => '100'], function () {
        $marker = FailFastTransportFactory::markerFor('http://127.0.0.1:9');
        touch($marker, time() - 5);

        try {
            $open = doctor()[1]['breaker'];
        } finally {
            unlink($marker);
        }

        expect($open[0])->toBe('warn')
            ->and($open[1])->toContain('5 s ago')
            ->and(doctor()[1]['breaker'][0])->toBe('ok');
    });
});

it('takes parentbased_always_on for fine once remote parents that are not sampled are sampled anyway', function () {
    withSavedRegistry(function () {
        (new ScrubbingExportersRegistrar)->register();

        $row = withEnv(['OTEL_TRACES_SAMPLER' => null, 'TELEMETRY_SAMPLE_UNSAMPLED_REMOTE_PARENTS' => 'true'], function (): array {
            (new ScrubbingExportersRegistrar)->register();

            return doctor()[1]['OTEL_TRACES_SAMPLER'];
        });

        expect($row[0])->toBe('ok')
            ->and($row[1])->toContain('parentbased_always_on')->toContain('TELEMETRY_SAMPLE_UNSAMPLED_REMOTE_PARENTS');
    });
});

it('still warns about parentbased_always_on when the flag is set but the registrar is not on', function () {
    withSavedRegistry(function () {
        Registry::registerTextMapPropagator('tracecontext', TraceContextPropagator::getInstance(), clobber: true);

        $row = withEnv(['OTEL_TRACES_SAMPLER' => null, 'TELEMETRY_SAMPLE_UNSAMPLED_REMOTE_PARENTS' => 'true'], fn (): array => doctor()[1]['OTEL_TRACES_SAMPLER']);

        expect($row[0])->toBe('warn');
    });
});

it('reports what the breaker has dropped, also once it is closed', function () {
    withEnv(['OTEL_EXPORTER_OTLP_ENDPOINT' => 'http://127.0.0.1:9', 'OTEL_EXPORTER_OTLP_TRACES_ENDPOINT' => null, 'OTEL_EXPORTER_OTLP_TIMEOUT' => '100'], function () {
        $marker = FailFastTransportFactory::markerFor('http://127.0.0.1:9');
        ExportDrops::record($marker, 'traces', 100);
        ExportDrops::record($marker, 'traces', 50);

        try {
            $row = doctor()[1]['breaker'];
        } finally {
            @unlink(ExportDrops::fileFor($marker));
        }

        expect($row[0])->toBe('ok')
            ->and($row[1])->toContain('traces 2 exports (150 bytes)');
    });
});

it('warns when OTEL_SERVICE_VERSION cannot reach service.version', function (?string $detectors, bool $registrar, string $level, string $detail) {
    withSavedRegistry(function () use ($detectors, $registrar, $level, $detail) {
        if ($registrar) {
            (new ScrubbingExportersRegistrar)->register();
        }

        $row = withEnv(['OTEL_SERVICE_VERSION' => 'abc123', 'OTEL_PHP_DETECTORS' => $detectors], fn (): array => doctor()[1]['OTEL_SERVICE_VERSION']);

        expect($row[0])->toBe($level)
            ->and($row[1])->toContain($detail);
    });
})->with([
    'default detectors' => [null, true, 'ok', 'service.version=abc123'],
    'all' => ['all', true, 'ok', 'service.version=abc123'],
    'a list with ours' => ['env,sdk,laravel_telemetry', true, 'ok', 'service.version=abc123'],
    'a list without ours' => ['env,sdk', true, 'warn', 'OTEL_PHP_DETECTORS=env,sdk lacks laravel_telemetry'],
]);

it('warns about OTEL_SERVICE_VERSION when the scrubbing registrar is not active', function () {
    withSavedRegistry(function () {
        $reflection = new ReflectionClass(Registry::class);
        $reflection->setStaticPropertyValue('resourceDetectors', []);

        $row = withEnv(['OTEL_SERVICE_VERSION' => 'abc123', 'OTEL_PHP_DETECTORS' => null], fn (): array => doctor()[1]['OTEL_SERVICE_VERSION']);

        expect($row[0])->toBe('warn')
            ->and($row[1])->toContain('ScrubbingExportersRegistrar is not active');
    });
});

it('is fine without OTEL_SERVICE_VERSION', function () {
    expect(withEnv(['OTEL_SERVICE_VERSION' => null], fn (): string => doctor()[1]['OTEL_SERVICE_VERSION'][0]))->toBe('ok');
});
