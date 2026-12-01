<?php

declare(strict_types=1);

use OpenTelemetry\SDK\Trace\TracerProvider;
use Osddqd\LaravelTelemetry\Sentry\ScrubSentryEvent;
use Sentry\Breadcrumb;
use Sentry\Event;
use Sentry\ExceptionDataBag;

it('strips the request of an event down to the path', function () {
    $event = Event::createEvent();
    $event->setRequest([
        'url' => 'https://games.example/crash?t=one-time-token',
        'method' => 'GET',
        'query_string' => 't=one-time-token',
        'headers' => ['x-signature' => ['abc'], 'authorization' => ['Bearer page-token']],
        'cookies' => ['app_session' => 'x'],
        'data' => ['session_token' => 'partner-token'],
    ]);

    $clean = ScrubSentryEvent::handle($event)->getRequest();

    expect($clean)->toBe(['url' => 'https://games.example/crash', 'method' => 'GET']);
});

it('scrubs what an exception quotes', function () {
    $event = Event::createEvent();
    $event->setExceptions([new ExceptionDataBag(new RuntimeException("Duplicate entry 'tok-123' for key 'u'"))]);
    $event->setMessage('call to https://casino.example/w?token=abc failed');

    $clean = ScrubSentryEvent::handle($event);

    expect($clean->getExceptions()[0]->getValue())->toBe("Duplicate entry '<redacted>' for key 'u'")
        ->and($clean->getMessage())->toBe('call to https://casino.example/w failed');
});

it('tags the event with the trace it happened in, when there is one', function () {
    $without = ScrubSentryEvent::handle(Event::createEvent());

    expect($without->getTags())->not->toHaveKey('trace_id');

    $tracer = (new TracerProvider)->getTracer('test');
    $span = $tracer->spanBuilder('GET /x')->startSpan();
    $scope = $span->activate();

    try {
        $with = ScrubSentryEvent::handle(Event::createEvent());
    } finally {
        $scope->detach();
        $span->end();
    }

    expect($with->getTags()['trace_id'] ?? null)->toBe($span->getContext()->getTraceId());
});

it('scrubs a breadcrumb', function () {
    $crumb = new Breadcrumb(Breadcrumb::LEVEL_INFO, Breadcrumb::TYPE_DEFAULT, 'log', 'call to https://casino.example/w?token=abc', [
        'url.query' => 'token=abc',
        'uri' => 'https://casino.example/w?token=abc',
        'attempt' => 2,
    ]);

    $clean = ScrubSentryEvent::breadcrumb($crumb);

    expect($clean->getMessage())->toBe('call to https://casino.example/w')
        ->and($clean->getMetadata())->toBe(['uri' => 'https://casino.example/w', 'attempt' => 2]);
});
