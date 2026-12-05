<?php

declare(strict_types=1);

use OpenTelemetry\API\Common\Time\Clock;
use OpenTelemetry\API\Logs\LogRecord;
use OpenTelemetry\API\Trace\SpanBuilderInterface;
use OpenTelemetry\API\Trace\SpanKind;
use OpenTelemetry\API\Trace\StatusCode;
use OpenTelemetry\API\Trace\TracerInterface;
use OpenTelemetry\Context\Context;
use OpenTelemetry\SDK\Common\Attribute\Attributes;
use OpenTelemetry\SDK\Common\Future\CancellationInterface;
use OpenTelemetry\SDK\Common\Future\CompletedFuture;
use OpenTelemetry\SDK\Common\Future\FutureInterface;
use OpenTelemetry\SDK\Common\Instrumentation\InstrumentationScopeFactory;
use OpenTelemetry\SDK\Logs\Exporter\InMemoryExporter as InMemoryLogExporter;
use OpenTelemetry\SDK\Logs\LoggerProvider;
use OpenTelemetry\SDK\Logs\Processor\SimpleLogRecordProcessor;
use OpenTelemetry\SDK\Logs\ReadableLogRecord;
use OpenTelemetry\SDK\Resource\ResourceInfo;
use OpenTelemetry\SDK\Trace\SpanExporter\InMemoryExporter as InMemorySpanExporter;
use OpenTelemetry\SDK\Trace\SpanLimitsBuilder;
use OpenTelemetry\SDK\Trace\SpanProcessor\BatchSpanProcessor;
use OpenTelemetry\SDK\Trace\SpanProcessor\SimpleSpanProcessor;
use OpenTelemetry\SDK\Trace\TracerProvider;
use Osddqd\LaravelTelemetry\Scrub\ScrubbedLogRecord;
use Osddqd\LaravelTelemetry\Scrub\ScrubbingLogRecordExporter;
use Osddqd\LaravelTelemetry\Scrub\ScrubbingSpanExporter;
use Osddqd\LaravelTelemetry\Support\DaemonTraces;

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

    expect(spanNames($memory))->toBe(['Command orders:reconcile']);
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

    expect(spanNames($memory))->toBe([$command]);
})->with([
    ['Command orders:daemon-status'],
    ['Command queue:work-report'],
    ['Command schedule:run'],
    ['Command octane'],
]);

it('reads the app\'s long-running commands from the env', function () {
    [$span, $memory] = withEnv(['TELEMETRY_LONG_RUNNING_COMMANDS' => ' orders:daemon , feeds:* '], scrubbedTracer(...));

    $span('Command orders:daemon')->startSpan()->end();
    $span('Command feeds:pull')->startSpan()->end();
    $span('Command orders:reconcile')->startSpan()->end();

    expect(spanNames($memory))->toBe(['Command orders:reconcile']);
});

