<?php

declare(strict_types=1);

namespace Osddqd\LaravelTelemetry\Scrub;

/**
 * What the app never lets into a span, a log record or a Sentry event, whatever the collector
 * does later. The sources are the instrumentation's own: the server span carries the request's
 * query string (one-time tokens, signed-URL signatures), an outgoing call carries its full URL
 * (a partner's base URL can be a secret of its own), a cache event carries the key, and an
 * exception carries its message and its trace (a duplicate-key error quotes the value).
 */
final class Scrub
{
    public const string REDACTED = '<redacted>';

    /**
     * Attributes that are dropped whole, wherever they sit: the query string (the URL keeps its
     * path) and the exception's text with the trace, which repeats the message.
     */
    private const array DROPPED = ['url.query', 'exception.stacktrace'];

    /**
     * Cache events (`cache hit`, `cache miss`, `cache set`, `cache forget`) name the key, and a key
     * may hold an identifier of a session or a request. The collector counts them by name only.
     */
    private const array CACHE_EVENT_DROPPED = ['key', 'tags'];

    /**
     * An attribute with one of these in its name carries a secret, whatever the value looks like: a log
     * context of `session_token`, a flattened `wallet.signature`. The collector masks the same keys;
     * this does not wait for it. The short words count only as a whole part of the name (`user.pin`,
     * `otp_code`), not inside another word (`ping`, `design`, `author`).
     */
    private const string SECRET_NAME = '/password|passwd|secret|token|api[_-]?key|authorization|cookie|signature|bearer'
        .'|private[_-]?key|access[_-]?key|passphrase|credential|session[._-]?id|mnemonic|cvv|card[_-]?(?:number|no)'
        .'|(?:^|[._-])(?:otp|pin|sign|auth)(?:$|[._-])/i';

    /**
     * The user and password of a URL of any scheme (`redis://default:pass@redis:6379`), which a connection
     * error quotes. Only inside the authority: an `@` after the first `/` is part of the path.
     */
    private const string USERINFO = '~\b([a-z][a-z0-9+.\-]*://)[^\s/?#\'"`]*@~i';

    /**
     * A URL without its credentials, query string and fragment.
     */
    public static function url(string $url): string
    {
        $url = (string) preg_replace('/[?#].*$/s', '', $url);

        return (string) preg_replace(self::USERINFO, '$1', $url);
    }

    /**
     * Free text: an exception message, a log message or a status description.
     */
    public static function text(string $text): string
    {
        $text = (string) preg_replace(self::USERINFO, '$1', $text);

        // The query of a URL inside a sentence, up to the next space or quote.
        $text = (string) preg_replace('~(\bhttps?://[^\s?#\'"`]+)[?#][^\s\'"`]*~i', '$1', $text);

        // The statement of a QueryException with its bindings written into it. Laravel can mask them
        // (`mask_bindings_in_exception_messages` on the connection); this also covers a message built another way.
        $text = (string) preg_replace('/, SQL: .*\)/s', ')', $text);

        // The value of a unique key that was hit.
        $text = (string) preg_replace("/Duplicate entry '.*?' for key/s", "Duplicate entry '".self::REDACTED."' for key", $text);

        // The query of a relative URL (`GET /reset?token=…`), after a space, a quote or a bracket.
        $text = (string) preg_replace('~(^|[\s\'"`(])(/[^\s?#\'"`]*)[?#][^\s\'"`]+~', '$1$2', $text);

        // A value MySQL or MariaDB could not store or cast (`Incorrect datetime value: '…' for column`,
        // `Truncated incorrect DOUBLE value: '…'`). A quoted table or column name has no `value: ` before it.
        $text = (string) preg_replace("/(\bvalue: )'.*?'(?=\s+for\s|\s*\(|\s*,|\s*$)/s", "\$1'".self::REDACTED."'", $text);

        // The row PostgreSQL quotes for a key (`Key (email)=(john@doe.com) already exists`).
        $text = (string) preg_replace('/(\bkey \(.*?\)=\().*?(?=\)(?: already exists| is not present| is still referenced| conflicts with|\.?(?:\s|$)))/si', '$1'.self::REDACTED, $text);

        // A bearer token and a JWT, wherever they are quoted.
        $text = (string) preg_replace('~\b(bearer)\s+[a-z0-9\-._\~+/]+=*~i', '$1 '.self::REDACTED, $text);

        return (string) preg_replace('/\beyJ[\w-]+\.[\w-]+\.[\w-]*/', self::REDACTED, $text);
    }

    /**
     * @param  iterable<string, mixed>  $attributes
     * @return array<string, mixed>
     */
    public static function attributes(iterable $attributes, ?string $eventName = null): array
    {
        $clean = [];
        $dropped = self::DROPPED;

        if ($eventName !== null && str_starts_with($eventName, 'cache ')) {
            $dropped = [...$dropped, ...self::CACHE_EVENT_DROPPED];
        }

        foreach ($attributes as $name => $value) {
            if (in_array($name, $dropped, true)) {
                continue;
            }

            $clean[$name] = match (true) {
                self::isSecret((string) $name, $value) => self::REDACTED,
                $name === 'url.full' && is_string($value) => self::url($value),
                default => self::value($value),
            };
        }

        return $clean;
    }

    /**
     * Whether the value under this name is a secret. A number under a plural `tokens` counts them
     * (`gen_ai.usage.input_tokens`, `max_tokens`), so it stays; a `token` that is a number does not.
     */
    private static function isSecret(string $name, mixed $value): bool
    {
        if (preg_match(self::SECRET_NAME, $name) !== 1) {
            return false;
        }

        return ! ((is_int($value) || is_float($value)) && str_ends_with(strtolower($name), 'tokens'));
    }

    /**
     * A value at any depth: a log context arrives as one nested array unless the log watcher flattens it,
     * so a secret-named key or a URL can sit several levels down. Keys of a list are not names.
     */
    private static function value(mixed $value): mixed
    {
        if (is_string($value)) {
            return self::text($value);
        }

        if (! is_array($value)) {
            return $value;
        }

        $clean = [];

        foreach ($value as $key => $item) {
            $clean[$key] = is_string($key) && self::isSecret($key, $item) ? self::REDACTED : self::value($item);
        }

        return $clean;
    }
}
