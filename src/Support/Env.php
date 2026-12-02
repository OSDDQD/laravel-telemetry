<?php

declare(strict_types=1);

namespace Osddqd\LaravelTelemetry\Support;

/**
 * Reads the environment the way the OpenTelemetry SDK does: the process environment, then `$_SERVER`,
 * then php.ini (`get_cfg_var()`, a list there joined with commas). Everything here runs when the SDK
 * builds its exporters from composer's autoloader, before Laravel boots, so `env()`, config and the
 * app's `.env` are not there.
 *
 * @internal
 */
final class Env
{
    public static function string(string $name): ?string
    {
        $value = getenv($name);

        if (! self::filled($value)) {
            $value = $_SERVER[$name] ?? null;
        }

        if (! self::filled($value)) {
            $value = get_cfg_var($name);
            $value = is_array($value) ? implode(',', array_filter($value, is_string(...))) : $value;
        }

        return self::filled($value) ? trim($value) : null;
    }

    public static function int(string $name, int $default): int
    {
        $value = self::string($name);

        return $value !== null && preg_match('/^\d+$/', $value) === 1 ? (int) $value : $default;
    }

    /**
     * A flag: `true` (any case) or `1` switches it on, anything else, or nothing set, leaves it off.
     */
    public static function bool(string $name): bool
    {
        return in_array(strtolower(self::string($name) ?? ''), ['true', '1'], true);
    }

    /**
     * @return list<string>
     */
    public static function list(string $name): array
    {
        return array_values(array_filter(
            array_map(trim(...), explode(',', self::string($name) ?? '')),
            static fn (string $item): bool => $item !== '',
        ));
    }

    /**
     * @phpstan-assert-if-true string $value
     */
    private static function filled(mixed $value): bool
    {
        return is_string($value) && trim($value) !== '';
    }
}
