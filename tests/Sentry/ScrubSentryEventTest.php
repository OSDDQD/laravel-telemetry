<?php

declare(strict_types=1);

use Osddqd\LaravelTelemetry\Sentry\ScrubSentryEvent;
use Sentry\Breadcrumb;
use Sentry\Event;
use Sentry\ExceptionDataBag;
use Sentry\Frame;
use Sentry\Stacktrace;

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

it('drops the local variables of every frame, in the exceptions and in the event', function () {
    $frames = fn (): array => [
        new Frame('pay', '/app/Pay.php', 10, null, null, ['card' => '4111', 'pin' => '1234']),
        new Frame(null, '/app/x.php', 2, null, null, ['attempt' => 1]),
    ];
    $event = Event::createEvent();
    $event->setExceptions([new ExceptionDataBag(new RuntimeException('m'), new Stacktrace($frames()))]);
    $event->setStacktrace(new Stacktrace($frames()));

    $clean = ScrubSentryEvent::handle($event);
    $vars = fn (Stacktrace $stacktrace): array => array_map(fn (Frame $frame): array => $frame->getVars(), $stacktrace->getFrames());

    expect($vars($clean->getExceptions()[0]->getStacktrace()))->toBe([[], []])
        ->and($vars($clean->getStacktrace()))->toBe([[], []]);
});

it('scrubs the extra data, the contexts and the message parameters', function () {
    $event = Event::createEvent();
    $event->setExtra(['order' => ['id' => 7, 'card_number' => '4111'], 'callback' => 'https://p.example/cb?sig=abc']);
    $event->setContext('partner', ['url' => 'https://user:pw@p.example/x', 'api_key' => 'k', 'attempt' => 2]);
    $event->setMessage('call to %s failed', ['https://p.example/w?token=abc', 3], 'call to https://p.example/w?token=abc failed');

    $clean = ScrubSentryEvent::handle($event);

    expect($clean->getExtra())->toBe(['order' => ['id' => 7, 'card_number' => '<redacted>'], 'callback' => 'https://p.example/cb'])
        ->and($clean->getContexts()['partner'])->toBe(['url' => 'https://p.example/x', 'api_key' => '<redacted>', 'attempt' => 2])
        ->and($clean->getMessage())->toBe('call to %s failed')
        ->and($clean->getMessageParams())->toBe(['https://p.example/w', '3'])
        ->and($clean->getMessageFormatted())->toBe('call to https://p.example/w failed');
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
