<?php

declare(strict_types=1);

namespace Osddqd\LaravelTelemetry\Support;

/**
 * The commands of processes that run until a release or `--max-time` stops them: `octane:*`,
 * `horizon[:*]`, `queue:work|listen`, `schedule:work` and the app's own in `TELEMETRY_LONG_RUNNING_COMMANDS`
 * (comma-separated artisan names, a trailing `*` matches a prefix). auto-laravel opens a `Command <name>`
 * span when such a command starts and ends it when the process exits.
 *
 * @internal
 */
final class LongRunningCommands
{
    public const string ENV = 'TELEMETRY_LONG_RUNNING_COMMANDS';

    /**
     * @var list<string>
     */
    private const array DEFAULTS = ['octane:*', 'horizon', 'horizon:*', 'queue:work', 'queue:listen', 'schedule:work'];

    /**
     * The regex a `Command …` span name of one of them matches.
     *
     * @param  list<string>|null  $commands  the app's artisan names; null reads them from the env
     */
    public static function spanNamePattern(?array $commands = null): string
    {
        return '/^Command '.self::alternatives([...self::DEFAULTS, ...($commands ?? Env::list(self::ENV))]).'$/';
    }

    /**
     * A regex group of names, where a trailing `*` matches a prefix.
     *
     * @param  list<string>  $names
     */
    public static function alternatives(array $names): string
    {
        $alternatives = array_map(
            static fn (string $name): string => str_ends_with($name, '*')
                ? preg_quote(substr($name, 0, -1), '/').'.+'
                : preg_quote($name, '/'),
            array_values(array_unique($names)),
        );

        return '('.implode('|', $alternatives).')';
    }
}
