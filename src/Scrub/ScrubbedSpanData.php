<?php

declare(strict_types=1);

namespace Osddqd\LaravelTelemetry\Scrub;

use OpenTelemetry\API\Trace\SpanContextInterface;
use OpenTelemetry\API\Trace\StatusCode;
use OpenTelemetry\SDK\Common\Attribute\AttributesInterface;
use OpenTelemetry\SDK\Common\Instrumentation\InstrumentationScopeInterface;
use OpenTelemetry\SDK\Resource\ResourceInfo;
use OpenTelemetry\SDK\Trace\Event;
use OpenTelemetry\SDK\Trace\EventInterface;
use OpenTelemetry\SDK\Trace\SpanDataInterface;
use OpenTelemetry\SDK\Trace\StatusData;
use OpenTelemetry\SDK\Trace\StatusDataInterface;
use Osddqd\LaravelTelemetry\Resource\ServiceVersionBackfill;

/**
 * A finished span as the exporter sees it, with {@see Scrub} applied to its name, status, attributes
 * and events. A span cannot be edited once it ended, so the exporter gets this view of it. Every
 * scrubbed part is computed once, here: the OTLP converter asks for some of them more than once.
 */
final readonly class ScrubbedSpanData implements SpanDataInterface
{
    private string $name;

    private StatusDataInterface $status;

    /**
     * @var AttributesInterface<string, mixed>
     */
    private AttributesInterface $attributes;

    /**
     * @var list<EventInterface>
     */
    private array $events;

    private ResourceInfo $resource;

    public function __construct(private SpanDataInterface $span, ?ServiceVersionBackfill $serviceVersion = null)
    {
        $this->resource = $serviceVersion?->apply($span->getResource()) ?? $span->getResource();
        $this->name = Scrub::text($span->getName());
        $this->status = self::scrubbedStatus($span->getStatus());
        $this->attributes = ScrubbedAttributes::of($span->getAttributes());
        $this->events = array_map(
            static fn (EventInterface $event): EventInterface => new Event(
                $event->getName(),
                $event->getEpochNanos(),
                ScrubbedAttributes::of($event->getAttributes(), $event->getName()),
            ),
            $span->getEvents(),
        );
    }

    public function getName(): string
    {
        return $this->name;
    }

    public function getKind(): int
    {
        return $this->span->getKind();
    }

    public function getContext(): SpanContextInterface
    {
        return $this->span->getContext();
    }

    public function getParentContext(): SpanContextInterface
    {
        return $this->span->getParentContext();
    }

    public function getTraceId(): string
    {
        return $this->span->getTraceId();
    }

    public function getSpanId(): string
    {
        return $this->span->getSpanId();
    }

    public function getParentSpanId(): string
    {
        return $this->span->getParentSpanId();
    }

    public function getStatus(): StatusDataInterface
    {
        return $this->status;
    }

    public function getStartEpochNanos(): int
    {
        return $this->span->getStartEpochNanos();
    }

    /**
     * @return AttributesInterface<string, bool|int|float|string|array<mixed>|null>
     */
    public function getAttributes(): AttributesInterface
    {
        return $this->attributes;
    }

    /**
     * @return list<EventInterface>
     */
    public function getEvents(): array
    {
        return $this->events;
    }

    public function getLinks(): array
    {
        return $this->span->getLinks();
    }

    public function getEndEpochNanos(): int
    {
        return $this->span->getEndEpochNanos();
    }

    public function hasEnded(): bool
    {
        return $this->span->hasEnded();
    }

    public function getInstrumentationScope(): InstrumentationScopeInterface
    {
        return $this->span->getInstrumentationScope();
    }

    public function getResource(): ResourceInfo
    {
        return $this->resource;
    }

    public function getTotalDroppedEvents(): int
    {
        return $this->span->getTotalDroppedEvents();
    }

    public function getTotalDroppedLinks(): int
    {
        return $this->span->getTotalDroppedLinks();
    }

    private static function scrubbedStatus(StatusDataInterface $status): StatusDataInterface
    {
        if ($status->getCode() !== StatusCode::STATUS_ERROR || $status->getDescription() === '') {
            return $status;
        }

        return StatusData::create($status->getCode(), Scrub::text($status->getDescription()));
    }
}
