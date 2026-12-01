<?php

declare(strict_types=1);

namespace Osddqd\LaravelTelemetry\Sentry;

use OpenTelemetry\API\Trace\Span;
use Osddqd\LaravelTelemetry\Scrub\Scrub;
use Sentry\Event;
use Sentry\EventHint;

/**
 * Sentry `before_send` hook (config/sentry.php, as an array callable that survives `config:cache`):
 * tags the event with the trace and span ids of the current OpenTelemetry span, so an error in Sentry
 * or GlitchTip leads to its trace, writes the event id onto that span (`sentry.event_id`), so the trace
 * leads back, and drops the query string of the failing request (signed-URL `signature=`, tokens),
 * which the SDK otherwise sends in full even with `send_default_pii` off.
 *
 * {@see ScrubSentryEvent} does the same and scrubs the rest of the event too.
 */
final class AttachTraceId
{
    public static function handle(Event $event, ?EventHint $hint = null): Event
    {
        self::tagTrace($event);
        self::scrubRequest($event);

        return $event;
    }

    /**
     * Drops the query string and these other fields of the event's request, and scrubs its URL.
     *
     * @internal
     */
    public static function scrubRequest(Event $event, string ...$drop): void
    {
        $request = $event->getRequest();

        if ($request === []) {
            return;
        }

        unset($request['query_string']);

        foreach ($drop as $field) {
            unset($request[$field]);
        }

        if (isset($request['url']) && is_string($request['url'])) {
            $request['url'] = Scrub::url($request['url']);
        }

        $event->setRequest($request);
    }

    /**
     * @internal
     */
    public static function tagTrace(Event $event): void
    {
        $span = Span::getCurrent();
        $context = $span->getContext();

        if (! $context->isValid()) {
            return;
        }

        $event->setTag('trace_id', $context->getTraceId());
        $event->setTag('span_id', $context->getSpanId());

        if ($span->isRecording()) {
            $span->setAttribute('sentry.event_id', (string) $event->getId());
        }
    }
}
