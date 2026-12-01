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
 * cooldown is over, one export probes the collector (half-open): it restarts the
 * cooldown before it sends, so other processes keep dropping meanwhile, and removes
 * the marker when the collector answers.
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

        if ($openedAt !== null && $this->isCooling($openedAt)) {
            // A dropped batch reports success: the exporter would log every drop otherwise.
            return new CompletedFuture(null);
        }

        if ($openedAt !== null) {
            // Half-open: claim the probe before the network call, which may take the full timeout.
            @touch($this->marker);
        }

        return $this->inner->send($payload, $cancellation)
            ->map(function (?string $response) use ($openedAt): ?string {
                if ($openedAt !== null) {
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
     * A marker from the future (the clock was stepped back after it was written) counts as expired, or
     * the breaker would stay open until the clock caught up.
     */
    private function isCooling(int $openedAt): bool
    {
        $age = time() - $openedAt;

        return $age >= 0 && $age < $this->cooldownSeconds;
    }
}
