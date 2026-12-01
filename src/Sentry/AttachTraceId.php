<?php

declare(strict_types=1);

namespace Osddqd\LaravelTelemetry\Sentry;

use OpenTelemetry\API\Trace\Span;
use Osddqd\LaravelTelemetry\Scrub\Scrub;
use Sentry\Event;
use Sentry\EventHint;

/**
 * Sentry `before_send` hook (config/sentry.php, as an array callable that survives `config:cache`):
 * tags the event with the trace id of the current OpenTelemetry span, so an error in Sentry or
 * GlitchTip leads to its trace, and drops the query string of the failing request (signed-URL
 * `signature=`, tokens), which the SDK otherwise sends in full even with `send_default_pii` off.
 *
 * {@see ScrubSentryEvent} does the same and scrubs the rest of the event too.
 */
final class AttachTraceId
{
    public static function handle(Event $event, ?EventHint $hint = null): Event
    {
        self::tagTrace($event);

        $request = $event->getRequest();

        if ($request !== []) {
            unset($request['query_string']);

            if (isset($request['url']) && is_string($request['url'])) {
                $request['url'] = Scrub::url($request['url']);
            }

            $event->setRequest($request);
        }

        return $event;
    }

    /**
     * @internal
     */
    public static function tagTrace(Event $event): void
    {
        $context = Span::getCurrent()->getContext();

        if ($context->isValid()) {
            $event->setTag('trace_id', $context->getTraceId());
        }
    }
}
