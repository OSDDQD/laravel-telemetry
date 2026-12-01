<?php

declare(strict_types=1);

namespace Osddqd\LaravelTelemetry\Registrar;

use OpenTelemetry\SDK\RegistrarInterface;
use OpenTelemetry\SDK\Registry;
use Osddqd\LaravelTelemetry\Scrub\Scrub;
use Osddqd\LaravelTelemetry\Scrub\ScrubbingLogRecordExporterFactory;
use Osddqd\LaravelTelemetry\Scrub\ScrubbingSpanExporterFactory;

/**
 * Puts the scrubbing exporters behind the standard `otlp` names, so `OTEL_TRACES_EXPORTER=otlp` and
 * `OTEL_LOGS_EXPORTER=otlp` build the SDK's own exporters wrapped in {@see Scrub}.
 *
 * Opt-in like {@see FailFastTransportRegistrar}: the app lists it in its composer.json `extra.spi`.
 * It clobbers for the same reason.
 */
final class ScrubbingExportersRegistrar implements RegistrarInterface
{
    public function register(): void
    {
        Registry::registerSpanExporterFactory('otlp', ScrubbingSpanExporterFactory::class, clobber: true);
        Registry::registerLogRecordExporterFactory('otlp', ScrubbingLogRecordExporterFactory::class, clobber: true);
    }
}
