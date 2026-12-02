<?php

declare(strict_types=1);

namespace Osddqd\LaravelTelemetry\Registrar;

use OpenTelemetry\API\Trace\Propagation\TraceContextPropagator;
use OpenTelemetry\SDK\RegistrarInterface;
use OpenTelemetry\SDK\Registry;
use Osddqd\LaravelTelemetry\Propagation\SampleUnsampledRemoteParent;
use Osddqd\LaravelTelemetry\Resource\ServiceVersionDetector;
use Osddqd\LaravelTelemetry\Scrub\Scrub;
use Osddqd\LaravelTelemetry\Scrub\ScrubbingLogRecordExporterFactory;
use Osddqd\LaravelTelemetry\Scrub\ScrubbingSpanExporterFactory;
use Osddqd\LaravelTelemetry\Support\Env;

/**
 * Puts the scrubbing exporters behind the standard `otlp` names, so `OTEL_TRACES_EXPORTER=otlp` and
 * `OTEL_LOGS_EXPORTER=otlp` build the SDK's own exporters wrapped in {@see Scrub}.
 *
 * It also registers what every app that scrubs wants next, each inert until its variable is set:
 * {@see ServiceVersionDetector} (`OTEL_SERVICE_VERSION` becomes `service.version`) and
 * {@see SampleUnsampledRemoteParent} (`TELEMETRY_SAMPLE_UNSAMPLED_REMOTE_PARENTS=true`).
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
        Registry::registerResourceDetector(ServiceVersionDetector::NAME, new ServiceVersionDetector);

        if (Env::bool(SampleUnsampledRemoteParent::ENV)) {
            Registry::registerTextMapPropagator('tracecontext', new SampleUnsampledRemoteParent(TraceContextPropagator::getInstance()), clobber: true);
        }
    }
}
