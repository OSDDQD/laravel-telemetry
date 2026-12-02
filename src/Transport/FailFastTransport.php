<?php

declare(strict_types=1);

namespace Osddqd\LaravelTelemetry\Transport;

use OpenTelemetry\API\Behavior\LogsMessagesTrait;
use OpenTelemetry\SDK\Common\Export\TransportInterface;
use OpenTelemetry\SDK\Common\Future\CancellationInterface;
use OpenTelemetry\SDK\Common\Future\CompletedFuture;
use OpenTelemetry\SDK\Common\Future\FutureInterface;
use RuntimeException;
use Throwable;

/**
 * Circuit breaker around an OTLP transport: after a failed export, every export
 * in the next `$cooldownSeconds` is dropped without touching the network. Once the
 * cooldown is over, one export probes the collector (half-open, see {@see claimProbe()})
 * and removes the marker when the collector answers.
 *
 * A failed export opens the breaker when the collector is down or refuses everything:
 * a network error or timeout, a 5xx, a 401, 403 or 404. A 400 or 413 is one malformed
 * or oversized batch from a collector that works, so it leaves the breaker as it was
 * (and a probe that gets one closes it); the error still reaches the exporter.
 *
 * The state is the mtime of a marker file, not a property. Under classic FrankenPHP or
 * PHP-FPM every request is a fresh PHP request, so only the filesystem outlives one.
 * Under Octane a worker keeps its transport, but it is one of many (the server's
 * threads, queue workers, the scheduler), and a property would give each of them its
 * own breaker and its own probe. The marker lives in the temp directory, which all
 * processes of one container share, one per collector and effective user.
 *
 * It says so when it changes state, in the SDK's diagnostics log: one warning when it opens and one info
 * line when a probe closes it, never one per dropped export. What it drops is counted per signal in
 * {@see ExportDrops}.
 *
 * @template CONTENT_TYPE of string
 *
 * @implements TransportInterface<CONTENT_TYPE>
 */
final class FailFastTransport implements TransportInterface
{
    use LogsMessagesTrait;

    /**
     * The statuses of a batch the collector refused for what it is, which the SDK's transport reports
     * as the code of a `RuntimeException`.
     */
    private const array PAYLOAD_ERRORS = [400, 413];

    /**
     * @param  TransportInterface<CONTENT_TYPE>  $inner
     */
    public function __construct(
        private readonly TransportInterface $inner,
        private readonly string $marker,
        private readonly int $cooldownSeconds,
        private readonly string $signal = 'unknown',
    ) {}

    public function contentType(): string
    {
        return $this->inner->contentType();
    }

    /**
     * @return FutureInterface<mixed> what the inner transport answers: the collector's response body or null
     */
    public function send(string $payload, ?CancellationInterface $cancellation = null): FutureInterface
    {
        $openedAt = $this->openedAt();
        $probe = false;

        if ($openedAt !== null) {
            $claim = $this->isCooling($openedAt) ? false : $this->claimProbe();

            if ($claim === false) {
                // A dropped batch reports success: the exporter would log every drop otherwise.
                ExportDrops::record($this->marker, $this->signal, strlen($payload));

                return new CompletedFuture(null);
            }

            $probe = $claim === true;
        }

        return $this->inner->send($payload, $cancellation)
            ->map(function (mixed $response) use ($probe): mixed {
                if ($probe) {
                    $this->close();
                }

                return $response;
            })
            ->catch(function (Throwable $e) use ($probe): never {
                if (! self::isPayloadError($e)) {
                    $this->open($e);
                } elseif ($probe) {
                    // The collector answered: it is up, only this batch was wrong.
                    $this->close();
                }

                throw $e;
            });
    }

    public function shutdown(?CancellationInterface $cancellation = null): bool
    {
        return $this->inner->shutdown($cancellation);
    }

    public function forceFlush(?CancellationInterface $cancellation = null): bool
    {
        return $this->inner->forceFlush($cancellation);
    }

    /**
     * Opens the breaker, or restarts its cooldown, and says so only when it was closed.
     */
    private function open(Throwable $e): void
    {
        $wasClosed = $this->openedAt() === null;
        @touch($this->marker);

        if ($wasClosed) {
            self::logWarning(sprintf(
                'OTLP export breaker opened (%s): exports are dropped for %d s, then one probe retries. Drops are counted by %s.',
                $e->getMessage(),
                $this->cooldownSeconds,
                ExportDrops::class,
            ));
        }
    }

    /**
     * Closes the breaker, and says so when this call is the one that removed the marker.
     */
    private function close(): void
    {
        if (@unlink($this->marker)) {
            self::logInfo(sprintf('OTLP export breaker closed: the collector answers again. Dropped so far: %s.', self::summary(ExportDrops::read($this->marker))));
        }
    }

    /**
     * @param  array<string, array{batches: int, bytes: int}>  $totals
     */
    private static function summary(array $totals): string
    {
        $parts = [];

        foreach ($totals as $signal => $count) {
            $parts[] = sprintf('%s %d exports (%d bytes)', $signal, $count['batches'], $count['bytes']);
        }

        return $parts === [] ? 'nothing' : implode(', ', $parts);
    }

    private static function isPayloadError(Throwable $e): bool
    {
        return $e instanceof RuntimeException && in_array($e->getCode(), self::PAYLOAD_ERRORS, true);
    }

    /**
     * When the breaker last opened, or null while it is closed. One stat: the call runs on every export.
     */
    private function openedAt(): ?int
    {
        // Long-running processes (Octane workers, queue workers, scheduler) would read a stale stat cache.
        clearstatcache(true, $this->marker);
        $openedAt = @filemtime($this->marker);

        return $openedAt === false ? null : $openedAt;
    }

    /**
     * Half-open: claims the probe before the network call, which may take the full timeout, under an
     * exclusive, non-blocking lock on the marker, and restarts the cooldown, so the callers that saw it
     * end at the same moment drop (they fail to take the lock, or find the marker fresh once they hold
     * it), and so does everyone else while the probe waits on the network. A marker that cannot be
     * opened for the lock (its permissions changed under the process), or a filesystem that refuses the
     * lock for another reason than a holder, gets the probe claimed without it.
     *
     * True when this call is the probe, false when another caller has it, null when the breaker closed
     * meanwhile (a probe that just succeeded removed the marker).
     */
    private function claimProbe(): ?bool
    {
        $handle = @fopen($this->marker, 'r');

        try {
            if ($handle !== false && ! flock($handle, LOCK_EX | LOCK_NB, $wouldBlock)) {
                if ($wouldBlock === 1) {
                    return false;
                }

                // The filesystem refuses the lock itself (an NFS temp directory wants a writable handle for an
                // exclusive one): without a lock, as for a marker that cannot be opened.
                fclose($handle);
                $handle = false;
            }

            // Another caller may have claimed between this one's first look and its lock.
            $openedAt = $this->openedAt();

            if ($openedAt === null) {
                return null;
            }

            if ($handle !== false && $this->isCooling($openedAt)) {
                return false;
            }

            @touch($this->marker);

            return true;
        } finally {
            if ($handle !== false) {
                fclose($handle); // releases the lock
            }
        }
    }

    /**
     * A marker from the future (the clock was stepped back after it was written) counts as expired, or
     * the breaker would stay open until the clock caught up.
     */
    private function isCooling(int $openedAt): bool
    {
        $age = time() - $openedAt;

        return $age >= 0 && $age < $this->cooldownSeconds;
    }
}
