<?php

declare(strict_types=1);

use Osddqd\LaravelTelemetry\Scrub\Scrub;

it('keeps the path of a URL and drops its query and fragment', function (string $url, string $clean) {
    expect(Scrub::url($url))->toBe($clean);
})->with([
    'launch token' => ['https://games.example/crash?t=0123456789abcdef', 'https://games.example/crash'],
    'fragment' => ['https://games.example/crash#frag', 'https://games.example/crash'],
    'both' => ['https://casino.example/wallet/v1/bet?a=1&b=2#x', 'https://casino.example/wallet/v1/bet'],
    'nothing to drop' => ['https://games.example/check/r1', 'https://games.example/check/r1'],
    'credentials' => ['https://user:pass@games.example/crash?t=1', 'https://games.example/crash'],
    'credentials of any scheme' => ['redis://default:pass@redis:6379', 'redis://redis:6379'],
    'an @ in the path, not in the host' => ['http://games.example/path@x', 'http://games.example/path@x'],
]);

it('drops the credentials of a URL inside a sentence, and leaves e-mail addresses alone', function () {
    expect(Scrub::text('Connection to redis://default:s3cret@redis:6379 refused, retried https://user:pw@api.example/v1 (mail ops@example.com about http://games.example/path@x)'))
        ->toBe('Connection to redis://redis:6379 refused, retried https://api.example/v1 (mail ops@example.com about http://games.example/path@x)');
});

it('drops the query of a URL inside a sentence and nothing around it', function () {
    expect(Scrub::text('Wallet call to https://casino.example/wallet/v1/bet?token=abc&k=v failed, see "https://x.example/p?q=1" too'))
        ->toBe('Wallet call to https://casino.example/wallet/v1/bet failed, see "https://x.example/p" too');
});

it('drops the statement of a query error, which carries its bindings', function () {
    $message = "SQLSTATE[HY000]: General error: 1205 Lock wait timeout exceeded (Connection: mariadb, Host: db, Port: 3306, Database: gs, SQL: update `game_sessions` set `session_token` = 'secret-token' where `id` = 7)";

    expect(Scrub::text($message))
        ->toBe('SQLSTATE[HY000]: General error: 1205 Lock wait timeout exceeded (Connection: mariadb, Host: db, Port: 3306, Database: gs)')
        ->not->toContain('secret-token');
});

it('hides the value of a unique key that was hit', function () {
    expect(Scrub::text("SQLSTATE[23000]: Integrity constraint violation: 1062 Duplicate entry 'tok-123' for key 'game_sessions_token_unique'"))
        ->toBe("SQLSTATE[23000]: Integrity constraint violation: 1062 Duplicate entry '<redacted>' for key 'game_sessions_token_unique'");
});

it('hides a credential or a quoted value in free text', function (string $text, string $clean) {
    expect(Scrub::text($text))->toBe($clean);
})->with([
    'a bearer token' => ['partner said 401 to Authorization: bearer abc.DEF-123_x= at /v1', 'partner said 401 to Authorization: bearer <redacted> at /v1'],
    'a JWT' => ['rejected eyJhbGciOiJIUzI1NiJ9.eyJzdWIiOiIxIn0.c2lnbmF0dXJl as expired', 'rejected <redacted> as expired'],
    'the query of a relative URL' => ['GET /reset?token=abc failed', 'GET /reset failed'],
    'a quoted relative URL' => ['redirect to "/login?next=%2Fwallet#top" refused', 'redirect to "/login" refused'],
    'a MySQL value for a column' => [
        "SQLSTATE[22007]: Invalid datetime format: 1292 Incorrect datetime value: 'john@doe.com' for column `gs`.`users`.`born_at` at row 1",
        "SQLSTATE[22007]: Invalid datetime format: 1292 Incorrect datetime value: '<redacted>' for column `gs`.`users`.`born_at` at row 1",
    ],
    'a MySQL value of a cast' => [
        "SQLSTATE[22007]: Invalid datetime format: 1292 Truncated incorrect DOUBLE value: 'tok-123' (Connection: mysql, Host: db, SQL: select 1)",
        "SQLSTATE[22007]: Invalid datetime format: 1292 Truncated incorrect DOUBLE value: '<redacted>' (Connection: mysql, Host: db)",
    ],
    'a PostgreSQL unique key' => [
        "SQLSTATE[23505]: Unique violation: 7 ERROR:  duplicate key value violates unique constraint \"users_email_unique\"\nDETAIL:  Key (email)=(john@doe.com) already exists.",
        "SQLSTATE[23505]: Unique violation: 7 ERROR:  duplicate key value violates unique constraint \"users_email_unique\"\nDETAIL:  Key (email)=(<redacted>) already exists.",
    ],
    'a PostgreSQL foreign key' => [
        'DETAIL:  Key (user_id, wallet)=(42, w-(1)) is not present in table "users".',
        'DETAIL:  Key (user_id, wallet)=(<redacted>) is not present in table "users".',
    ],
    'a PostgreSQL exclusion, both rows' => [
        'Key (period)=([2020,2021)) conflicts with existing key (period)=([2020,2022)).',
        'Key (period)=(<redacted>) conflicts with existing key (period)=(<redacted>).',
    ],
    'an upper-case scheme' => ['call to HTTPS://user:pw@C.EXAMPLE/w?token=x failed', 'call to HTTPS://C.EXAMPLE/w failed'],
    'the query of a URL of another scheme' => ['connect to postgres://db:5432/app?password=s3cret failed', 'connect to postgres://db:5432/app failed'],
    'an upper-case bearer after a tab' => ["Authorization:\tBEARER abc", "Authorization:\tBEARER <redacted>"],
]);

