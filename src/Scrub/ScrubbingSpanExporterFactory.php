<?php

declare(strict_types=1);

namespace Osddqd\LaravelTelemetry\Scrub;

use OpenTelemetry\Contrib\Otlp\SpanExporterFactory;
use OpenTelemetry\SDK\Trace\SpanExporter\SpanExporterFactoryInterface;
use OpenTelemetry\SDK\Trace\SpanExporterInterface;
use Osddqd\LaravelTelemetry\Registrar\ScrubbingExportersRegistrar;
use Osddqd\LaravelTelemetry\Transport\FailFastTransportFactory;

/**
 * What `OTEL_TRACES_EXPORTER=otlp` builds with the scrubbing registrar: the SDK's own OTLP exporter (endpoint,
 * timeout and headers from the OTEL_EXPORTER_OTLP_* env, the transport from
 * {@see FailFastTransportFactory} when its registrar is on) behind {@see ScrubbingSpanExporter}.
 * {@see ScrubbingExportersRegistrar} registers it.
 */
final class ScrubbingSpanExporterFactory implements SpanExporterFactoryInterface
{
    public function __construct(private readonly ?SpanExporterFactoryInterface $inner = null) {}

    public function create(): SpanExporterInterface
    {
        return new ScrubbingSpanExporter(($this->inner ?? new SpanExporterFactory)->create());
    }
}
