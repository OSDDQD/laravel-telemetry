<?php

declare(strict_types=1);

use Osddqd\LaravelTelemetry\Support\Env;
use Symfony\Component\Process\Process;

it('reads the process environment first and $_SERVER after it, as the SDK does', function () {
    putenv('TELEMETRY_ENV_TEST=from-env');
    $_SERVER['TELEMETRY_ENV_TEST'] = 'from-server';

    try {
        $both = Env::string('TELEMETRY_ENV_TEST');
        putenv('TELEMETRY_ENV_TEST');
        $serverOnly = Env::string('TELEMETRY_ENV_TEST');
    } finally {
        putenv('TELEMETRY_ENV_TEST');
        unset($_SERVER['TELEMETRY_ENV_TEST']);
    }

    expect($both)->toBe('from-env')
        ->and($serverOnly)->toBe('from-server');
});

it('falls back to php.ini, where the SDK also looks', function () {
    // php.ini is read at startup, so only a fresh PHP process can have one.
    $code = 'require $argv[1]; echo json_encode(['
        .'Osddqd\LaravelTelemetry\Support\Env::int("OTEL_EXPORTER_OTLP_FAILURE_COOLDOWN", 30), '
        .'Osddqd\LaravelTelemetry\Support\Env::list("TELEMETRY_LONG_RUNNING_COMMANDS")]);';
    $process = new Process([
        PHP_BINARY,
        '-d', 'OTEL_EXPORTER_OTLP_FAILURE_COOLDOWN=5',
        '-d', 'TELEMETRY_LONG_RUNNING_COMMANDS[]=orders:daemon',
        '-d', 'TELEMETRY_LONG_RUNNING_COMMANDS[]=feeds:*',
        '-r', $code,
        dirname(__DIR__, 2).'/vendor/autoload.php',
    ], env: ['OTEL_EXPORTER_OTLP_FAILURE_COOLDOWN' => false, 'TELEMETRY_LONG_RUNNING_COMMANDS' => false]);

    $process->mustRun();

    expect(json_decode($process->getOutput(), true))->toBe([5, ['orders:daemon', 'feeds:*']]);
});

it('reads a flag: true and 1 switch it on, anything else leaves it off', function (?string $value, bool $expected) {
    expect(withEnv(['TELEMETRY_ENV_FLAG_TEST' => $value], fn (): bool => Env::bool('TELEMETRY_ENV_FLAG_TEST')))->toBe($expected);
})->with([
    'unset' => [null, false],
    'true' => ['true', true],
    'TRUE' => [' TRUE ', true],
    'one' => ['1', true],
    'false' => ['false', false],
    'zero' => ['0', false],
    'junk' => ['yes please', false],
]);
