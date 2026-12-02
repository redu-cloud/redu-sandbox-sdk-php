<?php

declare(strict_types=1);

namespace Redu\Sandbox\Tests;

use Redu\Sandbox\Ran;
use Redu\Sandbox\ReduException;
use Redu\Sandbox\Tests\Support\ReduTestCase;

/**
 * exec() and its Idempotency-Key rules, the same as redu-sandbox-sdk-go exec_test.go: a command is never run twice by
 * the client, and every exception says whether it ran.
 */
final class ExecTest extends ReduTestCase
{
    private string $id;

    protected function setUp(): void
    {
        parent::setUp();
        $this->id = $this->fake->addSandbox();
    }

    /** @param list<array<string, mixed>> $steps what each request that reaches the run is answered with; the last repeats */
    private function plan(array ...$plans): void
    {
        $this->fake->set(['execPlans' => $plans]);
    }

    /** @return list<string> the Idempotency-Key of each exec request */
    private function keys(): array
    {
        return array_map(static fn (array $r): string => $r['headers']['idempotency-key'] ?? '', $this->requestsTo('POST', self::EXEC));
    }

    private function runs(): int
    {
        return $this->fake->state()['runsStarted'];
    }

    public function testAResultAndANewKeyOnEveryCall(): void
    {
        $s = $this->client()->sandboxes;
        $out = $s->exec($this->id, 'node -v');
        $this->assertSame(0, $out->exitCode);
        $this->assertSame("ran: node -v\n", $out->stdout);
        $this->assertSame(12.5, $out->durationMs);
        $this->assertSame(1, $out->attempts);
        $this->assertMatchesRegularExpression('/^sdk-[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/', $out->idempotencyKey);
        $s->exec($this->id, 'node -v');
        [$a, $b] = $this->keys();
        $this->assertNotSame($a, $b);
        $this->assertSame(2, $this->runs());
    }

    public function testADurationSentAsAWholeNumberIsAFloat(): void
    {
        $this->plan([['result' => ['duration_ms' => 12]]]);
        $this->assertSame(12.0, $this->client()->sandboxes->exec($this->id, 'true')->durationMs);
    }

    public function testArgvAndOptionsAreSentAsGivenWithTheCallersKey(): void
    {
        $out = $this->client()->sandboxes->exec($this->id, ['node', '-e', 'console.log(1 + 1)'], env: ['A' => '1'], cwd: '/root', stdin: 'in', timeoutMs: 5000, idempotencyKey: 'mine-1');
        $this->assertSame('mine-1', $out->idempotencyKey);
        $r = $this->requestsTo('POST', self::EXEC)[0];
        $this->assertSame('mine-1', $r['headers']['idempotency-key']);
        $this->assertSame(['argv' => ['node', '-e', 'console.log(1 + 1)'], 'env' => ['A' => '1'], 'cwd' => '/root', 'stdin' => 'in', 'timeout_ms' => 5000], json_decode($r['body'], true));
    }

    public function testAnEmptyCommandIsRefusedBeforeAnythingIsSent(): void
    {
        $s = $this->client()->sandboxes;
        foreach (['', []] as $bad) {
            try {
                $s->exec($this->id, $bad);
                $this->fail('expected a refusal');
            } catch (\InvalidArgumentException) {
            }
        }
        $this->expectException(\InvalidArgumentException::class);
        $s->exec('', 'true');
    }

    public function testA202IsSentAgainWithTheSameKeyAndRunsOnce(): void
    {
        $this->plan([['pending' => true], ['pending' => true], ['result' => []]]);
        $out = $this->client()->sandboxes->exec($this->id, 'make');
        $this->assertSame(3, $out->attempts);
        $this->assertCount(1, array_unique($this->keys()));
        $this->assertSame(1, $this->runs());
    }

