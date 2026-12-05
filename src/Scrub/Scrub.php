<?php

declare(strict_types=1);

namespace Osddqd\LaravelTelemetry\Scrub;

use Osddqd\LaravelTelemetry\Support\Env;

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
     * The app's own secret name fragments, comma-separated, matched literally and in any case on top
     * of {@see SECRET_NAME} (`x-partner-sig,wallet.seed`).
     */
    public const string SECRET_NAMES_ENV = 'TELEMETRY_SECRET_NAMES';

    /**
     * Attributes that are dropped whole, wherever they sit: the query string (the URL keeps its
     * path) and the exception's text with the trace, which repeats the message.
     */
    private const array DROPPED = ['url.query' => true, 'exception.stacktrace' => true];

    /**
     * Cache events (`cache hit`, `cache miss`, `cache set`, `cache forget`) name the key, and a key
     * may hold an identifier of a session or a request. The collector counts them by name only.
     */
    private const array CACHE_EVENT_DROPPED = [...self::DROPPED, 'key' => true, 'tags' => true];

    /**
     * An attribute with one of these in its name carries a secret, whatever the value looks like: a log
     * context of `session_token`, a flattened `wallet.signature`. The collector masks the same keys;
     * this does not wait for it. The short words count only as a whole part of the name (`user.pin`,
     * `otp_code`), not inside another word (`ping`, `design`, `author`).
     */
    private const string SECRET_NAME = 'password|passwd|secret|token|api[_-]?key|authorization|cookie|signature|bearer'
        .'|private[_-]?key|access[_-]?key|passphrase|credential|session[._-]?id|mnemonic|cvv|card[_-]?(?:number|no)'
        .'|(?:^|[._-])(?:otp|pin|sign|auth)(?:$|[._-])';

    /**
     * The user and password of a URL of any scheme (`redis://default:pass@redis:6379`), which a connection
     * error quotes. Only inside the authority: an `@` after the first `/` is part of the path.
     */
    private const string USERINFO = '~\b([a-z][a-z0-9+.\-]*://)[^\s/?#\'"`]*@~i';

    /**
     * Everything a rule of {@see text()} looks for. A text with none of them, which is most texts, is
     * left after one scan instead of one per rule.
     */
    private const string ANCHORS = '~://|[?#]|, SQL: |Duplicate entry \'|value: \'|key \(|bearer|eyJ~i';

    private const array REDIS_SCRIPTS = ['EVAL', 'EVALSHA'];

    /**
     * A part of a Redis key between separators (`:`, `|`, `/`, `.`, `,`, `=`, `-`, `_`).
     */
    private const string REDIS_KEY_PART = '~[^:|/.,=\-_\s]+~';

    private const int SECRET_NAMES_REMEMBERED = 2048;

    /**
     * @var array<string, bool>
     */
    private static array $secretNames = [];

    /**
     * {@see SECRET_NAME} with the app's fragments, built once per process.
     */
    private static ?string $secretNamePattern = null;

    /**
     * Forgets the name decisions and the app's fragments, so the env is read again.
     *
     * @internal
     */
    public static function reset(): void
    {
        self::$secretNames = [];
        self::$secretNamePattern = null;
    }

    /**
     * A URL without its credentials, query string and fragment.
     */
    public static function url(string $url): string
    {
        $url = (string) preg_replace('/[?#].*$/s', '', $url);

        return str_contains($url, '@') ? (string) preg_replace(self::USERINFO, '$1', $url) : $url;
    }

    /**
     * Free text: an exception message, a log message or a status description.
     *
     * A rule runs only when its literal anchor is in the text ({@see ANCHORS}).
     */
    public static function text(string $text): string
    {
        if (preg_match(self::ANCHORS, $text) !== 1) {
            return $text;
        }

        $query = str_contains($text, '?') || str_contains($text, '#');

        if (str_contains($text, '://')) {
            if (str_contains($text, '@')) {
                $text = (string) preg_replace(self::USERINFO, '$1', $text);
            }

            // The query of a URL of any scheme inside a sentence (`postgres://db/app?password=…`), up to
            // the next space or quote.
            if ($query) {
                $text = (string) preg_replace('~(\b[a-z][a-z0-9+.\-]*://[^\s?#\'"`]+)[?#][^\s\'"`]*~i', '$1', $text);
            }
        }

        // The statement of a QueryException with its bindings written into it. Laravel can mask them
        // (`mask_bindings_in_exception_messages` on the connection); this also covers a message built another way.
        if (str_contains($text, ', SQL: ')) {
            $text = (string) preg_replace('/, SQL: .*\)/s', ')', $text);
        }

        // The value of a unique key that was hit.
        if (str_contains($text, "Duplicate entry '")) {
            $text = (string) preg_replace("/Duplicate entry '.*?' for key/s", "Duplicate entry '".self::REDACTED."' for key", $text);
        }

        // The query of a relative URL (`GET /reset?token=…`), after a space, a quote or a bracket.
        if ($query && str_contains($text, '/')) {
            $text = (string) preg_replace('~(^|[\s\'"`(])(/[^\s?#\'"`]*)[?#][^\s\'"`]+~', '$1$2', $text);
        }

        // A value MySQL or MariaDB could not store or cast (`Incorrect datetime value: '…' for column`,
        // `Truncated incorrect DOUBLE value: '…'`). A quoted table or column name has no `value: ` before it.
        if (str_contains($text, "value: '")) {
            $text = (string) preg_replace("/(\bvalue: )'.*?'(?=\s+for\s|\s*\(|\s*,|\s*$)/s", "\$1'".self::REDACTED."'", $text);
        }

        // The row PostgreSQL quotes for a key (`Key (email)=(john@doe.com) already exists`).
        if (stripos($text, 'key (') !== false) {
            $text = (string) preg_replace('/(\bkey \(.*?\)=\().*?(?=\)(?: already exists| is not present| is still referenced| conflicts with|\.?(?:\s|$)))/si', '$1'.self::REDACTED, $text);
        }

        // A bearer token and a JWT, wherever they are quoted.
        if (stripos($text, 'bearer') !== false) {
            $text = (string) preg_replace('~\b(bearer)\s+[a-z0-9\-._\~+/]+=*~i', '$1 '.self::REDACTED, $text);
        }

        if (str_contains($text, 'eyJ')) {
            $text = (string) preg_replace('/\beyJ[\w-]+\.[\w-]+\.[\w-]*/', self::REDACTED, $text);
        }

        return $text;
    }

    /**
     * @param  iterable<string, mixed>  $attributes
     * @return array<string, mixed>
     */
    public static function attributes(iterable $attributes, ?string $eventName = null): array
    {
        $clean = [];
        $dropped = $eventName !== null && str_starts_with($eventName, 'cache ') ? self::CACHE_EVENT_DROPPED : self::DROPPED;

        foreach ($attributes as $name => $value) {
            if (isset($dropped[$name])) {
                continue;
            }

            $clean[$name] = match (true) {
                self::isSecret((string) $name, $value) => self::REDACTED,
                is_string($value) => $name === 'url.full' ? self::url($value) : self::text($value),
                is_array($value) => self::value($value),
                default => $value,
            };
        }

        if (isset($clean['http.route'], $clean['url.path'])) {
            self::maskRouteParameters($clean);
        }

        $operation = $clean['db.operation.name'] ?? null;

        if (isset($clean['db.query.text']) && is_string($operation) && ($clean['db.system.name'] ?? null) === 'redis') {
            self::trimRedisCommand($clean, $operation);
        }

        return $clean;
    }

    /**
     * auto-laravel writes arguments of Redis commands into the query text: every one for a script (the
     * queue's scripts carry each job's whole payload), a stored value for some (`ZREM <queue>:reserved
     * <the job's payload>`). A script keeps only its operation; any other command its operation and the
     * shape of its first key ({@see redisKeyShape()}), which is also what the collector groups by.
     *
     * @param  array<string, mixed>  $clean
     */
    private static function trimRedisCommand(array &$clean, string $operation): void
    {
        if (in_array(strtoupper($operation), self::REDIS_SCRIPTS, true)) {
            $clean['db.query.text'] = $operation;

            return;
        }

        if (! is_string($clean['db.query.text'])) {
            return;
        }

        $parts = explode(' ', $clean['db.query.text'], 3);
        $clean['db.query.text'] = isset($parts[1]) && $parts[1] !== ''
            ? $parts[0].' '.self::redisKeyShape($parts[1])
            : $parts[0];
    }

    /**
     * A Redis key with its variable parts as `?`: a part with a digit or an `@` (ids, timestamps, IPs,
     * UUIDs, e-mails), a hex run of 8 or more (hashes) and anything over 24 characters. A key can name a
     * session, a user or a request, as a cache key can, and its ids would make a new series per value.
     * `cache:user_42:balance` reads `cache:user_?:balance`.
     */
    public static function redisKeyShape(string $key): string
    {
        return (string) preg_replace_callback(
            self::REDIS_KEY_PART,
            static fn (array $part): string => preg_match('/[0-9@]/', $part[0]) === 1
                || strlen($part[0]) > 24
                || preg_match('/^[0-9a-f]{8,}$/i', $part[0]) === 1 ? '?' : $part[0],
            $key,
        );
    }

    /**
     * A route parameter named like a secret (`reset/{token}`, `file-{signature}.zip`) puts the secret
     * in the path. The path segment at its index is masked in `url.path` and in the path of `url.full`,
     * each only when it has as many segments as the route: a parameter that spans segments, or an
     * optional one left out, leaves that path alone.
     *
     * @param  array<string, mixed>  $clean
     */
    private static function maskRouteParameters(array &$clean): void
    {
        $route = $clean['http.route'];

        if (! is_string($route) || ! str_contains($route, '{')) {
            return;
        }

        $segments = explode('/', ltrim($route, '/'));
        $secret = [];

        foreach ($segments as $index => $segment) {
            preg_match_all('/\{(\w+)(?::\w+)?\??\}/', $segment, $parameters);

            foreach ($parameters[1] as $parameter) {
                if (self::isSecretName($parameter)) {
                    $secret[] = $index;
                    break;
                }
            }
        }

        if ($secret === []) {
            return;
        }

        if (is_string($clean['url.path'])) {
            $clean['url.path'] = self::maskSegments($clean['url.path'], $segments, $secret);
        }

        $full = $clean['url.full'] ?? null;

        if (is_string($full) && preg_match('~^([a-z][a-z0-9+.\-]*://[^/?#]*)(/[^?#]*)?(.*)$~is', $full, $parts) === 1) {
            $clean['url.full'] = $parts[1].self::maskSegments($parts[2], $segments, $secret).$parts[3];
        }
    }

    /**
     * The route lines up with the end of the path: the router ignores a trailing slash that the path
     * keeps, and an app served from a subdirectory has its base path in front. A path longer than the
     * route lines up only when the route's literal segments match the path's at that offset.
     *
     * @param  list<string>  $route  the route's segments
     * @param  list<int>  $indices
     */
    private static function maskSegments(string $path, array $route, array $indices): string
    {
        $trimmed = rtrim($path, '/');
        $segments = explode('/', ltrim($trimmed, '/'));
        $offset = count($segments) - count($route);

        if ($offset < 0) {
            return $path;
        }

        if ($offset > 0) {
            $literals = array_filter($route, static fn (string $segment): bool => ! str_contains($segment, '{'));

            if ($literals === []) {
                return $path;
            }

            foreach ($literals as $index => $literal) {
                if (rawurldecode($segments[$offset + $index]) !== $literal) {
                    return $path;
                }
            }
        }

        $masked = false;

        foreach ($indices as $index) {
            if ($segments[$offset + $index] !== '') {
                $segments[$offset + $index] = self::REDACTED;
                $masked = true;
            }
        }

        if (! $masked) {
            return $path;
        }

        return (str_starts_with($path, '/') ? '/' : '').implode('/', $segments).substr($path, strlen($trimmed));
    }

    /**
     * Whether the value under this name is a secret. A number under a plural `tokens` counts them
     * (`gen_ai.usage.input_tokens`, `max_tokens`), so it stays; a `token` that is a number does not.
     */
    private static function isSecret(string $name, mixed $value): bool
    {
        return self::isSecretName($name)
            && ! ((is_int($value) || is_float($value)) && str_ends_with(strtolower($name), 'tokens'));
    }

    /**
     * The name half of the decision, once per name: a process sees the same few hundred attribute names
     * again and again. The memo is bounded for a worker that meets names without end (dynamic log keys).
     */
    private static function isSecretName(string $name): bool
    {
        if (isset(self::$secretNames[$name])) {
            return self::$secretNames[$name];
        }

        if (count(self::$secretNames) >= self::SECRET_NAMES_REMEMBERED) {
            self::$secretNames = [];
        }

        return self::$secretNames[$name] = preg_match(self::$secretNamePattern ??= self::secretNamePattern(), $name) === 1;
    }

    private static function secretNamePattern(): string
    {
        $extra = array_map(static fn (string $fragment): string => preg_quote($fragment, '/'), Env::list(self::SECRET_NAMES_ENV));

        return '/'.implode('|', [self::SECRET_NAME, ...$extra]).'/i';
    }

    /**
     * A value at any depth: a log context arrives as one nested array unless the log watcher flattens it,
     * and a log body can be an array too, so a secret-named key or a URL can sit several levels down.
     * Keys of a list are not names.
     */
    public static function value(mixed $value): mixed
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
