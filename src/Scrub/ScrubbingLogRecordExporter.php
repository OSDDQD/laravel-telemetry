<?php

declare(strict_types=1);

namespace Osddqd\LaravelTelemetry\Scrub;

use OpenTelemetry\SDK\Common\Future\CancellationInterface;
use OpenTelemetry\SDK\Common\Future\CompletedFuture;
use OpenTelemetry\SDK\Common\Future\FutureInterface;
use OpenTelemetry\SDK\Logs\LogRecordExporterInterface;
use OpenTelemetry\SDK\Logs\ReadableLogRecord;
use Osddqd\LaravelTelemetry\Resource\ServiceVersionBackfill;

/**
 * The OTLP log exporter with {@see Scrub} applied to every record that leaves, and without the
 * deprecation notices.
 *
 * Laravel logs a PHP or Symfony deprecation as `<message> in <file> on line <n>` on the `deprecations`
 * channel, which `LOG_DEPRECATIONS_CHANNEL` defaults to `null`: the app has decided not to keep
 * them. The log watcher listens to the event, not to a channel, so without this filter the same notice
 * would reach VictoriaLogs once per request.
 */
final class ScrubbingLogRecordExporter implements LogRecordExporterInterface
{
    private readonly ServiceVersionBackfill $serviceVersion;

    public function __construct(private readonly LogRecordExporterInterface $inner)
    {
        $this->serviceVersion = ServiceVersionBackfill::fromEnv();
    }

    /**
     * @param  iterable<ReadableLogRecord>  $batch
     * @return FutureInterface<bool>
     */
    public function export(iterable $batch, ?CancellationInterface $cancellation = null): FutureInterface
    {
        $scrubbed = [];

        foreach ($batch as $record) {
            if (! self::isDeprecationNotice($record)) {
                $scrubbed[] = new ScrubbedLogRecord($record, $this->serviceVersion);
            }
        }

        if ($scrubbed === []) {
            return new CompletedFuture(true);
        }

        return $this->inner->export($scrubbed, $cancellation);
    }

    public function forceFlush(?CancellationInterface $cancellation = null): bool
    {
        return $this->inner->forceFlush($cancellation);
    }

    public function shutdown(?CancellationInterface $cancellation = null): bool
    {
        return $this->inner->shutdown($cancellation);
    }

    private static function isDeprecationNotice(ReadableLogRecord $record): bool
    {
        $body = $record->getBody();

        return is_string($body)
            && str_contains($body, 'deprecated')
            && preg_match('/ in \S+ on line \d+$/', $body) === 1;
    }
}
