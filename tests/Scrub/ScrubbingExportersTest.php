<?php

declare(strict_types=1);

use OpenTelemetry\API\Logs\LogRecord;
use OpenTelemetry\API\Trace\SpanBuilderInterface;
use OpenTelemetry\API\Trace\SpanKind;
use OpenTelemetry\API\Trace\StatusCode;
use OpenTelemetry\Context\Context;
use OpenTelemetry\SDK\Common\Attribute\Attributes;
use OpenTelemetry\SDK\Common\Future\CancellationInterface;
use OpenTelemetry\SDK\Common\Future\CompletedFuture;
use OpenTelemetry\SDK\Common\Future\FutureInterface;
use OpenTelemetry\SDK\Common\Instrumentation\InstrumentationScopeFactory;
use OpenTelemetry\SDK\Logs\Exporter\InMemoryExporter as InMemoryLogExporter;
use OpenTelemetry\SDK\Logs\LoggerProvider;
use OpenTelemetry\SDK\Logs\Processor\SimpleLogRecordProcessor;
use OpenTelemetry\SDK\Trace\SpanExporter\InMemoryExporter as InMemorySpanExporter;
use OpenTelemetry\SDK\Trace\SpanProcessor\SimpleSpanProcessor;
use OpenTelemetry\SDK\Trace\TracerProvider;
use Osddqd\LaravelTelemetry\Scrub\ScrubbingLogRecordExporter;
use Osddqd\LaravelTelemetry\Scrub\ScrubbingSpanExporter;

/**
 * A tracer whose spans go through the scrubbing exporter into memory.
 *
 * @param  list<string>|null  $longRunningCommands
 * @return array{0: Closure(string, int=): SpanBuilderInterface, 1: InMemorySpanExporter}
 */
function scrubbedTracer(?array $longRunningCommands = null): array
{
    $memory = new InMemorySpanExporter;
    $provider = new TracerProvider(new SimpleSpanProcessor(new ScrubbingSpanExporter($memory, $longRunningCommands)));
    $tracer = $provider->getTracer('test');

    return [fn (string $name, int $kind = SpanKind::KIND_INTERNAL) => $tracer->spanBuilder($name)->setSpanKind($kind), $memory];
}

it('sends a server span without its query string or its token', function () {
    [$span, $memory] = scrubbedTracer();

    $started = $span('GET', SpanKind::KIND_SERVER)
        ->setAttribute('url.full', 'https://games.example/crash?t=one-time-token')
        ->setAttribute('url.query', 't=one-time-token')
        ->setAttribute('url.path', '/crash')
        ->setAttribute('http.route', 'crash')
        ->startSpan();
    $started->updateName('GET /{game}');
    $started->end();

    $exported = $memory->getSpans();

    expect($exported)->toHaveCount(1)
        ->and($exported[0]->getName())->toBe('GET /{game}')
        ->and($exported[0]->getKind())->toBe(SpanKind::KIND_SERVER)
        ->and($exported[0]->getAttributes()->toArray())->toBe([
            'url.full' => 'https://games.example/crash',
            'url.path' => '/crash',
            'http.route' => 'crash',
        ]);
});

it('scrubs the events and the status of a failed span, keeping what a trace needs', function () {
    [$span, $memory] = scrubbedTracer();

    $started = $span('POST /v1/bets', SpanKind::KIND_SERVER)->startSpan();
    $started->addEvent('exception', [
        'exception.type' => 'Illuminate\Database\QueryException',
        'exception.message' => "Duplicate entry 'tok-123' for key 'u' (Connection: mariadb, SQL: insert into t values ('tok-123'))",
        'exception.stacktrace' => "Illuminate\Database\QueryException: Duplicate entry 'tok-123' for key 'u'\n#0 /app/x.php(1)",
    ]);
    $started->addEvent('cache set', ['key' => 'partner-api:received:1:abc', 'tags' => '[]', 'expires_in_seconds' => 61]);
    $started->setStatus(StatusCode::STATUS_ERROR, "Duplicate entry 'tok-123' for key 'u'");
    $started->end();

    $exported = $memory->getSpans()[0];
    [$exception, $cache] = $exported->getEvents();

    expect($exported->getStatus()->getCode())->toBe(StatusCode::STATUS_ERROR)
        ->and($exported->getStatus()->getDescription())->toBe("Duplicate entry '<redacted>' for key 'u'")
        ->and($exception->getName())->toBe('exception')
        ->and($exception->getAttributes()->toArray())->toBe([
            'exception.type' => 'Illuminate\Database\QueryException',
            'exception.message' => "Duplicate entry '<redacted>' for key 'u' (Connection: mariadb)",
        ])
        ->and($cache->getName())->toBe('cache set')
        ->and($cache->getAttributes()->toArray())->toBe(['expires_in_seconds' => 61]);
});

it('keeps the identity of the span it passes on', function () {
    [$span, $memory] = scrubbedTracer();

    $parent = $span('Command schedule:run')->startSpan();
    $child = $span('sql SELECT', SpanKind::KIND_CLIENT)
        ->setParent($parent->storeInContext(Context::getRoot()))
        ->startSpan();
    $child->end();
    $parent->end();

    [$sent, $root] = $memory->getSpans();

    expect($sent->getTraceId())->toBe($root->getTraceId())
        ->and($sent->getParentSpanId())->toBe($root->getSpanId())
        ->and($sent->getKind())->toBe(SpanKind::KIND_CLIENT)
        ->and($sent->getStartEpochNanos())->toBeLessThanOrEqual($sent->getEndEpochNanos());
});

