<?php

declare(strict_types=1);

namespace Redu\Sandbox\Tests;

use Redu\Sandbox\Client;
use Redu\Sandbox\ReduException;
use Redu\Sandbox\Tests\Fake\FakeRedu;
use Redu\Sandbox\Tests\Support\ReduTestCase;

/** Credentials, options, and the error envelope as one typed exception. */
final class ClientTest extends ReduTestCase
{
    /** @var array<string, string|false> */
    private array $env = [];

    protected function setUp(): void
    {
        parent::setUp();
        foreach (['REDU_API_KEY', 'REDU_API_BASE'] as $k) {
            $this->env[$k] = getenv($k);
        }
    }

    protected function tearDown(): void
    {
        foreach ($this->env as $k => $v) {
            putenv($v === false ? $k : "$k=$v");
        }
    }

    public function testTheEnvironmentGivesTheKeyAndTheBaseUrl(): void
    {
        putenv('REDU_API_KEY=' . FakeRedu::KEY_OK);
        putenv('REDU_API_BASE=' . $this->fake->url . '/');
        $c = new Client(pollInterval: 0.001);
        $this->assertSame($this->fake->url, $c->baseUrl());
        $this->assertSame([], $c->sandboxes->list());
        $this->assertSame('Bearer ' . FakeRedu::KEY_OK, $this->fake->seen()[0]['headers']['authorization']);

        putenv('REDU_API_BASE');
        $this->assertSame('https://console.redu.cloud', (new Client())->baseUrl());
    }

    public function testTimingDefaultsAreTheGoClients(): void
    {
        // A 202 is read every 5 s, one request may take 120 s, and a 429 rate_limited is sent again twice.
        $this->assertSame(5.0, Client::DEFAULT_POLL_INTERVAL);
        $this->assertSame(120.0, Client::DEFAULT_REQUEST_TIMEOUT);
        $t = (new \ReflectionProperty(Client::class, 'transport'))->getValue(new Client(apiKey: 'k'));
        $this->assertSame(5.0, $t->pollInterval);
        $this->assertSame(120.0, $t->requestTimeout);
        $this->assertSame(2, $t->maxRateLimitRetries);
    }

    public function testCredentialsAreCheckedBeforeAnyRequest(): void
    {
        putenv('REDU_API_KEY');
        foreach ([
            static fn () => new Client(),
            static fn () => new Client(apiKey: 'a', token: 'b'),
            static fn () => new Client(apiKey: ''),
            static fn () => new Client(apiKey: 'a', baseUrl: 'console.redu.cloud'),
            static fn () => new Client(apiKey: 'a', pollInterval: -1),
        ] as $i => $make) {
            try {
                $make();
                $this->fail("case $i was not refused");
            } catch (\InvalidArgumentException) {
            }
        }
        $this->assertSame([], $this->fake->seen());
    }

    public function testASessionTokenAndATokenSourceAskedForEachRequest(): void
    {
        $c = new Client(token: FakeRedu::TOKEN_OK, baseUrl: $this->fake->url);
        $this->assertSame([], $c->sandboxes->list());
        $n = 0;
        $c = new Client(tokenSource: static function () use (&$n): string {
            $n++;
            return FakeRedu::TOKEN_OK;
        }, baseUrl: $this->fake->url);
        $c->sandboxes->list();
        $c->sandboxes->list();
        $this->assertSame(2, $n);
        $this->assertSame('Bearer ' . FakeRedu::TOKEN_OK, $this->fake->seen()[2]['headers']['authorization']);
    }

    public function testTheKeyNeverShowsInADumpOfTheClient(): void
    {
        $c = $this->client();
        ob_start();
        var_dump($c);
        $text = (string) ob_get_clean() . print_r($c, true) . var_export($c, true);
        $this->assertStringNotContainsString(FakeRedu::KEY_OK, $text);
        $this->assertStringContainsString($this->fake->url, print_r($c, true));
    }

    public function testAnUnknownKeyIsUnauthorizedFromABareStringError(): void
    {
        $e = $this->refusal(fn () => $this->client(FakeRedu::KEY_NOPE)->sandboxes->list());
        $this->assertSame(401, $e->status);
        $this->assertSame('unauthorized', $e->errorCode);
        $this->assertSame('Invalid API Key', $e->getMessage());
    }

