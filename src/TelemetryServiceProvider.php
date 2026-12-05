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
use Osddqd\LaravelTelemetry\Queue\RememberDaemonTrace;
use Osddqd\LaravelTelemetry\Redis\RecordRedisCommands;
use Osddqd\LaravelTelemetry\Support\Env;

/**
 * Wires the OpenTelemetry SDK into the app:
 *
 * - Octane's request cycle ({@see FlushTelemetry}). Without Octane installed it does nothing, and under
 *   classic FrankenPHP or PHP-FPM the event never fires.
 * - A queue worker's loop ({@see FlushQueueTelemetry}): what a job recorded is sent before the next one.
 * - A daemon's loop (a queue worker, Horizon's master and supervisors; {@see RememberDaemonTrace}): the
 *   trace of its lifetime span, whose client spans the exporter leaves out.
 * - Redis client spans ({@see RecordRedisCommands}), with `TELEMETRY_REDIS_SPANS=true` and the SDK on.
 * - `php artisan telemetry:doctor` ({@see DoctorCommand}).
 * - The trace context on `Http::` requests to the app's own services ({@see PropagateTraceContext}),
 *   when `TELEMETRY_PROPAGATE_HOSTS` lists them and the SDK is on.
 *
 * The SDK itself is not set up here: it starts from composer's autoloader before Laravel boots, from
 * the OTEL_* environment, with the registrars the app lists in its composer.json `extra.spi`.
 */
final class TelemetryServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        // Before the first connection: the manager hands its dispatcher only to connections it makes later.
        if (Env::bool(RecordRedisCommands::ENV) && ! Sdk::isDisabled()) {
            $this->callAfterResolving('redis', (new RecordRedisCommands)(...));
        }
    }

    public function boot(Dispatcher $events): void
    {
        if (class_exists(OperationReleased::class)) {
            $events->listen(OperationReleased::class, FlushTelemetry::class);
        }

        // The daemon's trace first: the flush right after it sends the batch the exporter reads it for.
        $events->listen(RememberDaemonTrace::HORIZON_EVENTS, RememberDaemonTrace::class);

        if (class_exists(Looping::class)) {
            $events->listen(Looping::class, RememberDaemonTrace::class);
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