it('does not send a worker poll of an empty queue, and sends the job', function () {
    [$span, $memory] = scrubbedTracer();

    $span('receive priority', SpanKind::KIND_CONSUMER)->startSpan()->end();
    $span('process priority', SpanKind::KIND_CONSUMER)->startSpan()->end();

    expect(spanNames($memory))->toBe(['process priority']);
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

it('scrubs a log body that is an array', function () {
    $memory = new InMemoryLogExporter;
    $logger = (new LoggerProvider(new SimpleLogRecordProcessor(new ScrubbingLogRecordExporter($memory)), new InstrumentationScopeFactory(Attributes::factory())))
        ->getLogger('test');

    $logger->emit(new LogRecord(['event' => 'login', 'password' => 'hunter2', 'urls' => ['https://c.example/w?token=x']]));

    expect($memory->getStorage()->getArrayCopy()[0]->getBody())
        ->toBe(['event' => 'login', 'password' => '<redacted>', 'urls' => ['https://c.example/w']]);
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

it('passes on how many attributes the SDK dropped for its limits', function () {
    $memory = new InMemorySpanExporter;
    $limits = (new SpanLimitsBuilder)->setAttributeCountLimit(2)->setAttributePerEventCountLimit(1)->build();
    $tracer = (new TracerProvider(new SimpleSpanProcessor(new ScrubbingSpanExporter($memory)), spanLimits: $limits))->getTracer('test');

    $span = $tracer->spanBuilder('GET /x')->setAttributes(['a' => 1, 'b' => 2, 'c' => 3, 'd' => 4])->startSpan();
    $span->addEvent('retry', ['attempt' => 1, 'delay' => 2, 'reason' => 'x']);
    $span->end();

    $sent = $memory->getSpans()[0];

    expect($sent->getAttributes()->toArray())->toBe(['a' => 1, 'b' => 2])
        ->and($sent->getAttributes()->getDroppedAttributesCount())->toBe(2)
        ->and($sent->getEvents()[0]->getAttributes()->getDroppedAttributesCount())->toBe(2);
});

it('sends the nested context of a log record scrubbed, with the count the SDK dropped', function () {
    $memory = new InMemoryLogExporter;
    $logger = withEnv(['OTEL_LOGRECORD_ATTRIBUTE_COUNT_LIMIT' => '2'], fn () => (new LoggerProvider(new SimpleLogRecordProcessor(new ScrubbingLogRecordExporter($memory)), new InstrumentationScopeFactory(Attributes::factory())))
        ->getLogger('test'));

    // auto-laravel's log watcher without OTEL_PHP_LARAVEL_LOG_ATTRIBUTES_FLATTEN: the whole context in one attribute.
    $logger->emit((new LogRecord('login failed'))->setAttributes([
        'context' => ['user' => ['id' => 7, 'password' => 'hunter2'], 'url' => 'https://c.example/w?token=x'],
        'game' => 'crash',
        'over_the_limit' => 1,
    ]));

    $attributes = $memory->getStorage()[0]->getAttributes();

    expect($attributes->toArray())->toBe([
        'context' => ['user' => ['id' => 7, 'password' => '<redacted>'], 'url' => 'https://c.example/w'],
        'game' => 'crash',
    ])->and($attributes->getDroppedAttributesCount())->toBe(1);
});

it('answers every getter of the SDK log record itself, so a new one cannot read the parent it never built', function () {
    $getters = collect((new ReflectionClass(ReadableLogRecord::class))->getMethods(ReflectionMethod::IS_PUBLIC))
        ->filter(fn (ReflectionMethod $method): bool => $method->getDeclaringClass()->getName() === ReadableLogRecord::class && ! $method->isConstructor())
        ->map(fn (ReflectionMethod $method): string => $method->getName());

    $inherited = $getters->reject(fn (string $name): bool => (new ReflectionMethod(ScrubbedLogRecord::class, $name))->getDeclaringClass()->getName() === ScrubbedLogRecord::class);

    expect($getters)->not->toBeEmpty()
        ->and($inherited->values()->all())->toBe([]);
});

/**
 * A tracer whose spans reach the scrubbing exporter in one batch, on flush, as a request's spans do.
 *
 * @param  list<string>|null  $ignoredRoutes
 * @return array{0: TracerProvider, 1: InMemorySpanExporter}
 */
function batchingTracer(?array $ignoredRoutes): array
{
    $memory = new InMemorySpanExporter;

    return [new TracerProvider(new BatchSpanProcessor(new ScrubbingSpanExporter($memory, [], $ignoredRoutes), Clock::getDefault())), $memory];
}

/**
 * A request: its server span with the route and the status, and one query inside it.
 */
function serve(TracerInterface $tracer, string $route, int $status = 200, bool $error = false): void
{
    $server = $tracer->spanBuilder("GET {$route}")->setSpanKind(SpanKind::KIND_SERVER)
        ->setAttribute('http.route', $route)
        ->setAttribute('http.response.status_code', $status)
        ->startSpan();
    $tracer->spanBuilder("sql for {$route}")->setSpanKind(SpanKind::KIND_CLIENT)
        ->setParent($server->storeInContext(Context::getRoot()))
        ->startSpan()->end();

    if ($error) {
        $server->setStatus(StatusCode::STATUS_ERROR, 'boom');
    }

    $server->end();
}

it('does not send the trace of a request to an ignored route, its children included', function (string $route) {
    [$provider, $memory] = batchingTracer(['/up', 'health/*']);
    $tracer = $provider->getTracer('test');

    serve($tracer, $route);
    serve($tracer, 'orders');
    $provider->forceFlush();

    expect(spanNames($memory))->toBe(['sql for orders', 'GET orders']);
})->with(['up', '/up', 'health/db']);

it('sends the trace of an ignored route that failed', function (int $status, bool $error) {
    [$provider, $memory] = batchingTracer(['up']);

    serve($provider->getTracer('test'), 'up', $status, $error);
    $provider->forceFlush();

    expect(spanNames($memory))->toBe(['sql for up', 'GET up']);
})->with([
    'a 5xx' => [503, false],
    'an error status' => [200, true],
]);

it('sends a route that only shares a prefix with an ignored one, and other kinds of span on it', function () {
    [$provider, $memory] = batchingTracer(['up', 'health/*']);
    $tracer = $provider->getTracer('test');

    serve($tracer, 'upload');
    serve($tracer, 'health');
    $tracer->spanBuilder('GET up')->setSpanKind(SpanKind::KIND_CLIENT)->setAttribute('http.route', 'up')->startSpan()->end();
    $provider->forceFlush();

    expect(spanNames($memory))
        ->toBe(['sql for upload', 'GET upload', 'sql for health', 'GET health', 'GET up']);
});

it('reads the ignored routes from the env', function () {
    [$provider, $memory] = withEnv(['TELEMETRY_IGNORED_ROUTES' => ' /up , /ready '], fn (): array => batchingTracer(null));

    $tracer = $provider->getTracer('test');
    serve($tracer, 'ready');
    serve($tracer, 'orders');
    $provider->forceFlush();

    expect(spanNames($memory))->toBe(['sql for orders', 'GET orders']);
});

it('ignores the usual health routes when TELEMETRY_IGNORED_ROUTES is not set', function (string $route) {
    [$provider, $memory] = withEnv(['TELEMETRY_IGNORED_ROUTES' => null], fn (): array => batchingTracer(null));

    $tracer = $provider->getTracer('test');
    serve($tracer, $route);
    serve($tracer, 'orders');
    $provider->forceFlush();

    expect(spanNames($memory))->toBe(['sql for orders', 'GET orders']);
})->with(['up', 'health', 'healthz', 'ready', 'metrics', '/up']);

it('adds the routes in TELEMETRY_IGNORED_ROUTES to the default ones', function () {
    [$provider, $memory] = withEnv(['TELEMETRY_IGNORED_ROUTES' => '/ready,/internal/ping,/up'], fn (): array => batchingTracer(null));

    $tracer = $provider->getTracer('test');
    serve($tracer, 'up');
    serve($tracer, 'metrics');
    serve($tracer, 'internal/ping');
    serve($tracer, 'orders');
    $provider->forceFlush();

    expect(spanNames($memory))->toBe(['sql for orders', 'GET orders']);
});

it('drops the default ignored routes when TELEMETRY_IGNORED_ROUTES lists none, keeping the others', function () {
    [$provider, $memory] = withEnv(['TELEMETRY_IGNORED_ROUTES' => 'none,/internal/ping'], fn (): array => batchingTracer(null));

    $tracer = $provider->getTracer('test');
    serve($tracer, 'up');
    serve($tracer, 'internal/ping');
    $provider->forceFlush();

    expect(spanNames($memory))->toBe(['sql for up', 'GET up']);
});

it('ignores no route when TELEMETRY_IGNORED_ROUTES is none', function () {
    [$provider, $memory] = withEnv(['TELEMETRY_IGNORED_ROUTES' => 'none'], fn (): array => batchingTracer(null));

    serve($provider->getTracer('test'), 'up');
    $provider->forceFlush();

    expect(spanNames($memory))->toBe(['sql for up', 'GET up']);
});

it('puts OTEL_SERVICE_VERSION on the spans and logs of a resource without it, whatever OTEL_PHP_DETECTORS says', function () {
    $spans = new InMemorySpanExporter;
    $logs = new InMemoryLogExporter;
    $emit = function () use ($spans, $logs): void {
        $tracer = (new TracerProvider(new SimpleSpanProcessor(new ScrubbingSpanExporter($spans))))->getTracer('test');
        $tracer->spanBuilder('first')->startSpan()->end();
        $tracer->spanBuilder('second')->startSpan()->end();

        (new LoggerProvider(new SimpleLogRecordProcessor(new ScrubbingLogRecordExporter($logs)), new InstrumentationScopeFactory(Attributes::factory())))
            ->getLogger('test')->emit(new LogRecord('hello'));
    };

    withEnv(['OTEL_SERVICE_VERSION' => 'a1b2c3d', 'OTEL_PHP_DETECTORS' => 'env,sdk'], $emit);

    [$first, $second] = $spans->getSpans();

    expect($first->getResource()->getAttributes()->get('service.version'))->toBe('a1b2c3d')
        ->and($second->getResource())->toBe($first->getResource())
        ->and($logs->getStorage()[0]->getResource()->getAttributes()->get('service.version'))->toBe('a1b2c3d');
});

it('keeps a service.version the resource already has, and adds nothing without OTEL_SERVICE_VERSION', function (?string $version, ?string $expected) {
    $memory = new InMemorySpanExporter;
    $resource = ResourceInfo::create(Attributes::create(['service.name' => 'shop', ...($expected === 'from-resource' ? ['service.version' => 'from-resource'] : [])]));

    withEnv(['OTEL_SERVICE_VERSION' => $version], fn () => (new TracerProvider(new SimpleSpanProcessor(new ScrubbingSpanExporter($memory)), resource: $resource))
        ->getTracer('test')->spanBuilder('work')->startSpan()->end());

    $attributes = $memory->getSpans()[0]->getResource()->getAttributes();

    expect($attributes->get('service.version'))->toBe($expected)
        ->and($attributes->get('service.name'))->toBe('shop');
})->with([
    'the resource wins' => ['a1b2c3d', 'from-resource'],
    'no version set' => [null, null],
]);

it('does not send what a daemon does between jobs, and sends its jobs', function () {
    [$span, $memory] = scrubbedTracer();

    $worker = $span('Command horizon:work')->startSpan();
    $inWorker = $worker->storeInContext(Context::getRoot());
    DaemonTraces::remember($worker->getContext()->getTraceId());

    $span('GET', SpanKind::KIND_CLIENT)->setParent($inWorker)->startSpan()->end();
    $span('sql SELECT', SpanKind::KIND_CLIENT)->setParent($inWorker)->startSpan()->end();
    $span('create queues:default', SpanKind::KIND_PRODUCER)->setParent($inWorker)->startSpan()->end();

    // A job continues the trace of whoever dispatched it.
    $job = $span('process default', SpanKind::KIND_CONSUMER)->setParent(Context::getRoot())->startSpan();
    $span('GET', SpanKind::KIND_CLIENT)->setParent($job->storeInContext(Context::getRoot()))->startSpan()->end();
    $job->end();

    expect(spanNames($memory))->toBe(['create queues:default', 'GET', 'process default']);
});

it('sends the client spans of a daemon it has not seen loop', function () {
    [$span, $memory] = scrubbedTracer();

    $worker = $span('Command horizon:work')->startSpan();
    $span('sql SELECT', SpanKind::KIND_CLIENT)->setParent($worker->storeInContext(Context::getRoot()))->startSpan()->end();

    expect(spanNames($memory))->toBe(['sql SELECT']);
});

it('does not send a Redis command with no parent, and sends other parentless client spans', function () {
    [$span, $memory] = scrubbedTracer();

    $span('GET', SpanKind::KIND_CLIENT)->setAttribute('db.system.name', 'redis')->startSpan()->end();
    $span('sql SELECT', SpanKind::KIND_CLIENT)->setAttribute('db.system.name', 'mariadb')->startSpan()->end();

    $request = $span('GET /api/bets', SpanKind::KIND_SERVER)->startSpan();
    $span('HGET', SpanKind::KIND_CLIENT)->setAttribute('db.system.name', 'redis')
        ->setParent($request->storeInContext(Context::getRoot()))->startSpan()->end();
    $request->end();

    expect(spanNames($memory))->toBe(['sql SELECT', 'HGET', 'GET /api/bets']);
});
