<?php

declare(strict_types=1);

namespace Osddqd\LaravelTelemetry\Support;

/**
 * Reads the environment the way the OpenTelemetry SDK does. Everything here runs when the SDK builds
 * its exporters from composer's autoloader, before Laravel boots, so `env()` and config are not there.
 *
 * @internal
 */
final class Env
{
    public static function string(string $name): ?string
    {
        $value = $_SERVER[$name] ?? getenv($name);

        if (! is_string($value) || trim($value) === '') {
            return null;
        }

        return trim($value);
    }

    public static function int(string $name, int $default): int
    {
        $value = self::string($name);

        return $value !== null && preg_match('/^\d+$/', $value) === 1 ? (int) $value : $default;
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
}
