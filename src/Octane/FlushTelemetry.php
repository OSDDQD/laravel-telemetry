<?php

declare(strict_types=1);

namespace Osddqd\LaravelTelemetry\Octane;

use OpenTelemetry\API\Globals;
use OpenTelemetry\API\Trace\Span;
use OpenTelemetry\API\Trace\StatusCode;
use OpenTelemetry\Context\Context;
use OpenTelemetry\SDK\Logs\LoggerProviderInterface;
use OpenTelemetry\SDK\Sdk;
use OpenTelemetry\SDK\Trace\TracerProviderInterface;
use Osddqd\LaravelTelemetry\Transport\FailFastTransport;
use Throwable;

/**
 * Octane's `OperationReleased`: FrankenPHP has finished with the request, task or tick (the response
 * is complete, the client is gone), and the worker is about to wait for the next one.
 *
 * It is not `RequestTerminated`. That one runs inside the request handler, and FrankenPHP's worker mode
 * does not end the response before the handler returns, whatever Symfony's `fastcgi_finish_request`
 * says: a flush there made the client wait for the collector, 500 ms when it was down.
 *
 * Two jobs, both because an Octane worker is one PHP process for a thousand requests:
 *
 * - Send what the request recorded. The SDK's batch processors have no timer: they flush when a
 *   batch is full or when the next span ends after the delay, so on a quiet worker the last
 *   request's spans would wait for the next one, minutes later, and for a worker that is recycled
 *   at `--max-requests` they would depend on a shutdown handler. A flush with nothing queued makes
 *   no request, and with a dead collector the breaker answers at once ({@see FailFastTransport}).
 * - Leave the context empty. A hook that did not run its post-hook (a fatal inside the request) would
 *   leave its span active, and the next request would start as its child, in a trace
 *   that never ends. Every scope still open now belongs to a finished request. Its span is ended
 *   first, as an error, so the crashed request's server span is sent and its children, which did
 *   end, are not orphans.
 */
final class FlushTelemetry
{
    private const int MAX_OPEN_SCOPES = 64;

    private const string LEFT_OPEN = 'Span left open when the request was released';

    public function handle(?object $event = null): void
    {
        try {
            if (Sdk::isDisabled()) {
                return;
            }

            self::closeOpenScopes();

            $traces = Globals::tracerProvider();

            if ($traces instanceof TracerProviderInterface) {
                $traces->forceFlush();
            }

            $logs = Globals::loggerProvider();

            if ($logs instanceof LoggerProviderInterface) {
                $logs->forceFlush();
            }
        } catch (Throwable) {
            // Telemetry never fails a request, and a failure here would reach this listener again
            // through `WorkerErrorOccurred`.
        }
    }

    private static function closeOpenScopes(): void
    {
        for ($i = 0; $i < self::MAX_OPEN_SCOPES; $i++) {
            $scope = Context::storage()->scope();

            if ($scope === null) {
                return;
            }

            $span = Span::fromContext($scope->context());

            if ($span->isRecording()) {
                $span->setStatus(StatusCode::STATUS_ERROR, self::LEFT_OPEN);
                $span->end();
            }

            $scope->detach();
        }
    }
}