it('keeps the names of tables, columns and paths in free text', function (string $text) {
    expect(Scrub::text($text))->toBe($text);
})->with([
    "SQLSTATE[42S22]: Column not found: 1054 Unknown column 'foo' in 'field list'",
    "SQLSTATE[42S02]: Base table or view not found: 1146 Table 'gs.t' doesn't exist",
    'is it /reset?',
    'the Authorization header is missing',
    '#0 /app/app/Foo.php(12): Foo->bar()',
]);

it('leaves an ordinary message as it is', function () {
    expect(Scrub::text('Session balance memory unavailable'))->toBe('Session balance memory unavailable');
});

it('cleans attributes: no query, no trace, scrubbed URL and text', function () {
    $clean = Scrub::attributes([
        'url.query' => 't=secret',
        'url.full' => 'https://games.example/crash?t=secret',
        'url.path' => '/crash',
        'exception.type' => 'RuntimeException',
        'exception.message' => 'call to https://c.example/w?token=x failed',
        'exception.stacktrace' => "RuntimeException: call to https://c.example/w?token=x failed\n#0 /app/x.php",
        'http.response.status_code' => 500,
        'list' => ['https://c.example/w?token=x', 7],
    ]);

    expect($clean)->toBe([
        'url.full' => 'https://games.example/crash',
        'url.path' => '/crash',
        'exception.type' => 'RuntimeException',
        'exception.message' => 'call to https://c.example/w failed',
        'http.response.status_code' => 500,
        'list' => ['https://c.example/w', 7],
    ]);
});

it('drops the key and tags of a cache event, and only of a cache event', function () {
    $attributes = ['key' => 'game-session-balance:7', 'tags' => '[]', 'expires_in_seconds' => 60];

    expect(Scrub::attributes($attributes, 'cache set'))->toBe(['expires_in_seconds' => 60])
        ->and(Scrub::attributes($attributes, 'cache hit'))->toBe(['expires_in_seconds' => 60])
        ->and(Scrub::attributes($attributes, 'exception'))->toBe($attributes)
        ->and(Scrub::attributes($attributes))->toBe($attributes);
});

it('masks the value of an attribute named like a secret, whatever the value', function (string $name) {
    expect(Scrub::attributes([$name => 'value']))->toBe([$name => '<redacted>']);
})->with([
    'session_token', 'wallet.signature', 'user.password', 'Authorization', 'api-key',
    'wallet.private_key', 'aws.access-key', 'gpg.passphrase', 'db.credentials', 'session.id',
    'wallet.mnemonic', 'card.cvv', 'card_number', 'cardNo',
    'otp', 'user.otp_code', 'user.pin', 'request.sign', 'x-auth-scheme', 'auth',
]);

