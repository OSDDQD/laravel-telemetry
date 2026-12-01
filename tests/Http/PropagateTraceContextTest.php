<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Http;
use OpenTelemetry\API\Globals;
use OpenTelemetry\API\Instrumentation\Configurator;
use OpenTelemetry\API\Trace\Propagation\TraceContextPropagator;
use OpenTelemetry\API\Trace\SpanInterface;
use OpenTelemetry\SDK\Trace\TracerProvider;
use Osddqd\LaravelTelemetry\TelemetryServiceProvider;

/**
 * Boots the provider again with the given env and the SDK on (unless the env turns it off), and runs
 * the test inside an active span. Puts the env and the globals back.
 *
 * @param  array<string, string>  $env
 * @param  Closure(SpanInterface): void  $test
 */
function withPropagation(array $env, Closure $test): void
{
    withEnv($env + ['OTEL_SDK_DISABLED' => 'false'], function () use ($test): void {
        Globals::reset();
        Globals::registerInitializer(fn (Configurator $configurator): Configurator => $configurator
            ->withTracerProvider(new TracerProvider)
            ->withPropagator(TraceContextPropagator::getInstance()));

        try {
            app()->register(TelemetryServiceProvider::class, force: true);
            $span = Globals::tracerProvider()->getTracer('test')->spanBuilder('GET /orders')->startSpan();
            $scope = $span->activate();

            try {
                $test($span);
            } finally {
                $scope->detach();
                $span->end();
            }
        } finally {
            Globals::reset();
        }
    });
}

/**
 * The traceparent each request was sent with, by URL.
 *
 * @param  list<string>  $urls
 * @return array<string, string>
 */
function sentTraceparents(array $urls): array
{
    Http::fake();

    foreach ($urls as $url) {
        Http::get($url);
    }

    return collect(Http::recorded())->mapWithKeys(fn (array $pair): array => [
        (string) $pair[0]->url() => $pair[0]->header('traceparent')[0] ?? '',
    ])->all();
}

it('sends the trace context to the hosts the app lists, and only to them', function () {
    withPropagation(['TELEMETRY_PROPAGATE_HOSTS' => 'api.partner.example, *.games.example'], function (SpanInterface $span) {
        $sent = sentTraceparents([
            'https://api.partner.example/v1/bet',
            'https://API.Partner.example:8443/v1/win',
            'https://eu.games.example/round',
            'https://a.b.games.example/round',
            'https://games.example/round',
            'https://api.partner.example.evil.example/steal',
            'https://other.example/x',
        ]);
        $context = $span->getContext();
        $traceparent = sprintf('00-%s-%s-%02x', $context->getTraceId(), $context->getSpanId(), $context->getTraceFlags());

        expect($sent)->toBe([
            'https://api.partner.example/v1/bet' => $traceparent,
            'https://api.partner.example:8443/v1/win' => $traceparent,
            'https://eu.games.example/round' => $traceparent,
            'https://a.b.games.example/round' => $traceparent,
            'https://games.example/round' => '',
            'https://api.partner.example.evil.example/steal' => '',
            'https://other.example/x' => '',
        ]);
    });
});

it('takes a `*` anywhere but a leading `*.` literally', function () {
    withPropagation(['TELEMETRY_PROPAGATE_HOSTS' => '*, api.*, *games.example'], function () {
        expect(sentTraceparents(['https://api.partner.example/v1/bet', 'https://evilgames.example/x']))->toBe([
            'https://api.partner.example/v1/bet' => '',
            'https://evilgames.example/x' => '',
        ]);
    });
});

it('sends no trace context without hosts, or with the SDK off', function (array $env) {
    withPropagation($env, function () {
        expect(sentTraceparents(['https://api.partner.example/v1/bet']))->toBe(['https://api.partner.example/v1/bet' => '']);
    });
})->with([
    'no hosts' => [['TELEMETRY_PROPAGATE_HOSTS' => '']],
    'the SDK off' => [['TELEMETRY_PROPAGATE_HOSTS' => 'api.partner.example', 'OTEL_SDK_DISABLED' => 'true']],
]);
