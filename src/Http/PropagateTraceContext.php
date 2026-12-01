<?php

declare(strict_types=1);

namespace Osddqd\LaravelTelemetry\Http;

use OpenTelemetry\API\Globals;
use Psr\Http\Message\RequestInterface;

/**
 * A global request middleware of Laravel's HTTP client (`Http::`): a request to one of the app's own
 * services gets the trace context headers (`traceparent`), so the service's spans join the caller's
 * trace. auto-laravel adds them to queue payloads and responses only, never to an outgoing request.
 *
 * Only the hosts in `TELEMETRY_PROPAGATE_HOSTS` get them (`api.example.com`, or `*.example.com` for
 * any subdomain): a partner's API has no use for the trace id and would log it. The context is the
 * current one, and auto-laravel does not activate its client span, so the downstream server span is
 * a sibling of that client span, under the same parent.
 */
final class PropagateTraceContext
{
    public const string HOSTS_ENV = 'TELEMETRY_PROPAGATE_HOSTS';

    private readonly string $hosts;

    /**
     * Only a leading `*.` is a wildcard: a `*` anywhere else is literal, so `*` or `api.*` cannot let
     * the trace context out to every host.
     *
     * @param  non-empty-list<string>  $hosts
     */
    public function __construct(array $hosts)
    {
        $alternatives = array_map(
            static fn (string $host): string => str_starts_with($host, '*.')
                ? '.+\.'.preg_quote(substr($host, 2), '/')
                : preg_quote($host, '/'),
            $hosts,
        );

        $this->hosts = '/^(?:'.implode('|', $alternatives).')$/i';
    }

    public function __invoke(RequestInterface $request): RequestInterface
    {
        if (preg_match($this->hosts, $request->getUri()->getHost()) !== 1) {
            return $request;
        }

        $headers = [];
        Globals::propagator()->inject($headers);
        /** @var array<mixed> $headers an array carrier stays an array */
        foreach ($headers as $name => $value) {
            if (is_string($name) && is_string($value)) {
                $request = $request->withHeader($name, $value);
            }
        }

        return $request;
    }
}
