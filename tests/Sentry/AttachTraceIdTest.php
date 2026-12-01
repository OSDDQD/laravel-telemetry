<?php

declare(strict_types=1);

use OpenTelemetry\SDK\Trace\TracerProvider;
use Osddqd\LaravelTelemetry\Sentry\AttachTraceId;
use Sentry\Event;

it('tags the event with the trace id of the active span', function (): void {
    $span = (new TracerProvider)->getTracer('test')->spanBuilder('request')->startSpan();
    $scope = $span->activate();

    try {
        $event = AttachTraceId::handle(Event::createEvent());
    } finally {
        $scope->detach();
        $span->end();
    }

    expect($event->getTags())->toBe(['trace_id' => $span->getContext()->getTraceId()])
        ->and($event->getTags()['trace_id'])->toMatch('/^[0-9a-f]{32}$/');
});

it('leaves the event alone without an active span', function (): void {
    expect(AttachTraceId::handle(Event::createEvent())->getTags())->toBe([]);
});

it('keeps the query string of the failing request out of the event', function (): void {
    $event = Event::createEvent();
    $event->setRequest([
        'url' => 'https://app.example/reset-password/abc?email=a%40b.c&signature=SIGVALUE999#top',
        'method' => 'GET',
        'query_string' => 'email=a%40b.c&signature=SIGVALUE999',
    ]);

    expect(AttachTraceId::handle($event)->getRequest())->toBe([
        'url' => 'https://app.example/reset-password/abc',
        'method' => 'GET',
    ]);
});
