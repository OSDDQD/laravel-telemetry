<?php

declare(strict_types=1);

namespace Osddqd\LaravelTelemetry\Support;

use Osddqd\LaravelTelemetry\Queue\RememberDaemonTrace;

/**
 * The trace ids of this process's long-running command spans ({@see LongRunningCommands}), learnt while
 * the process loops ({@see RememberDaemonTrace}). Everything a daemon does
 * between its units of work lands in that trace: a worker's polls and restart checks, Horizon's
 * heartbeats and metrics. A job is a trace of its own (its `process` span continues the trace of
 * whoever dispatched it), and so is a request.
 *
 * A process has one such span; a handful is kept in case an app nests one daemon in another.
 *
 * @internal
 */
final class DaemonTraces
{
    private const int KEPT = 8;

    /**
     * @var array<string, true>
     */
    private static array $traces = [];

    public static function remember(string $traceId): void
    {
        if (isset(self::$traces[$traceId])) {
            return;
        }

        if (count(self::$traces) >= self::KEPT) {
            array_shift(self::$traces);
        }

        self::$traces[$traceId] = true;
    }

    public static function has(string $traceId): bool
    {
        return isset(self::$traces[$traceId]);
    }

    public static function reset(): void
    {
        self::$traces = [];
    }
}
