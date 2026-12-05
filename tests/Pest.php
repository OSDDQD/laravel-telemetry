<?php

declare(strict_types=1);

use OpenTelemetry\API\Behavior\Internal\Logging;
use OpenTelemetry\API\Behavior\Internal\LogWriter\NoopLogWriter;
use OpenTelemetry\API\Common\Time\Clock;
use OpenTelemetry\API\Globals;
use OpenTelemetry\API\Instrumentation\Configurator;
use OpenTelemetry\SDK\Common\Attribute\Attributes;
use OpenTelemetry\SDK\Common\Instrumentation\InstrumentationScopeFactory;
use OpenTelemetry\SDK\Logs\Exporter\InMemoryExporter as InMemoryLogExporter;
use OpenTelemetry\SDK\Logs\LoggerProvider;
use OpenTelemetry\SDK\Logs\Processor\BatchLogRecordProcessor;
use OpenTelemetry\SDK\Registry;
use OpenTelemetry\SDK\Trace\SpanExporter\InMemoryExporter as InMemorySpanExporter;
use OpenTelemetry\SDK\Trace\SpanProcessor\BatchSpanProcessor;
use OpenTelemetry\SDK\Trace\TracerProvider;
use Osddqd\LaravelTelemetry\Queue\RememberDaemonTrace;
use Osddqd\LaravelTelemetry\Support\DaemonTraces;
use Osddqd\LaravelTelemetry\Tests\TestCase;

pest()->extend(TestCase::class)->in(__DIR__);

// The SDK's diagnostics go to stderr: the breaker's state changes must not fill the suite's output.
// A daemon's trace learnt by one test must not drop the spans of the next.
pest()->beforeEach(function () {
    Logging::setLogWriter(new NoopLogWriter);
    DaemonTraces::reset();
    RememberDaemonTrace::reset();
})->in(__DIR__);

/**
 * Runs the callback with the SDK switched on and the global providers replaced by batching ones that
 * go to memory (the batch processors the autoloader builds, with the delay it defaults to), and puts
 * everything back.
 *
 * @param  Closure(InMemorySpanExporter, InMemoryLogExporter): void  $test
 */
function withBatchingSdk(Closure $test): void
{
    $spans = new InMemorySpanExporter;
    $logs = new InMemoryLogExporter;
    $tracerProvider = new TracerProvider(new BatchSpanProcessor($spans, Clock::getDefault()));
    $loggerProvider = new LoggerProvider(
        new BatchLogRecordProcessor($logs, Clock::getDefault()),
        new InstrumentationScopeFactory(Attributes::factory()),
    );

    withEnv(['OTEL_SDK_DISABLED' => 'false'], function () use ($test, $spans, $logs, $tracerProvider, $loggerProvider): void {
        Globals::reset();
        Globals::registerInitializer(fn (Configurator $configurator): Configurator => $configurator
            ->withTracerProvider($tracerProvider)
            ->withLoggerProvider($loggerProvider));

        try {
            $test($spans, $logs);
        } finally {
            Globals::reset();
        }
    });
}

/**
 * The names of the spans an exporter got, in the order it got them.
 *
 * @return list<string>
 */
function spanNames(InMemorySpanExporter $exporter): array
{
    return array_map(fn ($span): string => $span->getName(), $exporter->getSpans());
}

/**
 * Runs the callback and puts the process-wide Registry back as it was, for the tests after it.
 */
function withSavedRegistry(Closure $test): void
{
    $registry = new ReflectionClass(Registry::class);
    $saved = collect(['spanExporterFactories', 'logRecordExporterFactories', 'transportFactories', 'textMapPropagators', 'resourceDetectors', 'registrarsRun', 'registrarsLoaded'])
        ->mapWithKeys(fn (string $property): array => [$property => $registry->getStaticPropertyValue($property)]);

    try {
        $test();
    } finally {
        $saved->each(fn (mixed $value, string $property) => $registry->setStaticPropertyValue($property, $value));
    }
}

/**
 * Runs the callback with these environment variables set (null unsets one), and puts them back.
 *
 * @param  array<string, string|null>  $env
 */
function withEnv(array $env, Closure $test): mixed
{
    $before = [];

    foreach ($env as $name => $value) {
        $before[$name] = getenv($name);
        putenv($value === null ? $name : "{$name}={$value}");
    }

    try {
        return $test();
    } finally {
        foreach ($before as $name => $value) {
            putenv($value === false ? $name : "{$name}={$value}");
        }
    }
}
