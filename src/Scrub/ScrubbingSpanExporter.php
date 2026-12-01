<?php

declare(strict_types=1);

namespace Osddqd\LaravelTelemetry\Scrub;

use OpenTelemetry\API\Trace\SpanKind;
use OpenTelemetry\SDK\Common\Future\CancellationInterface;
use OpenTelemetry\SDK\Common\Future\CompletedFuture;
use OpenTelemetry\SDK\Common\Future\FutureInterface;
use OpenTelemetry\SDK\Trace\SpanDataInterface;
use OpenTelemetry\SDK\Trace\SpanExporterInterface;
use Osddqd\LaravelTelemetry\Support\Env;

/**
 * The OTLP span exporter behind two filters: {@see Scrub} on everything that leaves, and the spans
 * that would only be noise or one giant bar are not sent.
 *
 * - `Command octane:*`, `Command horizon[:*]`, `Command queue:work|listen` and `Command schedule:work`
 *   are the commands of processes that run until a release or `--max-time` stops them. auto-laravel
 *   opens the span when the command starts and ends it when the process exits, so it would arrive as
 *   one span as long as the process lived, in every p95 of commands. An app adds its own daemons as
 *   artisan names in `TELEMETRY_LONG_RUNNING_COMMANDS` (comma-separated, a trailing `*` matches a prefix).
 * - `receive <queue>` is a worker's poll of an empty queue, one every `block_for` seconds around the
 *   clock; the job itself is the `process <queue>` span. Dropping them here also saves the export
 *   (a flush with nothing to send makes no request).
 */
final class ScrubbingSpanExporter implements SpanExporterInterface
{
    public const string LONG_RUNNING_COMMANDS_ENV = 'TELEMETRY_LONG_RUNNING_COMMANDS';

    /**
     * @var list<string>
     */
    private const array LONG_RUNNING_COMMANDS = ['octane:*', 'horizon', 'horizon:*', 'queue:work', 'queue:listen', 'schedule:work'];

    private readonly string $longRunningCommands;

    /**
     * @param  list<string>|null  $longRunningCommands  artisan names; null reads them from the env
     */
    public function __construct(private readonly SpanExporterInterface $inner, ?array $longRunningCommands = null)
    {
        $this->longRunningCommands = self::pattern([
            ...self::LONG_RUNNING_COMMANDS,
            ...($longRunningCommands ?? Env::list(self::LONG_RUNNING_COMMANDS_ENV)),
        ]);
    }

    /**
     * @param  iterable<SpanDataInterface>  $batch
     * @return FutureInterface<bool>
     */
    public function export(iterable $batch, ?CancellationInterface $cancellation = null): FutureInterface
    {
        $kept = [];

        foreach ($batch as $span) {
            if (! $this->isNoise($span)) {
                $kept[] = new ScrubbedSpanData($span);
            }
        }

        if ($kept === []) {
            return new CompletedFuture(true);
        }

        return $this->inner->export($kept, $cancellation);
    }

    public function shutdown(?CancellationInterface $cancellation = null): bool
    {
        return $this->inner->shutdown($cancellation);
    }

    public function forceFlush(?CancellationInterface $cancellation = null): bool
    {
        return $this->inner->forceFlush($cancellation);
    }

    private function isNoise(SpanDataInterface $span): bool
    {
        $name = $span->getName();

        return preg_match($this->longRunningCommands, $name) === 1
            || ($span->getKind() === SpanKind::KIND_CONSUMER && str_starts_with($name, 'receive '));
    }

    /**
     * @param  list<string>  $commands
     */
    private static function pattern(array $commands): string
    {
        $alternatives = array_map(
            static fn (string $command): string => str_ends_with($command, '*')
                ? preg_quote(substr($command, 0, -1), '/').'.+'
                : preg_quote($command, '/'),
            array_values(array_unique($commands)),
        );

        return '/^Command ('.implode('|', $alternatives).')$/';
    }
}
