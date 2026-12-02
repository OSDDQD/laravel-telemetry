<?php

declare(strict_types=1);

namespace Osddqd\LaravelTelemetry\Transport;

use OpenTelemetry\Contrib\Otlp\OtlpHttpTransportFactory;
use OpenTelemetry\SDK\Common\Export\TransportFactoryInterface;
use OpenTelemetry\SDK\Common\Export\TransportInterface;
use Osddqd\LaravelTelemetry\Support\Env;

/**
 * OTLP/HTTP transports that never wait on an unreachable collector: no retries
 * (the SDK's three retries held a PHP thread for ~6.5 s after every response)
 * and a breaker that drops exports for a while after one fails. Endpoint,
 * timeout, headers and TLS still come from the OTEL_EXPORTER_OTLP_* env.
 *
 * `OTEL_EXPORTER_OTLP_FAILURE_COOLDOWN` sets the pause in seconds (default 30);
 * `0` turns the breaker off and keeps only the "no retries" part.
 */
final class FailFastTransportFactory implements TransportFactoryInterface
{
    public const int COOLDOWN_SECONDS = 30;

    public const string COOLDOWN_ENV = 'OTEL_EXPORTER_OTLP_FAILURE_COOLDOWN';

    private readonly TransportFactoryInterface $inner;

    public function __construct(?TransportFactoryInterface $inner = null)
    {
        $this->inner = $inner ?? new OtlpHttpTransportFactory;
    }

    /**
     * One marker per collector, so a trace export failure also stops log exports, and per effective
     * user: a marker another user wrote in a shared temp directory is one this process could not touch
     * or remove.
     */
    public static function markerFor(string $endpoint): string
    {
        $parts = parse_url($endpoint) ?: [];
        $collector = ($parts['scheme'] ?? '').'://'.($parts['host'] ?? '').':'.($parts['port'] ?? '');
        $user = function_exists('posix_geteuid') ? posix_geteuid() : getmyuid();

        return sys_get_temp_dir().'/otel-export-down-'.$user.'-'.hash('xxh3', $collector);
    }

    /**
     * The signal an OTLP/HTTP endpoint is for (`traces`, `logs`, `metrics`), `unknown` for any other path.
     */
    private static function signalOf(string $endpoint): string
    {
        $path = (string) (parse_url($endpoint, PHP_URL_PATH) ?? '');

        return preg_match('#/v1/(traces|logs|metrics)/?$#', $path, $match) === 1 ? $match[1] : 'unknown';
    }

    public function create(
        string $endpoint,
        string $contentType,
        array $headers = [],
        $compression = null,
        float $timeout = 10.,
        int $retryDelay = 100,
        int $maxRetries = 3,
        ?string $cacert = null,
        ?string $cert = null,
        ?string $key = null,
    ): TransportInterface {
        $transport = $this->inner->create($endpoint, $contentType, $headers, $compression, $timeout, $retryDelay, 0, $cacert, $cert, $key);
        $cooldown = Env::int(self::COOLDOWN_ENV, self::COOLDOWN_SECONDS);

        if ($cooldown === 0) {
            return $transport;
        }

        return new FailFastTransport($transport, self::markerFor($endpoint), $cooldown, self::signalOf($endpoint));
    }
}
