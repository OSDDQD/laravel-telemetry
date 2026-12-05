<?php

declare(strict_types=1);

/**
 * Whether the Redis manager hands its dispatcher to new connections, after the app booted with this env.
 *
 * @param  array<string, string|null>  $env
 */
function redisFiresEvents(array $env): bool
{
    return withEnv($env, function (): bool {
        test()->refreshApplication();

        $manager = app('redis');

        return (new ReflectionProperty($manager, 'events'))->getValue($manager) === true;
    });
}

it('makes Redis connections fire their commands with TELEMETRY_REDIS_SPANS and the SDK on', function () {
    expect(redisFiresEvents(['TELEMETRY_REDIS_SPANS' => 'true', 'OTEL_SDK_DISABLED' => 'false']))->toBeTrue();
});

it('leaves Redis events off otherwise', function (array $env) {
    expect(redisFiresEvents($env))->toBeFalse();
})->with([
    'the flag not set' => [['TELEMETRY_REDIS_SPANS' => null, 'OTEL_SDK_DISABLED' => 'false']],
    'the SDK off' => [['TELEMETRY_REDIS_SPANS' => 'true', 'OTEL_SDK_DISABLED' => 'true']],
]);
