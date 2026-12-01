<?php

declare(strict_types=1);

use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Laravel\Octane\Events\OperationReleased;
use Laravel\Octane\Events\RequestTerminated;
use OpenTelemetry\API\Common\Time\Clock;
use OpenTelemetry\API\Globals;
use OpenTelemetry\API\Instrumentation\Configurator;
use OpenTelemetry\API\Logs\LogRecord;
use OpenTelemetry\API\Trace\Span;
use OpenTelemetry\API\Trace\StatusCode;
use OpenTelemetry\Context\Context;
use OpenTelemetry\Context\ContextInterface;
use OpenTelemetry\SDK\Common\Attribute\Attributes;
use OpenTelemetry\SDK\Common\Future\CancellationInterface;
use OpenTelemetry\SDK\Common\Instrumentation\InstrumentationScopeFactory;
use OpenTelemetry\SDK\Logs\Exporter\InMemoryExporter as InMemoryLogExporter;
use OpenTelemetry\SDK\Logs\LoggerProvider;
use OpenTelemetry\SDK\Logs\Processor\BatchLogRecordProcessor;
use OpenTelemetry\SDK\Trace\ReadableSpanInterface;
use OpenTelemetry\SDK\Trace\ReadWriteSpanInterface;
use OpenTelemetry\SDK\Trace\SpanExporter\InMemoryExporter as InMemorySpanExporter;
use OpenTelemetry\SDK\Trace\SpanProcessor\BatchSpanProcessor;
use OpenTelemetry\SDK\Trace\SpanProcessorInterface;
use OpenTelemetry\SDK\Trace\TracerProvider;
use Osddqd\LaravelTelemetry\Octane\FlushTelemetry;

/**
 * Runs the callback with the SDK switched on and the global providers replaced by batching ones that
 * go to memory (the batch processors the autoloader builds, with the delay it defaults to), and puts
 * everything back.
 *
 * @param  Closure(InMemorySpanExporter, InMemoryLogExporter): void  $test
 */
function withBatchingSdk(Closure $test): void
{
    $spans = new InMemorySpanExporter;
    $logs = new InMemoryLogExporter;
    $tracerProvider = new TracerProvider(new BatchSpanProcessor($spans, Clock::getDefault()));
    $loggerProvider = new LoggerProvider(
        new BatchLogRecordProcessor($logs, Clock::getDefault()),
        new InstrumentationScopeFactory(Attributes::factory()),
    );

    $before = getenv('OTEL_SDK_DISABLED');
    putenv('OTEL_SDK_DISABLED=false');
    Globals::reset();
    Globals::registerInitializer(fn (Configurator $configurator): Configurator => $configurator
        ->withTracerProvider($tracerProvider)
        ->withLoggerProvider($loggerProvider));

    try {
        $test($spans, $logs);
    } finally {
        Globals::reset();
        putenv($before === false ? 'OTEL_SDK_DISABLED' : "OTEL_SDK_DISABLED={$before}");
    }
}

it('sends what a request recorded when the request ends, not when the next one does', function () {
    withBatchingSdk(function (InMemorySpanExporter $spans, InMemoryLogExporter $logs) {
        Globals::tracerProvider()->getTracer('test')->spanBuilder('GET /up')->startSpan()->end();
        Globals::loggerProvider()->getLogger('test')->emit((new LogRecord('a log'))->setSeverityText('info'));

        // The batch processors hold both until a batch is full or a later record ends past the delay.
        expect($spans->getSpans())->toBeEmpty()
            ->and($logs->getStorage())->toBeEmpty();

        (new FlushTelemetry)->handle(null);

        expect(array_map(fn ($span) => $span->getName(), $spans->getSpans()))->toBe(['GET /up'])
            ->and($logs->getStorage())->toHaveCount(1);
    });
});

