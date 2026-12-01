<?php

declare(strict_types=1);

namespace Osddqd\LaravelTelemetry;

use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Support\ServiceProvider;
use Laravel\Octane\Events\OperationReleased;
use Osddqd\LaravelTelemetry\Octane\FlushTelemetry;

/**
 * Wires the OpenTelemetry SDK into Octane's request cycle ({@see FlushTelemetry}). Without Octane
 * installed it does nothing, and under classic FrankenPHP or PHP-FPM the event never fires.
 *
 * The SDK itself is not set up here: it starts from composer's autoloader before Laravel boots, from
 * the OTEL_* environment, with the registrars the app lists in its composer.json `extra.spi`.
 */
final class TelemetryServiceProvider extends ServiceProvider
{
    public function boot(Dispatcher $events): void
    {
        if (class_exists(OperationReleased::class)) {
            $events->listen(OperationReleased::class, FlushTelemetry::class);
        }
    }
}