    public function testARefusedTokenIsAPlainTextForbidden(): void
    {
        $c = new Client(token: 'not-a-session', baseUrl: $this->fake->url);
        $e = $this->refusal(fn () => $c->sandboxes->list());
        $this->assertSame(403, $e->status);
        $this->assertSame('forbidden', $e->errorCode);
        $this->assertSame('Access denied', $e->getMessage());
    }

    public function testInsufficientScopeKeepsItsDetails(): void
    {
        $e = $this->refusal(fn () => $this->client(FakeRedu::KEY_STAR)->sandboxes->list());
        $this->assertSame('insufficient_scope', $e->errorCode);
        $this->assertSame(['required_scope' => 'sandbox:list', 'granted_scopes' => ['*']], $e->details);
        $this->assertStringContainsString("'sandbox:*'", (string) $e->hint);
        $this->assertSame("redu: This API key lacks the 'sandbox:list' scope required for this request. (insufficient_scope, HTTP 403)", $e->summary());
    }

    public function testAnAccountWithoutSandboxes(): void
    {
        $e = $this->refusal(fn () => $this->client(FakeRedu::KEY_CLOSED)->sandboxes->templates());
        $this->assertSame('sandboxes_not_available', $e->errorCode);
    }

    public function testAValidationErrorKeepsItsIssues(): void
    {
        $e = $this->refusal(fn () => $this->client()->sandboxes->create(template: 'ubuntu-node', timeoutS: 5));
        $this->assertSame('validation_error', $e->errorCode);
        $this->assertSame(400, $e->status);
        // the own sentence of a create's or an extend's timeout_s (1 Dec 2026), as the API answers it: the first issue
        // is the message
        $this->assertSame([['code' => 'custom', 'path' => ['timeout_s'], 'message' => 'timeout_s is at least 60.']], $e->details);
        $this->assertSame('timeout_s is at least 60.', $e->getMessage());
        $e = $this->refusal(fn () => $this->client()->sandboxes->create(template: 'ubuntu-node', maxSpend: 0.05));
        $this->assertSame('A spend cap is at least GBP 0.10', $e->details[0]['message']);
        $this->fake->set(['spendCaps' => false]);
        $e = $this->refusal(fn () => $this->client()->sandboxes->create(template: 'ubuntu-node', maxSpend: 1.0));
        $this->assertStringContainsString('max_spend', $e->details[0]['message']);
    }

    public function testAProxyPageIsBadGatewayWithOurSentence(): void
    {
        $this->fake->inject(['respond' => self::proxyPage(502), 'times' => 3]);
        $e = $this->refusal(fn () => $this->client()->sandboxes->list());
        $this->assertSame('bad_gateway', $e->errorCode);
        $this->assertStringContainsString('without its own error body', $e->getMessage());
    }

    public function testAnEnvelopeWithoutACodeGetsTheStatusCode(): void
    {
        $this->fake->inject(['respond' => ['status' => 402, 'body' => ['error' => ['message' => 'Add a card.', 'hint' => 'Billing.']]]]);
        $e = $this->refusal(fn () => $this->client()->sandboxes->create(template: 'ubuntu-node'));
        $this->assertSame('payment_required', $e->errorCode);
        $this->assertSame('Add a card.', $e->getMessage());
        $this->assertSame('Billing.', $e->hint);
        $this->fake->inject(['respond' => ['status' => 418, 'body' => '']]);
        $this->assertSame('error', $this->refusal(fn () => $this->client()->sandboxes->create(template: 'ubuntu-node'))->errorCode);
    }

    public function testABillingGateIsThrownAsItIs(): void
    {
        $this->fake->inject(['respond' => ['status' => 402, 'body' => ['error' => ['code' => 'spend_cap_reached', 'message' => 'This key reached its monthly sandbox cap.']]]]);
        $e = $this->refusal(fn () => $this->client()->sandboxes->create(template: 'ubuntu-node'));
        $this->assertSame('spend_cap_reached', $e->errorCode);
        $this->assertSame(402, $e->getCode());
    }

