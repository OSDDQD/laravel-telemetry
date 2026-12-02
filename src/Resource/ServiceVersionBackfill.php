<?php

declare(strict_types=1);

namespace Osddqd\LaravelTelemetry\Resource;

use OpenTelemetry\SDK\Common\Attribute\Attributes;
use OpenTelemetry\SDK\Resource\ResourceInfo;
use Osddqd\LaravelTelemetry\Support\Env;
use WeakMap;

/**
 * Puts `OTEL_SERVICE_VERSION` on the resource of what the scrubbing exporters send, when it is not there.
 *
 * {@see ServiceVersionDetector} only runs when the SDK's `OTEL_PHP_DETECTORS` is `all` or lists it, so an app
 * that restricts the detectors (`env,sdk`) would lose the version without a sign. The exporters do not depend
 * on that list: whatever resource a span or log record carries, a missing `service.version` is filled in
 * here, and one that is there (the detector, `OTEL_RESOURCE_ATTRIBUTES`) is left alone. Metrics are not
 * exported through the scrubbing exporters and keep the SDK's resource.
 *
 * @internal
 */
final class ServiceVersionBackfill
{
    private const string ATTRIBUTE = 'service.version';

    /**
     * @var WeakMap<ResourceInfo, ResourceInfo>
     */
    private WeakMap $completed;

    public function __construct(private readonly ?string $version)
    {
        $this->completed = new WeakMap;
    }

    public static function fromEnv(): self
    {
        return new self(Env::string(ServiceVersionDetector::ENV));
    }

    /**
     * The same object for the same resource, since the OTLP converters group by object identity.
     */
    public function apply(ResourceInfo $resource): ResourceInfo
    {
        if ($this->version === null || $resource->getAttributes()->has(self::ATTRIBUTE)) {
            return $resource;
        }

        return $this->completed[$resource] ??= $resource->merge(ResourceInfo::create(Attributes::create([self::ATTRIBUTE => $this->version])));
    }
}
