<?php

declare(strict_types=1);

namespace Osddqd\LaravelTelemetry\Sentry;

use Osddqd\LaravelTelemetry\Scrub\Scrub;
use Sentry\Breadcrumb;
use Sentry\Event;
use Sentry\EventHint;
use Sentry\Stacktrace;
use Stringable;

/**
 * Sentry's `before_send` and `before_breadcrumb` (config/sentry.php, as array callables that survive
 * `config:cache`): what leaves for Sentry or GlitchTip goes through {@see Scrub}, and an error carries
 * the id of the trace it happened in, so the error leads to the trace.
 *
 * Meant for an SDK set up for errors only: no request body (`max_request_body_size`), no
 * `send_default_pii`, no tracing, no HTTP-client breadcrumbs. What it still sends of the request is
 * the URL with its query string (a one-time token, a signed link) and the headers it does not know
 * as secret (a partner's `X-Signature`), so both go, with the cookies and the body. The local
 * variables of the stack frames (a password argument, a decrypted payload) go too, and the extra
 * data, the contexts and the message parameters are scrubbed like span attributes.
 */
final class ScrubSentryEvent
{
    public static function handle(Event $event, ?EventHint $hint = null): Event
    {
        AttachTraceId::tagTrace($event);

        $request = $event->getRequest();

        if ($request !== []) {
            unset($request['query_string'], $request['headers'], $request['cookies'], $request['data']);

            if (isset($request['url']) && is_string($request['url'])) {
                $request['url'] = Scrub::url($request['url']);
            }

            $event->setRequest($request);
        }

        foreach ($event->getExceptions() as $exception) {
            $exception->setValue(Scrub::text($exception->getValue()));
            self::dropVars($exception->getStacktrace());
        }

        self::dropVars($event->getStacktrace());

        $message = $event->getMessage();

        if ($message !== null) {
            $formatted = $event->getMessageFormatted();
            $params = array_map(self::param(...), $event->getMessageParams());
            $event->setMessage(Scrub::text($message), $params, $formatted === null ? null : Scrub::text($formatted));
        }

        $event->setExtra(Scrub::attributes($event->getExtra()));

        foreach ($event->getContexts() as $name => $context) {
            $event->setContext($name, Scrub::attributes($context));
        }

        return $event;
    }

    /**
     * A message parameter, as the string it is declared to be. Whatever the caller passed arrives here,
     * and `vsprintf()` would turn it into a string anyway.
     */
    private static function param(mixed $param): string
    {
        return match (true) {
            is_string($param), $param instanceof Stringable => Scrub::text((string) $param),
            is_scalar($param), $param === null => (string) $param,
            default => get_debug_type($param),
        };
    }

    private static function dropVars(?Stacktrace $stacktrace): void
    {
        foreach ($stacktrace?->getFrames() ?? [] as $frame) {
            $frame->setVars([]);
        }
    }

    public static function breadcrumb(Breadcrumb $breadcrumb): Breadcrumb
    {
        $message = $breadcrumb->getMessage();

        if ($message !== null) {
            $breadcrumb = $breadcrumb->withMessage(Scrub::text($message));
        }

        $metadata = $breadcrumb->getMetadata();
        $clean = Scrub::attributes($metadata);

        foreach (array_keys($metadata) as $name) {
            $breadcrumb = array_key_exists($name, $clean)
                ? $breadcrumb->withMetadata((string) $name, $clean[$name])
                : $breadcrumb->withoutMetadata((string) $name);
        }

        return $breadcrumb;
    }
}
