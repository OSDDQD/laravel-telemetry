<?php

declare(strict_types=1);

namespace Osddqd\LaravelTelemetry\Queue;

use Illuminate\Queue\Events\Looping;
use Illuminate\Queue\Events\WorkerStopping;
use OpenTelemetry\SDK\Sdk;
use Osddqd\LaravelTelemetry\Support\Flusher;
use Throwable;

/**
 * A queue worker's `Looping` (before it takes the next job, or polls again) and `WorkerStopping`: sends
 * what the last job recorded, so a quiet worker does not hold it until the next job ends past the
 * batch delay, and a long `OTEL_BSP_SCHEDULE_DELAY` is safe for worker containers too.
 *
 * It closes no scope: the worker's own command span is open, and active, for as long as it runs.
 * It returns nothing, because the worker reads `Looping` with `until()`: an answer would stop the
 * other listeners, and `false` would pause the worker.
 */
final class FlushTelemetry
{
    public function handle(Looping|WorkerStopping|null $event = null): void
    {
        try {
            if (! Sdk::isDisabled()) {
                Flusher::flush();
            }
        } catch (Throwable) {
            // Telemetry never stops a worker.
        }
    }
}
