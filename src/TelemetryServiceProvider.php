<?php

declare(strict_types=1);

namespace Osddqd\LaravelTelemetry;

use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Http\Client\Factory;
use Illuminate\Queue\Events\Looping;
use Illuminate\Queue\Events\WorkerStopping;
use Illuminate\Support\ServiceProvider;
use Laravel\Octane\Events\OperationReleased;
use OpenTelemetry\SDK\Sdk;
use Osddqd\LaravelTelemetry\Console\DoctorCommand;
use Osddqd\LaravelTelemetry\Http\PropagateTraceContext;
use Osddqd\LaravelTelemetry\Octane\FlushTelemetry;
use Osddqd\LaravelTelemetry\Queue\FlushTelemetry as FlushQueueTelemetry;
use Osddqd\LaravelTelemetry\Support\Env;

/**
 * Wires the OpenTelemetry SDK into the app:
 *
 * - Octane's request cycle ({@see FlushTelemetry}). Without Octane installed it does nothing, and under
 *   classic FrankenPHP or PHP-FPM the event never fires.
 * - A queue worker's loop ({@see FlushQueueTelemetry}): what a job recorded is sent before the next one.
 * - `php artisan telemetry:doctor` ({@see DoctorCommand}).
 * - The trace context on `Http::` requests to the app's own services ({@see PropagateTraceContext}),
 *   when `TELEMETRY_PROPAGATE_HOSTS` lists them and the SDK is on.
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

        if (class_exists(Looping::class)) {
            $events->listen([Looping::class, WorkerStopping::class], FlushQueueTelemetry::class);
        }

        $this->propagateTraceContext();

        if ($this->app->runningInConsole()) {
            $this->commands([DoctorCommand::class]);
        }
    }

    private function propagateTraceContext(): void
    {
        $hosts = Env::list(PropagateTraceContext::HOSTS_ENV);

        if ($hosts === [] || ! class_exists(Factory::class) || Sdk::isDisabled()) {
            return;
        }

        $propagate = new PropagateTraceContext($hosts);

        $this->callAfterResolving(Factory::class, static function (Factory $factory) use ($propagate): void {
            $factory->globalRequestMiddleware($propagate);
        });
    }
}