it('keeps an attribute whose name only contains a secret word inside another word', function (string $name) {
    expect(Scrub::attributes([$name => 'value']))->toBe([$name => 'value']);
})->with([
    'messaging.destination.name', 'game', 'design', 'task.assigned', 'ping', 'order.shipping', 'author', 'pinned', 'signal',
]);

it('decides a name again for every value: a count of tokens stays, a string under the same name does not', function () {
    expect(Scrub::attributes(['max_tokens' => 100]))->toBe(['max_tokens' => 100])
        ->and(Scrub::attributes(['max_tokens' => 'abc']))->toBe(['max_tokens' => '<redacted>'])
        ->and(Scrub::attributes(['max_tokens' => 100, 'game' => 'crash']))->toBe(['max_tokens' => 100, 'game' => 'crash'])
        ->and(Scrub::attributes(['game' => ['password' => 'x']]))->toBe(['game' => ['password' => '<redacted>']]);
});

it('keeps a count of tokens, and masks a token that is a number', function () {
    expect(Scrub::attributes([
        'gen_ai.usage.input_tokens' => 1234,
        'max_tokens' => 100,
        'token' => 123456,
        'session_token' => 'x',
        'personal_access_tokens' => 'x',
    ]))->toBe([
        'gen_ai.usage.input_tokens' => 1234,
        'max_tokens' => 100,
        'token' => '<redacted>',
        'session_token' => '<redacted>',
        'personal_access_tokens' => '<redacted>',
    ]);
});

it('cleans nested values: a secret-named key and text at any depth', function () {
    // auto-laravel's log watcher without OTEL_PHP_LARAVEL_LOG_ATTRIBUTES_FLATTEN: the whole context in one attribute.
    $clean = Scrub::attributes([
        'context' => [
            'user' => ['id' => 7, 'password' => 'hunter2'],
            'request' => ['url' => 'https://c.example/w?token=x', 'headers' => ['authorization' => ['Basic abc']]],
            'urls' => ['https://c.example/w?token=x', 7],
        ],
    ]);

    expect($clean)->toBe([
        'context' => [
            'user' => ['id' => 7, 'password' => '<redacted>'],
            'request' => ['url' => 'https://c.example/w', 'headers' => ['authorization' => '<redacted>']],
            'urls' => ['https://c.example/w', 7],
        ],
    ]);
});

it('masks the extra names the app lists in TELEMETRY_SECRET_NAMES, taken literally and in any case', function () {
    $clean = withEnv(['TELEMETRY_SECRET_NAMES' => ' x-partner-sig , Wallet.Seed ,a.b*c'], function (): array {
        Scrub::reset();

        try {
            return Scrub::attributes([
                'http.request.header.x-partner-sig' => 'v',
                'wallet.seed' => 'v',
                'a.b*c.d' => 'v',
                'abbc' => 'v',
                'game' => 'crash',
                'session_token' => 'v',
            ]);
        } finally {
            Scrub::reset();
        }
    });

    expect($clean)->toBe([
        'http.request.header.x-partner-sig' => '<redacted>',
        'wallet.seed' => '<redacted>',
        'a.b*c.d' => '<redacted>',
        'abbc' => 'v',
        'game' => 'crash',
        'session_token' => '<redacted>',
    ]);
});

it('masks the path segment of a secret-named route parameter, in url.path and in url.full', function (string $route, string $path, string $masked) {
    expect(Scrub::attributes([
        'http.route' => $route,
        'url.path' => $path,
        'url.full' => 'https://user:pw@app.example/'.ltrim($path, '/').'?expires=1',
    ]))->toBe([
        'http.route' => $route,
        'url.path' => $masked,
        'url.full' => 'https://app.example/'.ltrim($masked, '/'),
    ]);
})->with([
    'a token' => ['reset/{token}', '/reset/abc123', '/reset/<redacted>'],
    'an optional one' => ['invite/{token?}', '/invite/abc', '/invite/<redacted>'],
    'part of a segment' => ['files/{id}/file-{signature}.zip', '/files/7/file-deadbeef.zip', '/files/7/<redacted>'],
    'a bound field' => ['wallets/{wallet}/keys/{privateKey:hash}', '/wallets/w1/keys/k9', '/wallets/w1/keys/<redacted>'],
    'a path without its leading slash' => ['reset/{token}', 'reset/abc123', 'reset/<redacted>'],
    'a trailing slash the router ignores' => ['reset/{token}', '/reset/abc123/', '/reset/<redacted>/'],
    'the base path of an app in a subdirectory' => ['reset/{token}', '/shop/reset/abc123', '/shop/reset/<redacted>'],
]);