it('does not send the span of a process that runs until a release', function (string $command) {
    [$span, $memory] = scrubbedTracer(['orders:daemon', 'feeds:*']);

    $span($command)->startSpan()->end();
    $span('Command orders:reconcile')->startSpan()->end();

    expect(array_map(fn ($sent) => $sent->getName(), $memory->getSpans()))->toBe(['Command orders:reconcile']);
})->with([
    "the app's own daemon" => ['Command orders:daemon'],
    "the app's own daemons by prefix" => ['Command feeds:pull'],
    'a queue worker' => ['Command queue:work'],
    'a queue listener' => ['Command queue:listen'],
    'the scheduler' => ['Command schedule:work'],
    'octane' => ['Command octane:frankenphp'],
    'horizon' => ['Command horizon'],
    'a horizon supervisor' => ['Command horizon:supervisor'],
]);

it('sends a command that only shares a prefix with a long-running one', function (string $command) {
    [$span, $memory] = scrubbedTracer(['orders:daemon']);

    $span($command)->startSpan()->end();

    expect(array_map(fn ($sent) => $sent->getName(), $memory->getSpans()))->toBe([$command]);
})->with([
    ['Command orders:daemon-status'],
    ['Command queue:work-report'],
    ['Command schedule:run'],
    ['Command octane'],
]);

it('reads the app\'s long-running commands from the env', function () {
    putenv('TELEMETRY_LONG_RUNNING_COMMANDS= orders:daemon , feeds:* ');

    try {
        [$span, $memory] = scrubbedTracer();
    } finally {
        putenv('TELEMETRY_LONG_RUNNING_COMMANDS');
    }

    $span('Command orders:daemon')->startSpan()->end();
    $span('Command feeds:pull')->startSpan()->end();
    $span('Command orders:reconcile')->startSpan()->end();

    expect(array_map(fn ($sent) => $sent->getName(), $memory->getSpans()))->toBe(['Command orders:reconcile']);
});

it('does not send a worker poll of an empty queue, and sends the job', function () {
    [$span, $memory] = scrubbedTracer();

    $span('receive priority', SpanKind::KIND_CONSUMER)->startSpan()->end();
    $span('process priority', SpanKind::KIND_CONSUMER)->startSpan()->end();

    expect(array_map(fn ($sent) => $sent->getName(), $memory->getSpans()))->toBe(['process priority']);
});

it('makes no export when nothing is left to send', function () {
    $inner = new class extends InMemorySpanExporter
    {
        public int $exports = 0;

        public function export(iterable $batch, ?CancellationInterface $cancellation = null): FutureInterface
        {
            $this->exports++;

            return new CompletedFuture(true);
        }
    };
    $provider = new TracerProvider(new SimpleSpanProcessor(new ScrubbingSpanExporter($inner)));

    $provider->getTracer('test')->spanBuilder('Command queue:work')->startSpan()->end();

    expect($inner->exports)->toBe(0);
});

it('sends a log record without secrets in its body or its attributes', function () {
    $memory = new InMemoryLogExporter;
    $logger = (new LoggerProvider(new SimpleLogRecordProcessor(new ScrubbingLogRecordExporter($memory)), new InstrumentationScopeFactory(Attributes::factory())))
        ->getLogger('test');

    $logger->emit((new LogRecord('wallet call to https://casino.example/w?token=abc failed'))
        ->setSeverityText('error')
        ->setAttributes([
            'exception.message' => "Duplicate entry 'tok' for key 'u'",
            'exception.stacktrace' => 'trace',
            'game' => 'crash',
        ]));

    $records = $memory->getStorage()->getArrayCopy();

    expect($records)->toHaveCount(1)
        ->and($records[0]->getBody())->toBe('wallet call to https://casino.example/w failed')
        ->and($records[0]->getSeverityText())->toBe('error')
        ->and($records[0]->getAttributes()->toArray())->toBe([
            'exception.message' => "Duplicate entry '<redacted>' for key 'u'",
            'game' => 'crash',
        ])
        ->and($records[0]->getResource())->not->toBeNull()
        ->and($records[0]->getInstrumentationScope()->getName())->toBe('test');
});

it('does not send the deprecation notices that the app keeps on the null channel', function () {
    $memory = new InMemoryLogExporter;
    $logger = (new LoggerProvider(new SimpleLogRecordProcessor(new ScrubbingLogRecordExporter($memory)), new InstrumentationScopeFactory(Attributes::factory())))
        ->getLogger('test');

    $logger->emit((new LogRecord('Since symfony/http-foundation 8.1: Directly setting property "headers" is deprecated in /app/vendor/x.php on line 25'))->setSeverityText('warning'));
    $logger->emit((new LogRecord('Trying to access array offset on null is deprecated in /app/app/Foo.php on line 7'))->setSeverityText('warning'));
    $logger->emit((new LogRecord('partner request refused'))->setSeverityText('warning'));
    $logger->emit((new LogRecord('the deprecated route was called'))->setSeverityText('warning'));

    expect(array_map(fn ($record) => $record->getBody(), $memory->getStorage()->getArrayCopy()))
        ->toBe(['partner request refused', 'the deprecated route was called']);
});
