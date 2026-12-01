<?php

declare(strict_types=1);

namespace Osddqd\LaravelTelemetry\Registrar;

use OpenTelemetry\SDK\RegistrarInterface;
use OpenTelemetry\SDK\Registry;
use Osddqd\LaravelTelemetry\Transport\FailFastTransportFactory;

/**
 * Puts {@see FailFastTransportFactory} behind the SDK's `http` transport, so every OTLP/HTTP exporter
 * (traces, logs, metrics) gets it while the env keeps its standard values.
 *
 * The app lists it in its own composer.json `extra.spi` (the tbachert/spi plugin), so the SDK runs it
 * when it builds the exporters, before Laravel boots. The package does not list it itself: an app
 * opts in. It clobbers, because the OTLP exporter package registers its own `http` transport and the
 * order in which registrars run is not defined.
 */
final class FailFastTransportRegistrar implements RegistrarInterface
{
    public function register(): void
    {
        Registry::registerTransportFactory('http', FailFastTransportFactory::class, clobber: true);
    }
}
