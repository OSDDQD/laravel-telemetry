<?php

declare(strict_types=1);

namespace Osddqd\LaravelTelemetry\Queue;

use OpenTelemetry\API\Trace\Span;
use OpenTelemetry\SDK\Trace\ReadableSpanInterface;
use Osddqd\LaravelTelemetry\Support\DaemonTraces;
use Osddqd\LaravelTelemetry\Support\LongRunningCommands;
use Throwable;

/**
 * A daemon's loop (a queue worker's `Looping`, Horizon's `MasterSupervisorLooped` and `SupervisorLooped`):
 * the span active between two units of work is the process's own `Command …` span, and its trace is
 * remembered in {@see DaemonTraces}, so the exporter can leave out the client spans (Redis, SQL, HTTP)
 * the daemon makes outside a job.
 *
 * It returns nothing: the worker reads `Looping` with `until()`, where an answer would stop the other
 * listeners and `false` would pause the worker.
 */
final class RememberDaemonTrace
{
    /**
     * Horizon's loop events, named here so the package does not depend on Horizon.
     */
    public const array HORIZON_EVENTS = [
        'Laravel\Horizon\Events\MasterSupervisorLooped',
        'Laravel\Horizon\Events\SupervisorLooped',
    ];

    private static ?string $pattern = null;

    public function handle(?object $event = null): void
    {
        try {
            $span = Span::getCurrent();

            if ($span instanceof ReadableSpanInterface
                && preg_match(self::$pattern ??= LongRunningCommands::spanNamePattern(), $span->getName()) === 1) {
                DaemonTraces::remember($span->getContext()->getTraceId());
            }
        } catch (Throwable) {
            // Telemetry never stops a worker.
        }
    }

    /**
     * Forgets the pattern, so the env is read again.
     *
     * @internal
     */
    public static function reset(): void
    {
        self::$pattern = null;
    }
}
