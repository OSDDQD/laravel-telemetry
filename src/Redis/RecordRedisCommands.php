<?php

declare(strict_types=1);

namespace Osddqd\LaravelTelemetry\Redis;

use Osddqd\LaravelTelemetry\Scrub\Scrub;
use Osddqd\LaravelTelemetry\Scrub\ScrubbingSpanExporter;
use Osddqd\LaravelTelemetry\TelemetryServiceProvider;

/**
 * Redis client spans, one per command, with `TELEMETRY_REDIS_SPANS=true`. auto-laravel has the watcher
 * (`RedisCommandWatcher`, on Laravel's `CommandExecuted` event), but Laravel fires that event only for
 * connections made after `RedisManager::enableEvents()`, which nothing calls by default.
 * {@see TelemetryServiceProvider} calls it as soon as the manager is built,
 * before the first connection.
 *
 * What leaves the process is shaped by {@see Scrub} (operation and key
 * shape only) and {@see ScrubbingSpanExporter} (a daemon's idle traffic
 * and parentless commands are not sent).
 */
final class RecordRedisCommands
{
    public const string ENV = 'TELEMETRY_REDIS_SPANS';

    /**
     * @param  object  $redis  Laravel's `RedisManager` (illuminate/redis is not a dependency of the package)
     */
    public function __invoke(object $redis): void
    {
        if (method_exists($redis, 'enableEvents')) {
            $redis->enableEvents();
        }
    }
}
