<?php

declare(strict_types=1);

namespace Redu\Sandbox\Tests;

use Redu\Sandbox\EgressPolicy;
use Redu\Sandbox\EgressRule;
use Redu\Sandbox\PendingRequest;
use Redu\Sandbox\ReduException;
use Redu\Sandbox\RequestKind;
use Redu\Sandbox\Sandbox;
use Redu\Sandbox\Tests\Fake\FakeRedu;
use Redu\Sandbox\Tests\Support\ReduTestCase;

/** A fork: a new running copy of a sandbox, never sent twice by the client. */
final class ForkTest extends ReduTestCase
{
    private string $id;

    protected function setUp(): void
    {
        parent::setUp();
        $this->id = $this->fake->addSandbox(['name' => 'orig']);
    }

    private const FORK = '/\/fork$/';

    public function testForkAnswersTheCopy(): void
    {
        $s = $this->client()->sandboxes;
        $copy = $s->fork($this->id, name: 'try-a', timeoutS: 600, env: ['A' => '1']);
        $this->assertInstanceOf(Sandbox::class, $copy);
        $this->assertNotSame($this->id, $copy->id);
        $this->assertSame([$this->id, 'try-a', 'ubuntu-node', 'running'], [$copy->forkedFrom, $copy->name, $copy->template, $copy->status]);
        $this->assertNull($copy->fromSnapshot);
        $r = $this->requestsTo('POST', self::FORK)[0];
        $this->assertSame(['name' => 'try-a', 'timeout_s' => 600, 'env' => ['A' => '1']], json_decode($r['body'], true));
        $this->assertArrayNotHasKey('idempotency-key', $r['headers']);
        $this->assertSame($this->id, $s->get($copy->id)->forkedFrom);
        $this->assertCount(2, $s->list());
    }

    public function testAForkWithNoOptionsSendsAnEmptyObject(): void
    {
        $this->client()->sandboxes->fork($this->id);
        $this->assertSame('{}', $this->requestsTo('POST', self::FORK)[0]['body']);
        $this->client()->sandboxes->fork($this->id, env: []);
        $this->assertSame('{"env":{}}', $this->requestsTo('POST', self::FORK)[1]['body']);
    }

    public function testTheCopyKeepsTheEgressRulesAndIsPublicWhenTheOriginalIs(): void
    {
        $s = $this->client()->sandboxes;
        $rules = new EgressPolicy(EgressRule::DENY, [EgressRule::allow(hosts: ['pypi.org'])]);
        $orig = $s->create(template: 'ubuntu-node', public: true, egress: $rules);
        $copy = $s->fork($orig->id);
        $this->assertSame($rules->toArray(), $copy->egress?->toPolicy()->toArray());
        $this->assertSame($copy->createdAt, $copy->egress?->updatedAt);
        $this->assertTrue($copy->public);
        $this->assertSame([], $copy->dns);
        // a copy of a sandbox made without rules allows everything, as its original
        $plain = $s->fork($this->id);
        $this->assertTrue($plain->egress?->allowsAll());
        $this->assertNull($plain->egress?->updatedAt);
    }

    public function testTheCopysOwnSpendCap(): void
    {
        $copy = $this->client()->sandboxes->fork($this->id, maxSpend: 1.5);
        $this->assertSame(1.5, $copy->maxSpend);
        $this->assertSame(1.5, json_decode($this->requestsTo('POST', self::FORK)[0]['body'], true)['max_spend']);
    }

    public function testA202ForkIsWaitedOn(): void
    {
        $this->fake->set(['pending' => ['fork' => 2]]);
        $copy = $this->client()->sandboxes->fork($this->id);
        $this->assertSame($this->id, $copy->forkedFrom);
        $this->assertCount(3, $this->requestsTo('GET', '/^\/v1\/sandboxes\/requests\/sandbox-fork-/'));
        $this->assertCount(1, $this->requestsTo('POST', self::FORK));
        $this->assertSame(1, $this->fake->state()['forksMade']);
    }

    public function testStartForkHandsThe202BackAndSendsTheKey(): void
    {
        $this->fake->set(['pending' => ['fork' => 1]]);
        $s = $this->client()->sandboxes;
        $p = $s->startFork($this->id, idempotencyKey: 'fork-1');
        $this->assertInstanceOf(PendingRequest::class, $p);
        $this->assertStringStartsWith('sandbox-fork-', $p->workflowId);
        $this->assertSame(RequestKind::Fork, RequestKind::ofWorkflowId($p->workflowId));
        $this->assertSame('fork-1', $this->requestsTo('POST', self::FORK)[0]['headers']['idempotency-key']);
        $st = $s->waitForRequest($p->workflowId);
        $this->assertSame(RequestKind::Fork, $st->kind);
        $this->assertSame($this->id, $st->sandbox?->forkedFrom);
        // the same key again gets the first answer back, not a second copy
        $again = $s->startFork($this->id, idempotencyKey: 'fork-1');
        $this->assertInstanceOf(PendingRequest::class, $again);
        $this->assertSame($p->workflowId, $again->workflowId);
        $this->assertSame(1, $this->fake->state()['forksMade']);
    }

