<?php

declare(strict_types=1);

namespace Osddqd\LaravelTelemetry\Scrub;

use OpenTelemetry\API\Trace\SpanContextInterface;
use OpenTelemetry\Context\ContextInterface;
use OpenTelemetry\SDK\Common\Attribute\AttributesInterface;
use OpenTelemetry\SDK\Common\Instrumentation\InstrumentationScopeInterface;
use OpenTelemetry\SDK\Logs\ReadableLogRecord;
use OpenTelemetry\SDK\Resource\ResourceInfo;
use Osddqd\LaravelTelemetry\Resource\ServiceVersionBackfill;

/**
 * A log record as the exporter sees it, with {@see Scrub} applied to its body and attributes, once:
 * the OTLP converter asks for the attributes twice.
 *
 * The SDK's record is a class, not an interface, and cannot be edited after it is emitted, so this
 * extends it and answers every getter itself. It never calls the parent constructor: the parent's
 * state is the original's, reached through `$record`.
 */
final class ScrubbedLogRecord extends ReadableLogRecord
{
    private readonly mixed $scrubbedBody;

    /**
     * @var AttributesInterface<string, mixed>
     */
    private readonly AttributesInterface $scrubbedAttributes;

    private readonly ResourceInfo $resource;

    public function __construct(private readonly ReadableLogRecord $record, ?ServiceVersionBackfill $serviceVersion = null)
    {
        $this->resource = $serviceVersion?->apply($record->getResource()) ?? $record->getResource();
        $this->scrubbedBody = Scrub::value($record->getBody());
        $this->scrubbedAttributes = ScrubbedAttributes::of($record->getAttributes());
    }

    public function getInstrumentationScope(): InstrumentationScopeInterface
    {
        return $this->record->getInstrumentationScope();
    }

    public function getResource(): ResourceInfo
    {
        return $this->resource;
    }

    public function getTimestamp(): ?int
    {
        return $this->record->getTimestamp();
    }

    public function getObservedTimestamp(): ?int
    {
        return $this->record->getObservedTimestamp();
    }

    public function getContext(): ?ContextInterface
    {
        return $this->record->getContext();
    }

    public function getSpanContext(): ?SpanContextInterface
    {
        return $this->record->getSpanContext();
    }

    public function getSeverityNumber(): ?int
    {
        return $this->record->getSeverityNumber();
    }

    public function getSeverityText(): ?string
    {
        return $this->record->getSeverityText();
    }

    public function getBody(): mixed
    {
        return $this->scrubbedBody;
    }

    public function getEventName(): ?string
    {
        return $this->record->getEventName();
    }

    /**
     * @return AttributesInterface<string, bool|int|float|string|array<mixed>|null>
     */
    public function getAttributes(): AttributesInterface
    {
        return $this->scrubbedAttributes;
    }
}
