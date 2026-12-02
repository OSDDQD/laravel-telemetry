<?php

declare(strict_types=1);

namespace Osddqd\LaravelTelemetry\Propagation;

use OpenTelemetry\API\Trace\Span;
use OpenTelemetry\API\Trace\SpanContext;
use OpenTelemetry\API\Trace\TraceFlags;
use OpenTelemetry\Context\ContextInterface;
use OpenTelemetry\Context\Propagation\PropagationGetterInterface;
use OpenTelemetry\Context\Propagation\PropagationSetterInterface;
use OpenTelemetry\Context\Propagation\TextMapPropagatorInterface;
use Osddqd\LaravelTelemetry\Registrar\ScrubbingExportersRegistrar;

/**
 * Makes `parentbased_always_on` ignore a remote parent's "not sampled" flag, which is what a public service
 * wants: a client's `traceparent` with sampled=0 must not hide its request. The SDK's sampler is fixed
 * by `OTEL_TRACES_SAMPLER` and cannot be replaced from outside, but the decision reads the parent span
 * context that the propagator extracts, so this wraps the propagator and sets the sampled flag on a remote
 * parent that lacks it. The trace id, the parent span id and the tracestate stay, so the request is
 * recorded in the caller's trace.
 *
 * A local parent that is not sampled still decides for its children, since only a remote span context is
 * rewritten. What the service sends downstream carries the flag set, as it samples that trace.
 *
 * {@see ScrubbingExportersRegistrar} puts it in place of the `tracecontext` propagator when
 * `TELEMETRY_SAMPLE_UNSAMPLED_REMOTE_PARENTS` is true.
 */
final class SampleUnsampledRemoteParent implements TextMapPropagatorInterface
{
    public const string ENV = 'TELEMETRY_SAMPLE_UNSAMPLED_REMOTE_PARENTS';

    public function __construct(private readonly TextMapPropagatorInterface $inner) {}

    public function fields(): array
    {
        return $this->inner->fields();
    }

    public function inject(mixed &$carrier, ?PropagationSetterInterface $setter = null, ?ContextInterface $context = null): void
    {
        $this->inner->inject($carrier, $setter, $context);
    }

    public function extract(mixed $carrier, ?PropagationGetterInterface $getter = null, ?ContextInterface $context = null): ContextInterface
    {
        $extracted = $this->inner->extract($carrier, $getter, $context);
        $parent = Span::fromContext($extracted)->getContext();

        if (! $parent->isValid() || ! $parent->isRemote() || $parent->isSampled()) {
            return $extracted;
        }

        return $extracted->withContextValue(Span::wrap(SpanContext::createFromRemoteParent(
            $parent->getTraceId(),
            $parent->getSpanId(),
            $parent->getTraceFlags() | TraceFlags::SAMPLED,
            $parent->getTraceState(),
        )));
    }
}