it('leaves no span active for the next request', function () {
    withBatchingSdk(function (InMemorySpanExporter $spans) {
        // A hook that never ran its post-hook, as after a fatal inside the request.
        $leaked = Globals::tracerProvider()->getTracer('test')->spanBuilder('GET /leaked')->startSpan();
        Context::storage()->attach($leaked->storeInContext(Context::getCurrent()));

        expect(Span::getCurrent()->getContext()->getSpanId())->toBe($leaked->getContext()->getSpanId());

        (new FlushTelemetry)->handle(null);

        expect(Context::storage()->scope())->toBeNull()
            ->and(Span::getCurrent()->getContext()->isValid())->toBeFalse();

        // The next request's span is a root of its own.
        $next = Globals::tracerProvider()->getTracer('test')->spanBuilder('GET /next')->startSpan();
        $next->end();
        (new FlushTelemetry)->handle(null);

        $root = collect($spans->getSpans())->firstWhere(fn ($span) => $span->getName() === 'GET /next');

        expect($root->getParentSpanId())->toBe('0000000000000000')
            ->and($root->getTraceId())->not->toBe($leaked->getContext()->getTraceId());
    });
});

it('ends the spans a crashed request left open, so its trace arrives whole', function () {
    withBatchingSdk(function (InMemorySpanExporter $spans) {
        $tracer = Globals::tracerProvider()->getTracer('test');
        $server = $tracer->spanBuilder('GET /orders')->startSpan();
        Context::storage()->attach($server->storeInContext(Context::getCurrent()));
        $query = $tracer->spanBuilder('sql SELECT')->startSpan();
        Context::storage()->attach($query->storeInContext(Context::getCurrent()));

        (new FlushTelemetry)->handle(null);

        $sent = collect($spans->getSpans())->keyBy(fn ($span) => $span->getName());

        expect($sent->keys()->sort()->values()->all())->toBe(['GET /orders', 'sql SELECT'])
            ->and($sent['sql SELECT']->getParentSpanId())->toBe($sent['GET /orders']->getSpanId())
            ->and($sent['GET /orders']->getStatus()->getCode())->toBe(StatusCode::STATUS_ERROR)
            ->and($sent['GET /orders']->getStatus()->getDescription())->toBe('Span left open when the request was released')
            ->and(Context::storage()->scope())->toBeNull();
    });
});

it('does nothing while the SDK is off, which is how it ships', function () {
    putenv('OTEL_SDK_DISABLED=true');
    $leaked = (new TracerProvider)->getTracer('test')->spanBuilder('GET /held')->startSpan();
    $scope = Context::storage()->attach($leaked->storeInContext(Context::getCurrent()));

    try {
        (new FlushTelemetry)->handle(null);

        expect(Context::storage()->scope())->not->toBeNull();
    } finally {
        putenv('OTEL_SDK_DISABLED');
        $scope->detach();
    }
});

it('never fails a request', function () {
    withBatchingSdk(function () {
        $failing = new TracerProvider(new class implements SpanProcessorInterface
        {
            public function onStart(ReadWriteSpanInterface $span, ContextInterface $parentContext): void {}

            public function onEnd(ReadableSpanInterface $span): void {}

            public function forceFlush(?CancellationInterface $cancellation = null): bool
            {
                throw new RuntimeException('collector exploded');
            }

            public function shutdown(?CancellationInterface $cancellation = null): bool
            {
                return true;
            }
        });
        Globals::reset();
        Globals::registerInitializer(fn (Configurator $configurator): Configurator => $configurator->withTracerProvider($failing));

        (new FlushTelemetry)->handle(null);

        expect(true)->toBeTrue();
    });
});

it('runs when Octane has released a request, not while the client still waits', function () {
    withBatchingSdk(function (InMemorySpanExporter $spans) {
        Globals::tracerProvider()->getTracer('test')->spanBuilder('POST /orders')->startSpan()->end();

        expect($spans->getSpans())->toBeEmpty();

        // What a request ends with inside the handler sends nothing: the response is still being written.
        app(Dispatcher::class)->dispatch(new RequestTerminated(app(), app(), Request::create('/orders'), new Response));

        expect($spans->getSpans())->toBeEmpty();

        app(Dispatcher::class)->dispatch(new OperationReleased(app()));

        expect(array_map(fn ($span) => $span->getName(), $spans->getSpans()))->toBe(['POST /orders']);
    });
});
