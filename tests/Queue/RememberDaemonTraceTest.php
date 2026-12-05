<?php

declare(strict_types=1);

use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Queue\Events\Looping;
use OpenTelemetry\API\Globals;
use Osddqd\LaravelTelemetry\Support\DaemonTraces;

// Horizon is not a dependency of the package: its loop event, as Horizon names it.
if (! class_exists('Laravel\Horizon\Events\SupervisorLooped')) {
    eval('namespace Laravel\Horizon\Events; final class SupervisorLooped {}');
}

/**
 * Runs the event inside an active span of that name and says whether its trace was remembered.
 */
function remembersTraceOf(string $spanName, object $event): bool
{
    $remembered = false;

    withBatchingSdk(function () use ($spanName, $event, &$remembered) {
        $daemon = Globals::tracerProvider()->getTracer('test')->spanBuilder($spanName)->startSpan();
        $scope = $daemon->activate();

        try {
            // The worker asks with `until()`: any answer but null would stop the loop or pause the worker.
            expect(app(Dispatcher::class)->until($event))->toBeNull();
            $remembered = DaemonTraces::has($daemon->getContext()->getTraceId());
        } finally {
            $scope->detach();
        }
    });

    return $remembered;
}

it('remembers the trace of a queue worker when it loops', function () {
    expect(remembersTraceOf('Command horizon:work', new Looping('redis', 'default')))->toBeTrue();
});

it('remembers the trace of a Horizon supervisor when it loops', function () {
    $event = new ('Laravel\Horizon\Events\SupervisorLooped');

    expect(remembersTraceOf('Command horizon:supervisor', $event))->toBeTrue();
});

it('remembers the trace of the app\'s own daemon', function () {
    expect(withEnv(['TELEMETRY_LONG_RUNNING_COMMANDS' => 'orders:daemon'],
        fn () => remembersTraceOf('Command orders:daemon', new Looping('redis', 'default'))))->toBeTrue();
});

it('does not remember a span that is not a daemon\'s', function (string $spanName) {
    expect(remembersTraceOf($spanName, new Looping('redis', 'default')))->toBeFalse();
})->with([
    'a one-off command' => ['Command orders:import'],
    'a job' => ['process default'],
]);
