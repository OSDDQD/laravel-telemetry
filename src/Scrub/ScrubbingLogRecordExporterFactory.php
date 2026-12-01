<?php

declare(strict_types=1);

namespace Osddqd\LaravelTelemetry\Scrub;

use OpenTelemetry\Contrib\Otlp\LogsExporterFactory;
use OpenTelemetry\SDK\Logs\LogRecordExporterFactoryInterface;
use OpenTelemetry\SDK\Logs\LogRecordExporterInterface;
use Osddqd\LaravelTelemetry\Registrar\ScrubbingExportersRegistrar;

/**
 * What `OTEL_LOGS_EXPORTER=otlp` builds with the scrubbing registrar: the SDK's own OTLP logs exporter behind
 * {@see ScrubbingLogRecordExporter}. {@see ScrubbingExportersRegistrar} registers it.
 */
final class ScrubbingLogRecordExporterFactory implements LogRecordExporterFactoryInterface
{
    public function __construct(private readonly ?LogRecordExporterFactoryInterface $inner = null) {}

    public function create(): LogRecordExporterInterface
    {
        return new ScrubbingLogRecordExporter(($this->inner ?? new LogsExporterFactory)->create());
    }
}