    public function testARateLimitIsSentAgainAfterItsRetryAfter(): void
    {
        $limit = ['status' => 429, 'headers' => ['Retry-After' => '0'], 'body' => ['error' => ['code' => 'rate_limited', 'message' => 'Slow down.']]];
        $this->fake->inject(['respond' => $limit, 'times' => 2]);
        $this->assertSame([], $this->client()->sandboxes->list());
        $this->assertCount(3, $this->fake->seen());

        $this->fake->reset();
        $this->fake->inject(['respond' => $limit, 'times' => 5]);
        $e = $this->refusal(fn () => $this->client(maxRateLimitRetries: 1)->sandboxes->create(template: 'ubuntu-node'));
        $this->assertSame('rate_limited', $e->errorCode);
        $this->assertSame(0.0, $e->retryAfter);
        $this->assertCount(2, $this->fake->seen());

        $this->fake->reset();
        $this->fake->inject(['respond' => ['headers' => ['Retry-After' => '120']] + $limit]);
        $e = $this->refusal(fn () => $this->client()->sandboxes->create(template: 'ubuntu-node'));
        $this->assertSame(120.0, $e->retryAfter);
        $this->assertCount(1, $this->fake->seen(), 'a Retry-After past a minute is thrown, not waited out');
    }

    public function testPathSegmentsAreEscapedAndAnEmptyIdRefused(): void
    {
        $e = $this->refusal(fn () => $this->client()->sandboxes->get('a/b c'));
        $this->assertSame('validation_error', $e->errorCode);
        $this->assertSame('/v1/sandboxes/a%2Fb%20c', $e->path);
        $this->expectException(\InvalidArgumentException::class);
        $this->client()->sandboxes->get('');
    }

    public function testAnAnswerThisClientDoesNotRecogniseIsUnexpectedAnswer(): void
    {
        $this->fake->inject(['respond' => ['status' => 200, 'body' => ['sandboxes' => 'many']]]);
        $e = $this->refusal(fn () => $this->client()->sandboxes->list());
        $this->assertSame(ReduException::UNEXPECTED_ANSWER, $e->errorCode);
        $this->assertSame(['sandboxes' => 'many'], $e->details);

        $id = $this->fake->addSandbox();
        $this->fake->inject(['respond' => ['status' => 200, 'body' => ['id' => $id, 'dns' => 'not a list']]]);
        $this->assertSame(ReduException::UNEXPECTED_ANSWER, $this->refusal(fn () => $this->client()->sandboxes->get($id))->errorCode);

        $this->fake->inject(['respond' => ['status' => 200, 'contentType' => 'text/html', 'body' => '<html>']]);
        $e = $this->refusal(fn () => $this->client()->sandboxes->create(template: 'ubuntu-node'));
        $this->assertSame(ReduException::UNEXPECTED_ANSWER, $e->errorCode);
        $this->assertSame(200, $e->status);
    }

    public function testA202ThatCarriesASandboxOrAResultIsNotTakenForAPendingRequest(): void
    {
        $wf = 'sandbox-create-0f7d1a40-0000-4000-8000-000000000001';
        $this->fake->inject(['method' => 'POST', 'respond' => ['status' => 202, 'body' => ['id' => 'x', 'status' => 'pending', 'workflow_id' => $wf]]]);
        $e = $this->refusal(fn () => $this->client()->sandboxes->startCreate(template: 'ubuntu-node'));
        $this->assertSame(ReduException::UNEXPECTED_ANSWER, $e->errorCode);
        $this->assertSame(202, $e->status);

        $id = $this->fake->addSandbox();
        $this->fake->inject(['method' => 'POST', 'respond' => ['status' => 202, 'body' => ['exit_code' => 0, 'status' => 'pending', 'workflow_id' => $wf]]]);
        $e = $this->refusal(fn () => $this->client()->sandboxes->exec($id, 'true'));
        $this->assertSame(ReduException::UNEXPECTED_ANSWER, $e->errorCode);
        $this->assertSame(\Redu\Sandbox\Ran::Unknown, $e->ran);
        $this->assertCount(1, $this->requestsTo('POST', '/\/exec$/'), 'not asked again as if it were a 202 of redu\'s');
        $this->assertCount(0, $this->requestsTo('GET', '/requests/'));
    }

    public function testNoAnswerWithinTheRequestTimeoutIsANetworkError(): void
    {
        $this->fake->inject(['method' => 'POST', 'delayMs' => 600]);
        $e = $this->refusal(fn () => $this->client(requestTimeout: 0.2)->sandboxes->create(template: 'ubuntu-node'));
        $this->assertSame(ReduException::NETWORK_ERROR, $e->errorCode);
        $this->assertSame(0, $e->status);
        $this->assertSame('No answer from redu within 0.2 s.', $e->getMessage());
        $this->assertSame('redu: No answer from redu within 0.2 s. (network_error)', $e->summary());
        usleep(500_000);
    }
}
