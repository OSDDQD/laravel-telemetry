<?php

declare(strict_types=1);

use OpenTelemetry\SDK\Logs\LogRecordExporterFactoryInterface;
use OpenTelemetry\SDK\Logs\LogRecordExporterInterface;
use OpenTelemetry\SDK\Registry;
use OpenTelemetry\SDK\Trace\SpanExporter\InMemoryExporter;
use OpenTelemetry\SDK\Trace\SpanExporter\SpanExporterFactoryInterface;
use OpenTelemetry\SDK\Trace\SpanExporterInterface;
use Osddqd\LaravelTelemetry\Registrar\FailFastTransportRegistrar;
use Osddqd\LaravelTelemetry\Registrar\ScrubbingExportersRegistrar;
use Osddqd\LaravelTelemetry\Scrub\ScrubbingLogRecordExporter;
use Osddqd\LaravelTelemetry\Scrub\ScrubbingLogRecordExporterFactory;
use Osddqd\LaravelTelemetry\Scrub\ScrubbingSpanExporter;
use Osddqd\LaravelTelemetry\Scrub\ScrubbingSpanExporterFactory;
use Osddqd\LaravelTelemetry\Transport\FailFastTransportFactory;

/**
 * Runs the callback and puts the process-wide Registry back as it was, for the tests after it.
 */
function withSavedRegistry(Closure $test): void
{
    $registry = new ReflectionClass(Registry::class);
    $saved = collect(['spanExporterFactories', 'logRecordExporterFactories', 'transportFactories', 'registrarsRun', 'registrarsLoaded'])
        ->mapWithKeys(fn (string $property): array => [$property => $registry->getStaticPropertyValue($property)]);

    try {
        $test();
    } finally {
        $saved->each(fn (mixed $value, string $property) => $registry->setStaticPropertyValue($property, $value));
    }
}

it('is opt-in: the package lists no registrar for the SDK to discover', function () {
    $composer = json_decode((string) file_get_contents(__DIR__.'/../../composer.json'), true, flags: JSON_THROW_ON_ERROR);

    expect($composer['extra'])->not->toHaveKey('spi');
});

it('puts the fail-fast transport behind the http transport, and only that', function () {
    withSavedRegistry(function () {
        (new FailFastTransportRegistrar)->register();

        expect(Registry::transportFactory('http/protobuf'))->toBeInstanceOf(FailFastTransportFactory::class)
            ->and(Registry::spanExporterFactory('otlp'))->not->toBeInstanceOf(ScrubbingSpanExporterFactory::class)
            ->and(Registry::logRecordExporterFactory('otlp'))->not->toBeInstanceOf(ScrubbingLogRecordExporterFactory::class);
    });
});

it('puts the scrubbing exporters behind the standard otlp name', function () {
    withSavedRegistry(function () {
        (new ScrubbingExportersRegistrar)->register();

        expect(Registry::spanExporterFactory('otlp'))->toBeInstanceOf(ScrubbingSpanExporterFactory::class)
            ->and(Registry::logRecordExporterFactory('otlp'))->toBeInstanceOf(ScrubbingLogRecordExporterFactory::class);
    });
});

it('wraps what the SDK builds, and builds nothing of its own', function () {
    $inner = new InMemoryExporter;
    $spanFactory = new ScrubbingSpanExporterFactory(new class($inner) implements SpanExporterFactoryInterface
    {
        public function __construct(private readonly SpanExporterInterface $exporter) {}

        public function create(): SpanExporterInterface
        {
            return $this->exporter;
        }
    });
    $logExporter = Mockery::mock(LogRecordExporterInterface::class);
    $logFactory = new ScrubbingLogRecordExporterFactory(new class($logExporter) implements LogRecordExporterFactoryInterface
    {
        public function __construct(private readonly LogRecordExporterInterface $exporter) {}

        public function create(): LogRecordExporterInterface
        {
            return $this->exporter;
        }
    });

    expect($spanFactory->create())->toBeInstanceOf(ScrubbingSpanExporter::class)
        ->and($logFactory->create())->toBeInstanceOf(ScrubbingLogRecordExporter::class);
});