it('leaves the path alone when no parameter is a secret or the path does not line up with the route', function (string $route, string $path) {
    $attributes = ['http.route' => $route, 'url.path' => $path, 'url.full' => "https://app.example{$path}"];

    expect(Scrub::attributes($attributes))->toBe($attributes);
})->with([
    'no secret parameter' => ['orders/{order}', '/orders/42'],
    'an optional one left out' => ['invite/{token?}', '/invite'],
    'a parameter across segments' => ['docs/{token}', '/docs/a/b'],
    'a parameter across segments, with no literal to line up' => ['{token}', '/a/b'],
    'the root of an optional one' => ['{token?}', '/'],
]);

it('keeps only the operation of a Redis script, whose arguments carry whole queue payloads', function (string $operation) {
    expect(Scrub::attributes([
        'db.system.name' => 'redis',
        'db.operation.name' => $operation,
        'db.query.text' => $operation.' "return redis.call(\'rpush\', KEYS[1], ARGV[1])" 1 queues:default {"uuid":"1","data":{"command":"O:13:\"App\\\\Jobs\\\\Pay\":1:{s:4:\"card\";s:4:\"4111\";}"}}',
    ]))->toBe([
        'db.system.name' => 'redis',
        'db.operation.name' => $operation,
        'db.query.text' => $operation,
    ]);
})->with(['EVAL', 'EVALSHA', 'evalsha']);

it('keeps only the operation and the key of a Redis command that removes a value', function () {
    expect(Scrub::attributes([
        'db.system.name' => 'redis',
        'db.operation.name' => 'ZREM',
        'db.query.text' => 'ZREM queues:default:reserved {"uuid":"1","data":{"command":"O:13:\"App\\\\Jobs\\\\Pay\":1:{s:4:\"card\";s:4:\"4111\";}"}}',
    ]))->toBe([
        'db.system.name' => 'redis',
        'db.operation.name' => 'ZREM',
        'db.query.text' => 'ZREM queues:default:reserved',
    ]);
});

it('keeps the text of other Redis commands and of a script on another database', function (array $attributes) {
    expect(Scrub::attributes($attributes))->toBe($attributes);
})->with([
    'a Redis read' => [['db.system.name' => 'redis', 'db.operation.name' => 'GET', 'db.query.text' => 'GET cache:orders']],
    'not Redis' => [['db.system.name' => 'mysql', 'db.operation.name' => 'EVAL', 'db.query.text' => 'EVAL x']],
]);

it('keeps the operation and the shape of the first key of a Redis command, not its ids or values', function (string $text, string $expected) {
    expect(Scrub::attributes([
        'db.system.name' => 'redis',
        'db.operation.name' => explode(' ', $text)[0],
        'db.query.text' => $text,
    ])['db.query.text'])->toBe($expected);
})->with([
    'a key with ids' => ['HGET avocado-database-games:bank:balances 42', 'HGET avocado-database-games:bank:balances'],
    'an id inside a part' => ['GET avocado-cache-user_42:balance', 'GET avocado-cache-user_?:balance'],
    'a uuid' => ['GET session:550e8400-e29b-41d4-a716-446655440000', 'GET session:?-?-?-?-?'],
    'a hash of letters only' => ['GET tag:deadbeefcafe:entries', 'GET tag:?:entries'],
    'an e-mail' => ['INCR login|john@example.com', 'INCR login|?.com'],
    'an ip' => ['INCR throttle:10.0.0.1', 'INCR throttle:?.?.?.?'],
    'a long part' => ['GET cache:averyveryverylongnamethatgoesonandon', 'GET cache:?'],
    'several keys' => ['MGET cache:a cache:b', 'MGET cache:a'],
    'no arguments' => ['PING', 'PING'],
    'a pipeline' => ['PIPELINE Callable', 'PIPELINE Callable'],
]);
