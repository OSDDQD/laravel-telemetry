<?php

declare(strict_types=1);

use OpenTelemetry\API\Trace\Propagation\TraceContextPropagator;
use OpenTelemetry\API\Trace\Span;
use OpenTelemetry\API\Trace\SpanContext;
use OpenTelemetry\API\Trace\TraceFlags;
use OpenTelemetry\Context\Context;
use OpenTelemetry\SDK\Registry;
use OpenTelemetry\SDK\Trace\Sampler\AlwaysOnSampler;
use OpenTelemetry\SDK\Trace\Sampler\ParentBased;
use OpenTelemetry\SDK\Trace\SpanExporter\InMemoryExporter;
use OpenTelemetry\SDK\Trace\SpanProcessor\SimpleSpanProcessor;
use OpenTelemetry\SDK\Trace\TracerProvider;
use Osddqd\LaravelTelemetry\Propagation\SampleUnsampledRemoteParent;
use Osddqd\LaravelTelemetry\Registrar\ScrubbingExportersRegistrar;

const UNSAMPLED = '00-0af7651916cd43dd8448eb211c80319c-b7ad6b7169203331-00';
const SAMPLED = '00-0af7651916cd43dd8448eb211c80319c-b7ad6b7169203331-01';

/**
 * A server request: extract the header, start a span under it with the default parentbased_always_on
 * sampler, and report whether it was recorded.
 */
function serveWith(TraceContextPropagator|SampleUnsampledRemoteParent $propagator, ?string $traceparent): InMemoryExporter
{
    $memory = new InMemoryExporter;
    $tracer = (new TracerProvider(new SimpleSpanProcessor($memory), new ParentBased(new AlwaysOnSampler)))->getTracer('test');
    $context = $propagator->extract($traceparent === null ? [] : ['traceparent' => $traceparent], null, Context::getRoot());
    $tracer->spanBuilder('GET /')->setParent($context)->startSpan()->end();

    return $memory;
}

it('keeps the SDK default: a remote parent with sampled=0 hides its request', function () {
    expect(serveWith(TraceContextPropagator::getInstance(), UNSAMPLED)->getSpans())->toBe([]);
});

it('records the request of a remote parent with sampled=0, in the parent trace', function () {
    $spans = serveWith(new SampleUnsampledRemoteParent(TraceContextPropagator::getInstance()), UNSAMPLED)->getSpans();

    expect($spans)->toHaveCount(1)
        ->and($spans[0]->getTraceId())->toBe('0af7651916cd43dd8448eb211c80319c')
        ->and($spans[0]->getParentSpanId())->toBe('b7ad6b7169203331')
        ->and($spans[0]->getContext()->isSampled())->toBeTrue();
});

it('leaves a sampled parent and a request without a parent as they are', function (?string $traceparent) {
    expect(serveWith(new SampleUnsampledRemoteParent(TraceContextPropagator::getInstance()), $traceparent)->getSpans())->toHaveCount(1);
})->with(['sampled' => SAMPLED, 'no header' => null]);

it('still obeys a local parent that is not sampled', function () {
    $memory = new InMemoryExporter;
    $tracer = (new TracerProvider(new SimpleSpanProcessor($memory), new ParentBased(new AlwaysOnSampler)))->getTracer('test');
    $local = Span::wrap(SpanContext::create('0af7651916cd43dd8448eb211c80319c', 'b7ad6b7169203331', TraceFlags::DEFAULT));
    // What the propagator sees when nothing came in: the context as it was.
    $context = (new SampleUnsampledRemoteParent(TraceContextPropagator::getInstance()))->extract([], null, $local->storeInContext(Context::getRoot()));

    $tracer->spanBuilder('child')->setParent($context)->startSpan()->end();

    expect($memory->getSpans())->toBe([]);
});

it('injects what the inner propagator injects, and names the same fields', function () {
    $inner = TraceContextPropagator::getInstance();
    $propagator = new SampleUnsampledRemoteParent($inner);
    $context = $propagator->extract(['traceparent' => UNSAMPLED], null, Context::getRoot());

    $carrier = [];
    $propagator->inject($carrier, null, $context);

    expect($propagator->fields())->toBe($inner->fields())
        ->and($carrier['traceparent'])->toBe(SAMPLED);
});

it('is registered as the tracecontext propagator only when TELEMETRY_SAMPLE_UNSAMPLED_REMOTE_PARENTS is true', function (?string $flag, string $class) {
    withSavedRegistry(function () use ($flag, $class) {
        Registry::registerTextMapPropagator('tracecontext', TraceContextPropagator::getInstance(), clobber: true);

        withEnv(['TELEMETRY_SAMPLE_UNSAMPLED_REMOTE_PARENTS' => $flag], fn () => (new ScrubbingExportersRegistrar)->register());

        expect(Registry::textMapPropagator('tracecontext'))->toBeInstanceOf($class);
    });
})->with([
    'off by default' => [null, TraceContextPropagator::class],
    'explicitly off' => ['false', TraceContextPropagator::class],
    'on' => ['true', SampleUnsampledRemoteParent::class],
]);
