<?php

declare(strict_types=1);

namespace Redu\Sandbox\Tests;

use Redu\Sandbox\Client;
use Redu\Sandbox\Http\CurlHttpClient;
use Redu\Sandbox\Http\HttpClient;
use Redu\Sandbox\Http\Response;
use Redu\Sandbox\PendingRequest;
use Redu\Sandbox\ReduException;
use Redu\Sandbox\Sandbox;
use Redu\Sandbox\Sandboxes;
use Redu\Sandbox\Tests\Fake\FakeRedu;
use Redu\Sandbox\Tests\Support\ReduTestCase;

/**
 * redu holds a read of GET /v1/sandboxes/requests/{workflow_id} open for up to 10 s while the request runs (and never
 * longer than a route's own wait of 40 s): that read waits at least Sandboxes::REQUEST_READ_TIMEOUT_MIN for its
 * answer, whatever the request timeout, and every other request keeps the request timeout.
 */
final class RequestReadTimeoutTest extends ReduTestCase
{
    /**
     * A client whose HttpClient records the method, path and timeout of every request it sends.
     *
     * @return array{0: Client, 1: object}
     */
    private function recording(float $requestTimeout): array
    {
        $http = new class (new CurlHttpClient()) implements HttpClient {
            /** @var list<array{0: string, 1: string, 2: float}> */
            public array $sent = [];

            public function __construct(private readonly HttpClient $inner)
            {
            }

            public function send(string $method, string $url, #[\SensitiveParameter] array $headers, #[\SensitiveParameter] ?string $body, float $timeout): Response
            {
                $this->sent[] = [$method, (string) parse_url($url, PHP_URL_PATH), $timeout];
                return $this->inner->send($method, $url, $headers, $body, $timeout);
            }
        };
        $client = new Client(apiKey: FakeRedu::KEY_OK, baseUrl: $this->fake->url, requestTimeout: $requestTimeout, pollInterval: 0.001, httpClient: $http);
        return [$client, $http];
    }

    public function testTheReadOfARequestWaitsAtLeastTheFloorAndNothingElseDoes(): void
    {
        // [request timeout, every other request's timeout, the read of a request's timeout]; 0 is no limit
        foreach ([[0.3, 0.3, 60.0], [120.0, 120.0, 120.0], [0.0, 0.0, 0.0]] as [$timeout, $other, $read]) {
            $this->fake->reset();
            $this->fake->set(['pending' => ['create' => 1]]);
            [$client, $http] = $this->recording($timeout);
            $p = $client->sandboxes->startCreate(template: 'ubuntu-node');
            $this->assertInstanceOf(PendingRequest::class, $p);
            $client->sandboxes->waitForRequest($p->workflowId);
            $client->sandboxes->list();
            $this->assertSame([
                ['POST', '/v1/sandboxes', $other],
                ['GET', '/v1/sandboxes/requests/' . $p->workflowId, $read],
                ['GET', '/v1/sandboxes/requests/' . $p->workflowId, $read],
                ['GET', '/v1/sandboxes', $other],
            ], $http->sent, "request timeout $timeout");
        }
    }

    /**
     * Every read of the request is held 0.6 s against a request timeout of 0.3 s. Cut at 0.3 s, each one would be
     * lost and the wait would end in wait_timeout.
     */
    public function testAHeldReadOfARequestOutlastsAShortRequestTimeout(): void
    {
        $this->fake->set(['pending' => ['create' => 1]]);
        $s = $this->client(requestTimeout: 0.3)->sandboxes;
        $p = $s->startCreate(template: 'ubuntu-node');
        $this->assertInstanceOf(PendingRequest::class, $p);
        $this->fake->inject(['method' => 'GET', 'path' => '/requests/', 'times' => 5, 'delayMs' => 600]);
        $st = $s->waitForRequest($p->workflowId, 5.0);
        $this->assertInstanceOf(Sandbox::class, $st->sandbox);
        $this->assertCount(2, $this->requestsTo('GET', '/requests/'));
    }

    public function testOtherRequestsKeepTheRequestTimeout(): void
    {
        $id = $this->fake->addSandbox();
        $this->fake->inject(['method' => 'GET', 'path' => self::SB, 'times' => 3, 'delayMs' => 600]);
        $e = $this->refusal(fn () => $this->client(requestTimeout: 0.3)->sandboxes->get($id));
        $this->assertSame(ReduException::NETWORK_ERROR, $e->errorCode);
        $this->assertSame('No answer from redu within 0.3 s.', $e->getMessage());
        // the fake serves one request at a time: let it finish the answers it still holds
        usleep(1_900_000);
    }

    public function testTheFloorIsWellAboveTheServersWait(): void
    {
        // 10 s by default, and never more than a route's own wait of 40 s
        $this->assertGreaterThan(40.0, Sandboxes::REQUEST_READ_TIMEOUT_MIN);
        $this->assertGreaterThan(40.0, Client::DEFAULT_REQUEST_TIMEOUT);
    }
}
