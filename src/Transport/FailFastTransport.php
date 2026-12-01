<?php

declare(strict_types=1);

namespace Osddqd\LaravelTelemetry\Transport;

use OpenTelemetry\SDK\Common\Export\TransportInterface;
use OpenTelemetry\SDK\Common\Future\CancellationInterface;
use OpenTelemetry\SDK\Common\Future\CompletedFuture;
use OpenTelemetry\SDK\Common\Future\FutureInterface;
use Throwable;

/**
 * Circuit breaker around an OTLP transport: after a failed export, every export
 * in the next `$cooldownSeconds` is dropped without touching the network. Once the
 * cooldown is over, one export probes the collector (half-open). It claims the probe
 * under an exclusive, non-blocking lock on the marker and restarts the cooldown
 * before it sends, so the callers that saw the cooldown end at the same moment drop
 * (they fail to take the lock, or find the marker fresh once they hold it), and so
 * does everyone else while the probe waits on the network. It removes the marker
 * when the collector answers. A marker that cannot be opened for the lock (its
 * permissions changed under the process) gets the probe claimed without it.
 *
 * Any failed export opens the breaker, not only a dead collector: a timeout, a 5xx,
 * and also a 4xx such as 400 or 413 for one malformed or oversized batch. One poison
 * batch therefore drops all telemetry of the container for one cooldown.
 *
 * The state is the mtime of a marker file, not a property. Under classic FrankenPHP or
 * PHP-FPM every request is a fresh PHP request, so only the filesystem outlives one.
 * Under Octane a worker keeps its transport, but it is one of many (the server's
 * threads, queue workers, the scheduler), and a property would give each of them its
 * own breaker and its own probe. The marker lives in the temp directory, which all
 * processes of one container share, one per collector and effective user.
 *
 * @template CONTENT_TYPE of string
 *
 * @implements TransportInterface<CONTENT_TYPE>
 */
final class FailFastTransport implements TransportInterface
{
    /**
     * @param  TransportInterface<CONTENT_TYPE>  $inner
     */
    public function __construct(
        private readonly TransportInterface $inner,
        private readonly string $marker,
        private readonly int $cooldownSeconds,
    ) {}

    public function contentType(): string
    {
        return $this->inner->contentType();
    }

    /**
     * @return FutureInterface<?string>
     */
    public function send(string $payload, ?CancellationInterface $cancellation = null): FutureInterface
    {
        $openedAt = $this->openedAt();
        $probe = false;

        if ($openedAt !== null) {
            $claim = $this->isCooling($openedAt) ? false : $this->claimProbe();

            if ($claim === false) {
                // A dropped batch reports success: the exporter would log every drop otherwise.
                return new CompletedFuture(null);
            }

            $probe = $claim === true;
        }

        return $this->inner->send($payload, $cancellation)
            ->map(function (?string $response) use ($probe): ?string {
                if ($probe) {
                    @unlink($this->marker);
                }

                return $response;
            })
            ->catch(function (Throwable $e): never {
                @touch($this->marker);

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
     * Half-open: claims the probe before the network call, which may take the full timeout. True when
     * this call is the probe, false when another caller has it, null when the breaker closed meanwhile
     * (a probe that just succeeded removed the marker).
     */
    private function claimProbe(): ?bool
    {
        $handle = @fopen($this->marker, 'r');

        if ($handle === false) {
            clearstatcache(true, $this->marker);

            if (! file_exists($this->marker)) {
                return null;
            }

            @touch($this->marker);

            return true;
        }

        try {
            if (! flock($handle, LOCK_EX | LOCK_NB)) {
                return false;
            }

            try {
                // Another caller may have claimed between this one's first look and its lock.
                $openedAt = $this->openedAt();

                if ($openedAt === null) {
                    return null;
                }

                if ($this->isCooling($openedAt)) {
                    return false;
                }

                @touch($this->marker);

                return true;
            } finally {
                flock($handle, LOCK_UN);
            }
        } finally {
            fclose($handle);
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
