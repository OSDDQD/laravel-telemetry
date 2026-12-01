<?php

declare(strict_types=1);

use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Queue\Events\Looping;
use Illuminate\Queue\Events\WorkerStopping;
use OpenTelemetry\API\Globals;
use OpenTelemetry\API\Logs\LogRecord;
use OpenTelemetry\API\Trace\Span;
use OpenTelemetry\SDK\Logs\Exporter\InMemoryExporter as InMemoryLogExporter;
use OpenTelemetry\SDK\Trace\SpanExporter\InMemoryExporter as InMemorySpanExporter;

it('sends what a job recorded when the worker loops, and leaves the worker\'s own span open', function () {
    withBatchingSdk(function (InMemorySpanExporter $spans, InMemoryLogExporter $logs) {
        $tracer = Globals::tracerProvider()->getTracer('test');
        $worker = $tracer->spanBuilder('Command queue:work')->startSpan();
        $scope = $worker->activate();

        try {
            $tracer->spanBuilder('process default')->startSpan()->end();
            Globals::loggerProvider()->getLogger('test')->emit((new LogRecord('job done'))->setSeverityText('info'));

            // The worker asks with `until()`: any answer but null would stop the loop or pause the worker.
            $answer = app(Dispatcher::class)->until(new Looping('redis', 'default'));

            expect($answer)->toBeNull()
                ->and(array_map(fn ($span) => $span->getName(), $spans->getSpans()))->toBe(['process default'])
                ->and($logs->getStorage())->toHaveCount(1)
                ->and(Span::getCurrent()->getContext()->getSpanId())->toBe($worker->getContext()->getSpanId());
        } finally {
            $scope->detach();
        }
    });
});

it('sends what is left when the worker stops', function () {
    withBatchingSdk(function (InMemorySpanExporter $spans) {
        Globals::tracerProvider()->getTracer('test')->spanBuilder('process default')->startSpan()->end();

        app(Dispatcher::class)->dispatch(new WorkerStopping(0));

        expect(array_map(fn ($span) => $span->getName(), $spans->getSpans()))->toBe(['process default']);
    });
});