    public function testForkRefusals(): void
    {
        $s = $this->client()->sandboxes;
        $cmd = $s->startCommand($this->id, 'sleep 100');
        $e = $this->refusal(fn () => $s->fork($this->id));
        $this->assertSame(ReduException::FORK_NOT_NOW, $e->errorCode);
        $this->assertSame(409, $e->status);
        $s->stopCommand($this->id, $cmd->id, 'KILL');

        $this->fake->set(['nextForkFailure' => FakeRedu::A['fork_unsupported']]);
        $e = $this->refusal(fn () => $s->fork($this->id));
        $this->assertSame([ReduException::FORK_UNSUPPORTED, 409], [$e->errorCode, $e->status]);

        $this->fake->set(['nextForkFailure' => FakeRedu::A['fork_no_room']]);
        $e = $this->refusal(fn () => $s->fork($this->id));
        $this->assertSame([ReduException::FORK_NO_ROOM, 503], [$e->errorCode, $e->status]);

        $this->fake->update(function (array &$st): void {
            $st['rows'][$this->id]['deleting'] = true;
        });
        $this->assertSame('sandbox_not_running', $this->refusal(fn () => $s->fork($this->id))->errorCode);
        $this->assertSame('sandbox_not_found', $this->refusal(fn () => $s->fork('00000000-0000-4000-8000-000000000000'))->errorCode);
        $this->assertSame('validation_error', $this->refusal(fn () => $s->fork($this->id, timeoutS: 5))->errorCode);
        // no refusal was sent again, and nothing was made
        $this->assertCount(6, $this->requestsTo('POST', self::FORK));
        $this->assertSame(0, $this->fake->state()['forksMade']);
    }

    public function testForkNoRoomAfterA202EndsTheWaitAtOnce(): void
    {
        $this->fake->set(['pending' => ['fork' => 1], 'nextForkFailure' => FakeRedu::A['fork_no_room']]);
        $e = $this->refusal(fn () => $this->client()->sandboxes->fork($this->id, waitTimeout: 5.0));
        $this->assertSame(ReduException::FORK_NO_ROOM, $e->errorCode);
        $this->assertStringStartsWith('sandbox-fork-', (string) $e->workflowId);
        $this->assertCount(2, $this->requestsTo('GET', '/requests/'));
    }

    public function testAForkWhoseAnswerWasLostIsNeverSentAgain(): void
    {
        $this->fake->inject(['method' => 'POST', 'path' => self::FORK, 'after' => true, 'respond' => self::proxyPage(502)]);
        $s = $this->client()->sandboxes;
        $e = $this->refusal(fn () => $s->fork($this->id));
        $this->assertSame('bad_gateway', $e->errorCode);
        $this->assertCount(1, $this->requestsTo('POST', self::FORK));
        // the copy was made: the list shows it
        $this->assertSame(1, $this->fake->state()['forksMade']);
        $this->assertSame([$this->id], array_values(array_filter(array_map(static fn (Sandbox $x) => $x->forkedFrom, $s->list()))));

        $this->fake->inject(['method' => 'POST', 'path' => self::FORK, 'delayMs' => 600]);
        $e = $this->refusal(fn () => $this->client(requestTimeout: 0.2)->sandboxes->fork($this->id));
        $this->assertSame(ReduException::NETWORK_ERROR, $e->errorCode);
        usleep(600_000);
        $this->assertCount(2, $this->requestsTo('POST', self::FORK));
    }

    public function testAForkThatWaitsTooLongSaysNotToForkAgain(): void
    {
        $this->fake->set(['pending' => ['fork' => 1000]]);
        $e = $this->refusal(fn () => $this->client(pollInterval: 0.01)->sandboxes->fork($this->id, waitTimeout: 0.05));
        $this->assertSame(ReduException::WAIT_TIMEOUT, $e->errorCode);
        $this->assertStringStartsWith('sandbox-fork-', (string) $e->workflowId);
        $this->assertStringContainsString('Do not fork the sandbox again meanwhile', (string) $e->hint);
        $this->assertCount(1, $this->requestsTo('POST', self::FORK));
    }
}
