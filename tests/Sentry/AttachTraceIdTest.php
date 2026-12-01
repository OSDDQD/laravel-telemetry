<?php

declare(strict_types=1);

use OpenTelemetry\SDK\Trace\SpanExporter\InMemoryExporter;
use OpenTelemetry\SDK\Trace\SpanProcessor\SimpleSpanProcessor;
use OpenTelemetry\SDK\Trace\TracerProvider;
use Osddqd\LaravelTelemetry\Sentry\AttachTraceId;
use Osddqd\LaravelTelemetry\Sentry\ScrubSentryEvent;
use Sentry\Event;

dataset('before_send hooks', [
    'AttachTraceId' => [AttachTraceId::handle(...)],
    'ScrubSentryEvent' => [ScrubSentryEvent::handle(...)],
]);

it('tags the event with the trace and the span it happened in, and writes the event id onto that span', function (Closure $hook): void {
    $memory = new InMemoryExporter;
    $span = (new TracerProvider(new SimpleSpanProcessor($memory)))->getTracer('test')->spanBuilder('GET /x')->startSpan();
    $scope = $span->activate();

    try {
        $event = $hook(Event::createEvent());
    } finally {
        $scope->detach();
        $span->end();
    }

    expect($event->getTags())->toBe(['trace_id' => $span->getContext()->getTraceId(), 'span_id' => $span->getContext()->getSpanId()])
        ->and($event->getTags()['trace_id'])->toMatch('/^[0-9a-f]{32}$/')
        ->and($memory->getSpans()[0]->getAttributes()->get('sentry.event_id'))->toBe((string) $event->getId());
})->with('before_send hooks');

it('leaves the event alone without an active span', function (Closure $hook): void {
    expect($hook(Event::createEvent())->getTags())->toBe([]);
})->with('before_send hooks');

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
