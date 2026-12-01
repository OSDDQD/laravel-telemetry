<?php

declare(strict_types=1);

namespace Osddqd\LaravelTelemetry\Scrub;

use IteratorAggregate;
use OpenTelemetry\SDK\Common\Attribute\AttributesInterface;
use Traversable;

/**
 * The attributes of a span, an event or a log record after {@see Scrub}, with the count the SDK dropped
 * for its limits on the original. `Attributes::create()` would run every value through the SDK's
 * builder again: twice the work, a dropped count of 0, and a log's nested context thrown away, since
 * only log records may carry one.
 *
 * @implements IteratorAggregate<string, mixed>
 *
 * @internal
 */
final class ScrubbedAttributes implements AttributesInterface, IteratorAggregate
{
    /**
     * @param  array<string, mixed>  $attributes
     */
    private function __construct(
        private readonly array $attributes,
        private readonly int $droppedAttributesCount,
    ) {}

    /**
     * @param  AttributesInterface<string, mixed>  $original
     */
    public static function of(AttributesInterface $original, ?string $eventName = null): self
    {
        /** @var array<string, mixed> $attributes the SDK keys every attribute by its name */
        $attributes = $original->toArray();

        return new self(Scrub::attributes($attributes, $eventName), $original->getDroppedAttributesCount());
    }

    public function has(string $name): bool
    {
        return array_key_exists($name, $this->attributes);
    }

    public function get(string $name): mixed
    {
        return $this->attributes[$name] ?? null;
    }

    public function getDroppedAttributesCount(): int
    {
        return $this->droppedAttributesCount;
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return $this->attributes;
    }

    public function count(): int
    {
        return count($this->attributes);
    }

    /**
     * @return Traversable<string, mixed>
     */
    public function getIterator(): Traversable
    {
        // A numeric name is an integer key in a PHP array; the SDK hands every name on as a string.
        foreach ($this->attributes as $name => $value) {
            yield (string) $name => $value;
        }
    }
}