    public function testNoAnswerWithinTheRequestTimeoutIsSentAgainWithTheSameKey(): void
    {
        // the route runs, then the answer comes too late: the client gives up and asks again under the same key
        $this->fake->inject(['method' => 'POST', 'path' => self::EXEC, 'delayMs' => 700]);
        $out = $this->client(requestTimeout: 0.25)->sandboxes->exec($this->id, 'make');
        $this->assertSame(0, $out->exitCode);
        $this->assertCount(1, array_unique($this->keys()));
        $this->assertSame(1, $this->runs());
        $this->assertGreaterThanOrEqual(2, $out->attempts);
    }

    public function testAProxyPageAfterTheRunIsSentAgainWithTheSameKey(): void
    {
        $this->fake->inject(['method' => 'POST', 'path' => self::EXEC, 'after' => true, 'respond' => self::proxyPage(502)]);
        $out = $this->client()->sandboxes->exec($this->id, 'make');
        $this->assertSame(2, $out->attempts);
        $this->assertCount(1, array_unique($this->keys()));
        $this->assertSame(1, $this->runs());
    }

    public function testANonJson2xxGotThroughAndIsSentAgainWithTheSameKey(): void
    {
        $this->fake->inject(['method' => 'POST', 'path' => self::EXEC, 'after' => true, 'respond' => ['status' => 200, 'contentType' => 'text/html', 'body' => '<html>ok</html>']]);
        $out = $this->client()->sandboxes->exec($this->id, 'make');
        $this->assertSame(2, $out->attempts);
        $this->assertSame(1, $this->runs());
    }

    public function testANonJson2xxOnTheLastAttemptIsRanUnknown(): void
    {
        $this->fake->inject(['method' => 'POST', 'path' => self::EXEC, 'times' => 2, 'after' => true, 'respond' => ['status' => 200, 'contentType' => 'text/html', 'body' => '<html>ok</html>']]);
        $e = $this->refusal(fn () => $this->client()->sandboxes->exec($this->id, 'make', maxAttempts: 2));
        $this->assertSame(ReduException::UNEXPECTED_ANSWER, $e->errorCode);
        $this->assertSame(Ran::Unknown, $e->ran);
        $this->assertSame($this->keys()[0], $e->idempotencyKey);
    }

    public function testOutcomeUnknownOnceIsAskedAgain(): void
    {
        $this->plan([['answer' => 'outcome_unknown'], ['result' => []]]);
        $out = $this->client()->sandboxes->exec($this->id, 'make');
        $this->assertSame(2, $out->attempts);
        $this->assertCount(1, array_unique($this->keys()));
    }

    public function testOutcomeUnknownTwiceIsRanUnknown(): void
    {
        $this->plan([['answer' => 'outcome_unknown']]);
        $e = $this->refusal(fn () => $this->client()->sandboxes->exec($this->id, 'make'));
        $this->assertSame('exec_outcome_unknown', $e->errorCode);
        $this->assertSame(Ran::Unknown, $e->ran);
        $this->assertCount(2, $this->keys());
        $this->assertSame(1, $this->runs());
    }

    public function testResultLostRanAndIsNeverRepeated(): void
    {
        $this->plan([['answer' => 'result_lost']]);
        $e = $this->refusal(fn () => $this->client()->sandboxes->exec($this->id, 'make'));
        $this->assertSame('exec_result_lost', $e->errorCode);
        $this->assertSame(Ran::Yes, $e->ran);
        $this->assertCount(1, $this->keys());
    }

    public function testNotStartedUnderItsOwnKeyIsTriedOnceUnderANewKey(): void
    {
        $this->plan([['answer' => 'not_started']], [['result' => []]]);
        $out = $this->client()->sandboxes->exec($this->id, 'make');
        [$a, $b] = $this->keys();
        $this->assertNotSame($a, $b);
        $this->assertSame($b, $out->idempotencyKey);
        $this->assertSame(2, $out->attempts);

        $this->fake->reset();
        $this->id = $this->fake->addSandbox();
        $this->plan([['answer' => 'not_started']], [['answer' => 'not_started']]);
        $e = $this->refusal(fn () => $this->client()->sandboxes->exec($this->id, 'make'));
        $this->assertSame(Ran::No, $e->ran);
        $this->assertCount(2, $this->keys(), 'a new key once, never twice');
    }

