<?php

declare(strict_types=1);

namespace Osddqd\LaravelTelemetry\Transport;

use OpenTelemetry\SDK\Common\Configuration\Defaults;
use OpenTelemetry\SDK\Common\Configuration\Variables;
use Osddqd\LaravelTelemetry\Support\Env;

/**
 * What the {@see FailFastTransport} breaker has dropped, counted per signal in a small file next to the
 * breaker's marker, so every process of the container adds to the same totals and they survive the
 * short-lived ones (an FPM request, a queue worker). The totals count exports (one batch of spans, logs or
 * metrics each) and the bytes of their uncompressed protobuf payload: the transport sees the encoded
 * request, not the items in it. They start at zero when the temp directory is new (a container restart).
 *
 * The public readers are for an app that exports them: {@see totals()} as an array, {@see prometheus()}
 * as text exposition for a `/metrics` route or a textfile collector.
 */
final class ExportDrops
{
    /**
     * Where the totals for a breaker marker live.
     *
     * @internal
     */
    public static function fileFor(string $marker): string
    {
        return $marker.'.drops';
    }

    /**
     * Adds one dropped export. Best effort: a counter that cannot be written must not break an export.
     *
     * @internal
     */
    public static function record(string $marker, string $signal, int $bytes): void
    {
        $handle = @fopen(self::fileFor($marker), 'c+');

        if ($handle === false) {
            return;
        }

        try {
            if (! flock($handle, LOCK_EX)) {
                return;
            }

            $totals = self::decode((string) stream_get_contents($handle));
            $totals[$signal]['batches'] = ($totals[$signal]['batches'] ?? 0) + 1;
            $totals[$signal]['bytes'] = ($totals[$signal]['bytes'] ?? 0) + $bytes;

            ftruncate($handle, 0);
            rewind($handle);
            fwrite($handle, json_encode($totals, JSON_THROW_ON_ERROR));
        } finally {
            fclose($handle); // releases the lock
        }
    }

    /**
     * Totals as one line, `traces 3 exports (1200 bytes), logs …`; empty when nothing was dropped.
     *
     * @internal
     *
     * @param  array<string, array{batches: int, bytes: int}>  $totals
     */
    public static function describe(array $totals): string
    {
        $parts = [];

        foreach ($totals as $signal => $count) {
            $parts[] = sprintf('%s %d exports (%d bytes)', $signal, $count['batches'], $count['bytes']);
        }

        return implode(', ', $parts);
    }

    /**
     * The totals of one breaker marker.
     *
     * @internal
     *
     * @return array<string, array{batches: int, bytes: int}>
     */
    public static function read(string $marker): array
    {
        $contents = @file_get_contents(self::fileFor($marker));

        return $contents === false ? [] : self::decode($contents);
    }

    /**
     * Exports dropped by the breaker since the temp directory was created, per signal (`traces`, `logs`,
     * `metrics`, `unknown`), for the collector at `$endpoint`, or for every collector the OTLP env names
     * (`OTEL_EXPORTER_OTLP_ENDPOINT` and the per-signal endpoints) when it is null. A signal that never
     * dropped is absent.
     *
     * @return array<string, array{batches: int, bytes: int}>
     */
    public static function totals(?string $endpoint = null): array
    {
        $totals = [];

        foreach (self::markers($endpoint) as $marker) {
            foreach (self::read($marker) as $signal => $count) {
                $totals[$signal]['batches'] = ($totals[$signal]['batches'] ?? 0) + $count['batches'];
                $totals[$signal]['bytes'] = ($totals[$signal]['bytes'] ?? 0) + $count['bytes'];
            }
        }

        ksort($totals);

        return $totals;
    }

    /**
     * Whether the breaker for the collector is open now (an export failed less than a cooldown ago or its
     * probe is still pending). False when the breaker is off (`OTEL_EXPORTER_OTLP_FAILURE_COOLDOWN=0`).
     */
    public static function breakerOpen(?string $endpoint = null): bool
    {
        foreach (self::markers($endpoint) as $marker) {
            clearstatcache(true, $marker);

            if (@filemtime($marker) !== false) {
                return true;
            }
        }

        return false;
    }

    /**
     * Prometheus text exposition of {@see totals()} and {@see breakerOpen()}: the counters
     * `otel_export_dropped_batches_total{signal}` and `otel_export_dropped_bytes_total{signal}`, and the
     * gauge `otel_export_breaker_open`.
     */
    public static function prometheus(?string $endpoint = null): string
    {
        $totals = self::totals($endpoint);
        $text = "# HELP otel_export_dropped_batches_total OTLP exports dropped while the export breaker was open.\n"
            ."# TYPE otel_export_dropped_batches_total counter\n";

        foreach ($totals as $signal => $count) {
            $text .= sprintf("otel_export_dropped_batches_total{signal=\"%s\"} %d\n", $signal, $count['batches']);
        }

        $text .= "# HELP otel_export_dropped_bytes_total Uncompressed payload bytes of the dropped OTLP exports.\n"
            ."# TYPE otel_export_dropped_bytes_total counter\n";

        foreach ($totals as $signal => $count) {
            $text .= sprintf("otel_export_dropped_bytes_total{signal=\"%s\"} %d\n", $signal, $count['bytes']);
        }

        return $text."# HELP otel_export_breaker_open 1 while the OTLP export breaker is open.\n"
            ."# TYPE otel_export_breaker_open gauge\n"
            .sprintf("otel_export_breaker_open %d\n", self::breakerOpen($endpoint) ? 1 : 0);
    }

    /**
     * @return list<string> the breaker markers of the collectors
     */
    private static function markers(?string $endpoint): array
    {
        $endpoints = $endpoint !== null ? [$endpoint] : array_values(array_unique(array_filter([
            Env::string(Variables::OTEL_EXPORTER_OTLP_ENDPOINT) ?? Defaults::OTEL_EXPORTER_OTLP_ENDPOINT,
            Env::string('OTEL_EXPORTER_OTLP_TRACES_ENDPOINT'),
            Env::string('OTEL_EXPORTER_OTLP_LOGS_ENDPOINT'),
            Env::string('OTEL_EXPORTER_OTLP_METRICS_ENDPOINT'),
        ])));

        return array_values(array_unique(array_map(FailFastTransportFactory::markerFor(...), $endpoints)));
    }

    /**
     * @return array<string, array{batches: int, bytes: int}>
     */
    private static function decode(string $json): array
    {
        $decoded = json_decode($json, true);
        $totals = [];

        foreach (is_array($decoded) ? $decoded : [] as $signal => $count) {
            if (is_string($signal) && is_array($count)) {
                $totals[$signal] = [
                    'batches' => is_int($count['batches'] ?? null) ? $count['batches'] : 0,
                    'bytes' => is_int($count['bytes'] ?? null) ? $count['bytes'] : 0,
                ];
            }
        }

        return $totals;
    }
}
