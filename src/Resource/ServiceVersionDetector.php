<?php

declare(strict_types=1);

namespace Osddqd\LaravelTelemetry\Resource;

use OpenTelemetry\SDK\Common\Attribute\Attributes;
use OpenTelemetry\SDK\Resource\ResourceDetectorInterface;
use OpenTelemetry\SDK\Resource\ResourceInfo;
use OpenTelemetry\SDK\Resource\ResourceInfoFactory;
use Osddqd\LaravelTelemetry\Registrar\ScrubbingExportersRegistrar;
use Osddqd\LaravelTelemetry\Support\Env;

/**
 * The `service.version` resource attribute from `OTEL_SERVICE_VERSION` (a git sha, an image tag), so traces
 * and logs name the release that produced them. Nothing is added while the variable is empty.
 *
 * {@see ScrubbingExportersRegistrar} registers it, and the scrubbing exporters back it up with
 * {@see ServiceVersionBackfill} for the apps whose detector list leaves it out. The SDK puts registered detectors below
 * `OTEL_RESOURCE_ATTRIBUTES`, so a `service.version=` in that variable wins.
 */
final class ServiceVersionDetector implements ResourceDetectorInterface
{
    public const string ENV = 'OTEL_SERVICE_VERSION';

    /**
     * The name it is registered under. An `OTEL_PHP_DETECTORS` list that does not say `all` need not include it:
     * {@see ServiceVersionBackfill} adds the version at export. Listing it is allowed and changes nothing.
     */
    public const string NAME = 'laravel_telemetry';

    public function getResource(): ResourceInfo
    {
        $version = Env::string(self::ENV);

        if ($version === null) {
            return ResourceInfoFactory::emptyResource();
        }

        return ResourceInfo::create(Attributes::create(['service.version' => $version]));
    }
}
