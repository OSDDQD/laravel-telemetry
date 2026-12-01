<?php

declare(strict_types=1);

use OpenTelemetry\SDK\Common\Export\TransportFactoryInterface;
use OpenTelemetry\SDK\Common\Export\TransportInterface;
use OpenTelemetry\SDK\Common\Future\CancellationInterface;
use OpenTelemetry\SDK\Common\Future\CompletedFuture;
use OpenTelemetry\SDK\Common\Future\ErrorFuture;
use OpenTelemetry\SDK\Common\Future\FutureInterface;
use OpenTelemetry\SDK\Registry;
use Osddqd\LaravelTelemetry\Registrar\FailFastTransportRegistrar;
use Osddqd\LaravelTelemetry\Transport\FailFastTransport;
use Osddqd\LaravelTelemetry\Transport\FailFastTransportFactory;

/**
 * A transport that answers every send with the given future and counts the sends.
 */
function scriptedTransport(FutureInterface $answer, ?Closure $onSend = null): TransportInterface
{
    return new class($answer, $onSend) implements TransportInterface
    {
        public int $sends = 0;

        public function __construct(private readonly FutureInterface $answer, private readonly ?Closure $onSend) {}

        public function contentType(): string
        {
            return 'application/x-protobuf';
        }

        public function send(string $payload, ?CancellationInterface $cancellation = null): FutureInterface
        {
            $this->sends++;

            if ($this->onSend !== null) {
                ($this->onSend)();
            }

            return $this->answer;
        }

        public function shutdown(?CancellationInterface $cancellation = null): bool
        {
            return true;
        }

        public function forceFlush(?CancellationInterface $cancellation = null): bool
        {
            return true;
        }
    };
}

beforeEach(function (): void {
    $this->marker = tempnam(sys_get_temp_dir(), 'otel-breaker-test-');
    unlink($this->marker);
});

afterEach(function (): void {
    if (is_file($this->marker)) {
        unlink($this->marker);
    }
});

it('passes sends through while the collector answers', function (): void {
    $inner = scriptedTransport(new CompletedFuture(null));
    $transport = new FailFastTransport($inner, $this->marker, 30);

    expect($transport->send('a')->await())->toBeNull()
        ->and($transport->send('b')->await())->toBeNull()
        ->and($inner->sends)->toBe(2)
        ->and(file_exists($this->marker))->toBeFalse();
});

it('drops every send for the cooldown after a failed export', function (): void {
    $inner = scriptedTransport(new ErrorFuture(new RuntimeException('connect timeout')));
    $transport = new FailFastTransport($inner, $this->marker, 30);

    expect(fn () => $transport->send('a')->await())->toThrow(RuntimeException::class, 'connect timeout');

    expect($transport->send('b')->await())->toBeNull()
        ->and($transport->send('c')->await())->toBeNull()
        ->and($inner->sends)->toBe(1);
});

it('does not open the breaker for one batch the collector refused', function (int $status): void {
    $inner = scriptedTransport(new ErrorFuture(new RuntimeException('Bad Request', $status)));
    $transport = new FailFastTransport($inner, $this->marker, 30);

    expect(fn () => $transport->send('a')->await())->toThrow(RuntimeException::class);
    expect(file_exists($this->marker))->toBeFalse();

    expect(fn () => $transport->send('b')->await())->toThrow(RuntimeException::class);
    expect($inner->sends)->toBe(2);
})->with(['malformed' => 400, 'too large' => 413]);

it('opens the breaker for a collector that is down, refuses everything or is not there', function (int $status): void {
    $inner = scriptedTransport(new ErrorFuture(new RuntimeException($status === 0 ? 'Export retry limit exceeded' : 'refused', $status)));

    expect(fn () => (new FailFastTransport($inner, $this->marker, 30))->send('a')->await())->toThrow(RuntimeException::class);
    expect(file_exists($this->marker))->toBeTrue();
})->with(['unauthorized' => 401, 'forbidden' => 403, 'wrong path' => 404, 'server error' => 500, 'network error or 503' => 0]);

it('closes the breaker when the probe reaches the collector, even if it refuses that batch', function (): void {
    touch($this->marker, time() - 31);
    $inner = scriptedTransport(new ErrorFuture(new RuntimeException('Payload Too Large', 413)));

    expect(fn () => (new FailFastTransport($inner, $this->marker, 30))->send('a')->await())->toThrow(RuntimeException::class);

    clearstatcache(true, $this->marker);
    expect(file_exists($this->marker))->toBeFalse();
});

it('shares the open breaker with other transports of the same marker', function (): void {
    touch($this->marker);
    $inner = scriptedTransport(new CompletedFuture(null));

    (new FailFastTransport($inner, $this->marker, 30))->send('a');

    expect($inner->sends)->toBe(0);
});

it('closes the breaker when the probe after the cooldown succeeds', function (): void {
    touch($this->marker, time() - 31);
    $inner = scriptedTransport(new CompletedFuture(null));

    (new FailFastTransport($inner, $this->marker, 30))->send('a');

    expect($inner->sends)->toBe(1)
        ->and(file_exists($this->marker))->toBeFalse();
});

