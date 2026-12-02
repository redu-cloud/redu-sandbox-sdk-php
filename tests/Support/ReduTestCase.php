<?php

declare(strict_types=1);

namespace Redu\Sandbox\Tests\Support;

use PHPUnit\Framework\TestCase;
use Redu\Sandbox\Client;
use Redu\Sandbox\ReduException;
use Redu\Sandbox\Tests\Fake\FakeRedu;

/** A test against the fake redu, reset before each test. */
abstract class ReduTestCase extends TestCase
{
    protected FakeServer $fake;

    protected function setUp(): void
    {
        $this->fake = FakeServer::get();
        $this->fake->reset();
    }

    /** A client of the fake, with a poll interval short enough for the tests. */
    protected function client(string $key = FakeRedu::KEY_OK, float $pollInterval = 0.001, float $requestTimeout = 10.0, int $maxRateLimitRetries = 2): Client
    {
        return new Client(apiKey: $key, baseUrl: $this->fake->url, pollInterval: $pollInterval, requestTimeout: $requestTimeout, maxRateLimitRetries: $maxRateLimitRetries);
    }

    /**
     * The ReduException a call throws.
     *
     * @param callable(): mixed $fn
     */
    protected function refusal(callable $fn): ReduException
    {
        try {
            $fn();
        } catch (ReduException $e) {
            return $e;
        }
        $this->fail('expected a ReduException');
    }

    /**
     * The requests the fake saw to this method and path pattern.
     *
     * @return list<array<string, mixed>>
     */
    protected function requestsTo(string $method, string $pathRegex): array
    {
        return array_values(array_filter($this->fake->seen(), static fn (array $r): bool => $r['method'] === $method && preg_match($pathRegex, $r['path']) === 1));
    }

    /** A proxy's error page: no answer of redu's. */
    protected static function proxyPage(int $status = 502): array
    {
        return ['status' => $status, 'contentType' => 'text/html', 'body' => '<html><body>' . $status . ' Bad Gateway</body></html>'];
    }

    protected const SB = '/^\/v1\/sandboxes\/' . FakeRedu::UUID . '$/';
    protected const EXEC = '/\/exec$/';
    protected const COMMANDS = '/\/commands$/';
}