    public function testNotStartedUnderTheCallersKeyIsThrownRanNo(): void
    {
        $this->plan([['answer' => 'not_started']]);
        $e = $this->refusal(fn () => $this->client()->sandboxes->exec($this->id, 'make', idempotencyKey: 'mine-2'));
        $this->assertSame('exec_not_started', $e->errorCode);
        $this->assertSame(503, $e->status);
        $this->assertSame(Ran::No, $e->ran);
        $this->assertSame('mine-2', $e->idempotencyKey);
        $this->assertStringContainsString('new Idempotency-Key', (string) $e->hint);
        $this->assertCount(1, $this->keys());
    }

    public function testSandboxBusyIsNotARateLimit(): void
    {
        $this->plan([['answer' => 'busy']], [['answer' => 'busy']]);
        $e = $this->refusal(fn () => $this->client()->sandboxes->exec($this->id, 'make'));
        $this->assertSame('sandbox_busy', $e->errorCode);
        $this->assertSame(429, $e->status);
        $this->assertSame(Ran::No, $e->ran);
        $this->assertCount(2, $this->keys());
    }

    public function testAKeyReusedForAnotherCommandIsRefused(): void
    {
        $s = $this->client()->sandboxes;
        $s->exec($this->id, 'echo a', idempotencyKey: 'k-1');
        $e = $this->refusal(fn () => $s->exec($this->id, 'echo b', idempotencyKey: 'k-1'));
        $this->assertSame('idempotency_key_reused', $e->errorCode);
        $this->assertSame(Ran::No, $e->ran);
    }

    public function testTheSameKeyAndCommandIsAnsweredFromTheFirstRun(): void
    {
        $s = $this->client()->sandboxes;
        $a = $s->exec($this->id, 'date', idempotencyKey: 'k-2');
        $b = $s->exec($this->id, 'date', idempotencyKey: 'k-2');
        $this->assertSame($a->stdout, $b->stdout);
        $this->assertSame(1, $this->runs());
    }

    public function testNotFoundAfterALostAnswerIsRanUnknown(): void
    {
        $this->fake->inject(['method' => 'POST', 'path' => self::EXEC, 'times' => 1, 'respond' => self::proxyPage(504)]);
        $this->fake->inject(['method' => 'POST', 'path' => self::EXEC, 'times' => 1, 'respond' => ['status' => 404, 'body' => ['error' => ['code' => 'sandbox_not_found', 'message' => 'No such sandbox in your account.']]]]);
        $e = $this->refusal(fn () => $this->client()->sandboxes->exec($this->id, 'make'));
        $this->assertSame('sandbox_not_found', $e->errorCode);
        $this->assertSame(Ran::Unknown, $e->ran);
    }

    public function testNotFoundAfterA202IsRanUnknown(): void
    {
        // A 202 means the command may still start: a refusal from before any run says nothing about that one.
        $this->fake->inject(['method' => 'POST', 'path' => self::EXEC, 'times' => 1, 'respond' => ['status' => 202, 'body' => ['status' => 'pending', 'workflow_id' => 'sandbox-exec-key-x', 'message' => 'No result yet.']]]);
        $this->fake->inject(['method' => 'POST', 'path' => self::EXEC, 'times' => 1, 'respond' => ['status' => 404, 'body' => ['error' => ['code' => 'sandbox_not_found', 'message' => 'No such sandbox in your account.']]]]);
        $e = $this->refusal(fn () => $this->client()->sandboxes->exec($this->id, 'make'));
        $this->assertSame('sandbox_not_found', $e->errorCode);
        $this->assertSame(Ran::Unknown, $e->ran);
        $this->assertCount(2, $this->requestsTo('POST', self::EXEC));
    }

