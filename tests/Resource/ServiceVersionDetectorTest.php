<?php

declare(strict_types=1);

use OpenTelemetry\SDK\Registry;
use OpenTelemetry\SDK\Resource\ResourceInfoFactory;
use Osddqd\LaravelTelemetry\Registrar\ScrubbingExportersRegistrar;
use Osddqd\LaravelTelemetry\Resource\ServiceVersionDetector;

it('adds service.version from OTEL_SERVICE_VERSION', function () {
    $resource = withEnv(['OTEL_SERVICE_VERSION' => 'a1b2c3d'], fn () => (new ServiceVersionDetector)->getResource());

    expect($resource->getAttributes()->get('service.version'))->toBe('a1b2c3d');
});

it('adds nothing while OTEL_SERVICE_VERSION is empty or unset', function (?string $value) {
    $resource = withEnv(['OTEL_SERVICE_VERSION' => $value], fn () => (new ServiceVersionDetector)->getResource());

    expect($resource->getAttributes()->has('service.version'))->toBeFalse();
})->with(['unset' => null, 'empty' => '', 'blank' => '  ']);

it('puts service.version on the SDK default resource once the registrar ran, below OTEL_RESOURCE_ATTRIBUTES', function (array $env, ?string $expected) {
    withSavedRegistry(function () use ($env, $expected) {
        (new ScrubbingExportersRegistrar)->register();

        $resource = withEnv($env + ['OTEL_PHP_DETECTORS' => null], fn () => ResourceInfoFactory::defaultResource());

        expect($resource->getAttributes()->get('service.version'))->toBe($expected);
    });
})->with([
    'from OTEL_SERVICE_VERSION' => [['OTEL_SERVICE_VERSION' => 'v1.4.2', 'OTEL_RESOURCE_ATTRIBUTES' => null], 'v1.4.2'],
    'OTEL_RESOURCE_ATTRIBUTES wins' => [['OTEL_SERVICE_VERSION' => 'v1.4.2', 'OTEL_RESOURCE_ATTRIBUTES' => 'service.version=explicit'], 'explicit'],
    'OTEL_RESOURCE_ATTRIBUTES alone' => [['OTEL_SERVICE_VERSION' => null, 'OTEL_RESOURCE_ATTRIBUTES' => 'service.version=only-attrs'], 'only-attrs'],
    'neither' => [['OTEL_SERVICE_VERSION' => null, 'OTEL_RESOURCE_ATTRIBUTES' => null], null],
]);

it('is a named detector, for OTEL_PHP_DETECTORS lists that do not say all', function () {
    withSavedRegistry(function () {
        (new ScrubbingExportersRegistrar)->register();

        expect(Registry::resourceDetector('laravel_telemetry'))->toBeInstanceOf(ServiceVersionDetector::class);
    });
});
