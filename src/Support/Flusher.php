<?php

declare(strict_types=1);

namespace Osddqd\LaravelTelemetry\Support;

use OpenTelemetry\API\Globals;
use OpenTelemetry\SDK\Logs\LoggerProviderInterface;
use OpenTelemetry\SDK\Trace\TracerProviderInterface;

/**
 * Sends what the SDK's batch processors hold, spans and logs. They have no timer: they export when a
 * batch is full or when a span ends past the delay, so a process that lives on between units of
 * work (an Octane worker between requests, a queue worker between jobs) calls this after each one.
 * A flush with nothing queued makes no request.
 *
 * @internal
 */
final class Flusher
{
    public static function flush(): void
    {
        $traces = Globals::tracerProvider();

        if ($traces instanceof TracerProviderInterface) {
            $traces->forceFlush();
        }

        $logs = Globals::loggerProvider();

        if ($logs instanceof LoggerProviderInterface) {
            $logs->forceFlush();
        }
    }
}