    public function testARunsOwnRanNothingOutcomeAfterALostAnswerIsRanNo(): void
    {
        $this->fake->inject(['method' => 'POST', 'path' => self::EXEC, 'times' => 1, 'respond' => self::proxyPage(504)]);
        $this->fake->inject(['method' => 'POST', 'path' => self::EXEC, 'times' => 1, 'respond' => ['status' => 409, 'body' => ['error' => ['code' => 'sandbox_not_running', 'message' => 'The sandbox is not running.']]]]);
        $e = $this->refusal(fn () => $this->client()->sandboxes->exec($this->id, 'make'));
        $this->assertSame(Ran::No, $e->ran);
    }

    public function testNotFoundOnTheFirstRequestRanNothing(): void
    {
        $e = $this->refusal(fn () => $this->client()->sandboxes->exec('0f7d1a40-0000-4000-8000-00000000dead', 'make'));
        $this->assertSame('sandbox_not_found', $e->errorCode);
        $this->assertSame(Ran::No, $e->ran);
        $this->assertNotNull($e->idempotencyKey);
    }

    public function testPendingOnEveryAttemptIsStillPendingWithTheKeyInItsHint(): void
    {
        $this->plan([['pending' => true]]);
        $e = $this->refusal(fn () => $this->client()->sandboxes->exec($this->id, 'make'));
        $this->assertSame(ReduException::STILL_PENDING, $e->errorCode);
        $this->assertSame(202, $e->status);
        $this->assertSame(Ran::Unknown, $e->ran);
        $this->assertStringStartsWith('sandbox-exec-key-', (string) $e->workflowId);
        $this->assertStringContainsString((string) $e->idempotencyKey, (string) $e->hint);
        $this->assertCount(4, $this->keys());
        $this->assertCount(1, array_unique($this->keys()));
        $this->assertSame(1, $this->runs());

        // repeated under that key, it never runs twice
        $this->fake->update(static function (array &$s): void {
            foreach ($s['runs'] as &$run) {
                $run['steps'] = [['result' => []]];
            }
        });
        $out = $this->client()->sandboxes->exec($this->id, 'make', idempotencyKey: $e->idempotencyKey);
        $this->assertSame(0, $out->exitCode);
        $this->assertSame(1, $this->runs());
    }

    public function testARateLimitIsSentAgainWithTheSameKey(): void
    {
        $this->fake->inject(['method' => 'POST', 'path' => self::EXEC, 'respond' => ['status' => 429, 'headers' => ['Retry-After' => '0'],
            'body' => ['error' => ['code' => 'rate_limited', 'message' => 'Too many requests.']]]]);
        $out = $this->client()->sandboxes->exec($this->id, 'make');
        $this->assertSame(1, $out->attempts, 'the rate limit retry is the transport\'s, inside one attempt');
        $this->assertCount(2, $this->keys());
        $this->assertCount(1, array_unique($this->keys()));
    }

    public function testAMissingServerIsANetworkErrorRanUnknown(): void
    {
        $probe = stream_socket_server('tcp://127.0.0.1:0');
        $this->assertNotFalse($probe);
        $name = (string) stream_socket_get_name($probe, false);
        fclose($probe);
        $c = new \Redu\Sandbox\Client(apiKey: str_repeat('a', 64), baseUrl: 'http://' . $name, pollInterval: 0.001);
        $e = $this->refusal(fn () => $c->sandboxes->exec($this->id, 'make', maxAttempts: 2));
        $this->assertSame(ReduException::NETWORK_ERROR, $e->errorCode);
        $this->assertSame(0, $e->status);
        $this->assertSame(Ran::Unknown, $e->ran);
        $this->assertInstanceOf(\Redu\Sandbox\Http\NetworkException::class, $e->getPrevious());
    }
}