it('lets only one probe through while it waits on the collector', function (): void {
    touch($this->marker, time() - 31);
    $other = scriptedTransport(new CompletedFuture(null));
    $marker = $this->marker;
    // A second thread exporting while the probe is still in flight.
    $probe = scriptedTransport(new ErrorFuture(new RuntimeException('connect timeout')), function () use ($other, $marker): void {
        (new FailFastTransport($other, $marker, 30))->send('b');
    });

    expect(fn () => (new FailFastTransport($probe, $this->marker, 30))->send('a')->await())->toThrow(RuntimeException::class);

    clearstatcache(true, $this->marker);
    expect($probe->sends)->toBe(1)
        ->and($other->sends)->toBe(0)
        ->and(time() - filemtime($this->marker))->toBeLessThan(30);
});

it('drops the send while another caller holds the claim on the probe', function (): void {
    touch($this->marker, time() - 31);
    $inner = scriptedTransport(new CompletedFuture(null));
    // Another thread or process that saw the cooldown end at the same moment, between its lock and its touch.
    $claim = fopen($this->marker, 'r');
    flock($claim, LOCK_EX);

    try {
        (new FailFastTransport($inner, $this->marker, 30))->send('a');
    } finally {
        flock($claim, LOCK_UN);
        fclose($claim);
    }

    expect($inner->sends)->toBe(0)
        ->and(file_exists($this->marker))->toBeTrue();
});

it('takes a marker from the future for an expired one, so a clock stepped back cannot hold the breaker open', function (): void {
    touch($this->marker, time() + 3600);
    $inner = scriptedTransport(new CompletedFuture(null));

    (new FailFastTransport($inner, $this->marker, 30))->send('a');

    clearstatcache(true, $this->marker);
    expect($inner->sends)->toBe(1)
        ->and(file_exists($this->marker))->toBeFalse();
});

it('builds transports without retries behind the breaker', function (): void {
    $inner = new class implements TransportFactoryInterface
    {
        /** @var list<array<string, mixed>> */
        public array $calls = [];

        public function create(string $endpoint, string $contentType, array $headers = [], $compression = null, float $timeout = 10., int $retryDelay = 100, int $maxRetries = 3, ?string $cacert = null, ?string $cert = null, ?string $key = null): TransportInterface
        {
            $this->calls[] = ['endpoint' => $endpoint, 'timeout' => $timeout, 'maxRetries' => $maxRetries];

            return scriptedTransport(new CompletedFuture(null));
        }
    };

    $transport = (new FailFastTransportFactory($inner))->create('http://collector:4318/v1/traces', 'application/x-protobuf', timeout: 0.5);

    expect($transport)->toBeInstanceOf(FailFastTransport::class)
        ->and($inner->calls)->toBe([['endpoint' => 'http://collector:4318/v1/traces', 'timeout' => 0.5, 'maxRetries' => 0]]);
});

it('keys the breaker by collector, so traces and logs open it together', function (): void {
    expect(FailFastTransportFactory::markerFor('http://collector-a.example:4318/v1/traces'))
        ->toBe(FailFastTransportFactory::markerFor('http://collector-a.example:4318/v1/logs'))
        ->not->toBe(FailFastTransportFactory::markerFor('http://collector-b.example:4318/v1/logs'));
});

it('keeps a marker per user, so another user\'s marker in a shared temp directory cannot block it', function (): void {
    $user = function_exists('posix_geteuid') ? posix_geteuid() : getmyuid();

    expect(basename(FailFastTransportFactory::markerFor('http://collector:4318/v1/traces')))->toContain("-{$user}-");
});

it('replaces the OTLP http transport of the SDK', function (): void {
    $registry = new ReflectionClass(Registry::class);
    $saved = collect(['transportFactories', 'registrarsRun'])
        ->mapWithKeys(fn (string $property): array => [$property => $registry->getStaticPropertyValue($property)]);

    try {
        (new FailFastTransportRegistrar)->register();

        expect(Registry::transportFactory('http/protobuf'))->toBeInstanceOf(FailFastTransportFactory::class);
    } finally {
        // The Registry is process-wide: later tests must see the SDK as it was.
        $saved->each(fn (array $value, string $property) => $registry->setStaticPropertyValue($property, $value));
    }
});

it('takes the cooldown from the env, and 0 keeps only the no-retries part', function (string $cooldown, string $expected): void {
    $inner = new class implements TransportFactoryInterface
    {
        public int $maxRetries = -1;

        public function create(string $endpoint, string $contentType, array $headers = [], $compression = null, float $timeout = 10., int $retryDelay = 100, int $maxRetries = 3, ?string $cacert = null, ?string $cert = null, ?string $key = null): TransportInterface
        {
            $this->maxRetries = $maxRetries;

            return scriptedTransport(new ErrorFuture(new RuntimeException('connect timeout')));
        }
    };

    putenv("OTEL_EXPORTER_OTLP_FAILURE_COOLDOWN={$cooldown}");

    try {
        $transport = (new FailFastTransportFactory($inner))->create('http://collector:4318/v1/traces', 'application/x-protobuf');
    } finally {
        putenv('OTEL_EXPORTER_OTLP_FAILURE_COOLDOWN');
    }

    expect($transport::class === FailFastTransport::class ? 'breaker' : 'bare')->toBe($expected)
        ->and($inner->maxRetries)->toBe(0);
})->with([
    'off' => ['0', 'bare'],
    'custom' => ['5', 'breaker'],
    'garbage falls back to the default' => ['soon', 'breaker'],
]);

it('opens the breaker for the configured cooldown only', function (): void {
    touch($this->marker, time() - 6);
    $inner = scriptedTransport(new CompletedFuture(null));

    (new FailFastTransport($inner, $this->marker, 5))->send('a');

    expect($inner->sends)->toBe(1);
});
