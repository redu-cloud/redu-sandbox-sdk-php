<?php

declare(strict_types=1);

namespace Redu\Sandbox\Tests;

use Redu\Sandbox\Client;
use Redu\Sandbox\ExtendedSandbox;
use Redu\Sandbox\PendingRequest;
use Redu\Sandbox\PublicName;
use Redu\Sandbox\ReduException;
use Redu\Sandbox\RequestKind;
use Redu\Sandbox\Sandbox;
use Redu\Sandbox\Tests\Fake\FakeRedu;
use Redu\Sandbox\Tests\Support\ReduTestCase;

/** Every route against the fake: what is sent, and what comes back. */
final class SandboxesTest extends ReduTestCase
{
    public function testTemplatesCarryTheirSizeAndPriceAsFloats(): void
    {
        $t = $this->client()->sandboxes->templates();
        $this->assertCount(2, $t);
        $this->assertSame('ubuntu-node', $t[0]->name);
        $this->assertSame(1, $t[0]->vcpus);
        $this->assertSame(1024, $t[0]->memoryMb);
        $this->assertSame('GBP', $t[0]->price?->currency);
        $this->assertSame(0.038, $t[0]->price?->cpuPerVcpuHourBusy);
        $this->assertSame(10.0, $t[0]->price?->includedDiskGb);
        $r = $this->fake->seen()[0];
        $this->assertSame('Bearer ' . FakeRedu::KEY_OK, $r['headers']['authorization']);
        $this->assertSame('application/json', $r['headers']['accept']);
        $this->assertSame('redu-sandbox-sdk-php/' . Client::VERSION, $r['headers']['user-agent']);
    }

    public function testCreateSendsOnlyTheGivenFieldsAndReturnsTheRunningSandbox(): void
    {
        $sb = $this->client()->sandboxes->create(template: 'ubuntu-node', name: 'build-42', timeoutS: 600, env: ['A' => '1'], public: true, maxSpend: 2.0);
        $this->assertSame('build-42', $sb->name);
        $this->assertSame('running', $sb->status);
        $this->assertTrue($sb->public);
        $this->assertSame(2.0, $sb->maxSpend);
        $this->assertSame(0.0, $sb->spend);
        $body = json_decode($this->requestsTo('POST', '/^\/v1\/sandboxes$/')[0]['body'], true);
        $this->assertSame(['template' => 'ubuntu-node', 'name' => 'build-42', 'timeout_s' => 600, 'env' => ['A' => '1'], 'public' => true, 'max_spend' => 2.0], $body);

        $this->client()->sandboxes->create(template: 'python');
        $last = $this->requestsTo('POST', '/^\/v1\/sandboxes$/')[1];
        $this->assertSame('{"template":"python"}', $last['body']);
        $this->assertSame('application/json', $last['headers']['content-type']);
        $this->assertArrayNotHasKey('idempotency-key', $last['headers']);
    }

    public function testCreateSendsAnEmptyEnvAsAnObject(): void
    {
        $this->client()->sandboxes->create(template: 'ubuntu-node', env: []);
        $this->assertSame('{"template":"ubuntu-node","env":{}}', $this->requestsTo('POST', '/^\/v1\/sandboxes$/')[0]['body']);
    }

    public function testCreateWaitsForA202ThroughTheRequestsRoute(): void
    {
        $this->fake->set(['pending' => ['create' => 2]]);
        $sb = $this->client()->sandboxes->create(template: 'ubuntu-node');
        $this->assertInstanceOf(Sandbox::class, $sb);
        $reads = $this->requestsTo('GET', '/^\/v1\/sandboxes\/requests\/sandbox-create-/');
        $this->assertCount(3, $reads);
        $this->assertCount(1, $this->requestsTo('POST', '/^\/v1\/sandboxes$/'));
        $this->assertCount(1, $this->client()->sandboxes->list());
    }

    public function testStartCreateHandsThe202Back(): void
    {
        $this->fake->set(['pending' => ['create' => 1]]);
        $s = $this->client()->sandboxes;
        $p = $s->startCreate(template: 'ubuntu-node');
        $this->assertInstanceOf(PendingRequest::class, $p);
        $this->assertSame(RequestKind::Create, RequestKind::ofWorkflowId($p->workflowId));
        $st = $s->getRequest($p->workflowId);
        $this->assertFalse($st->done);
        $this->assertStringStartsWith('Still running.', $st->message);
        $st = $s->getRequest($p->workflowId);
        $this->assertTrue($st->done);
        $this->assertInstanceOf(Sandbox::class, $st->sandbox);
    }

    public function testACreateThatFailsAfterIts202IsThrownWithItsWorkflowId(): void
    {
        $this->fake->set(['pending' => ['create' => 1], 'nextCreateFailure' => FakeRedu::A['quota']]);
        $e = $this->refusal(fn () => $this->client()->sandboxes->create(template: 'ubuntu-node'));
        $this->assertSame('quota_exceeded', $e->errorCode);
        $this->assertSame(409, $e->status);
        $this->assertStringStartsWith('sandbox-create-', (string) $e->workflowId);
    }

    public function testAWaitThatRunsOutIsWaitTimeoutWithTheWorkflowId(): void
    {
        $this->fake->set(['pending' => ['create' => 1000]]);
        $e = $this->refusal(fn () => $this->client(pollInterval: 0.01)->sandboxes->create(template: 'ubuntu-node', waitTimeout: 0.05));
        $this->assertSame(ReduException::WAIT_TIMEOUT, $e->errorCode);
        $this->assertStringStartsWith('sandbox-create-', (string) $e->workflowId);
        $this->assertStringContainsString('Do not create another sandbox', (string) $e->hint);
        $this->assertCount(1, $this->requestsTo('POST', '/^\/v1\/sandboxes$/'));
    }

    public function testACreateIsNeverSentAgainAfterALostAnswer(): void
    {
        $this->fake->inject(['method' => 'POST', 'path' => '/^\/v1\/sandboxes$/', 'after' => true, 'respond' => self::proxyPage(502)]);
        $e = $this->refusal(fn () => $this->client()->sandboxes->create(template: 'ubuntu-node'));
        $this->assertSame('bad_gateway', $e->errorCode);
        $this->assertSame(502, $e->status);
        $this->assertCount(1, $this->requestsTo('POST', '/^\/v1\/sandboxes$/'));
    }

    public function testACreateRepeatedUnderItsKeyGetsTheSameSandbox(): void
    {
        $s = $this->client()->sandboxes;
        $a = $s->create(template: 'ubuntu-node', idempotencyKey: 'my-create-1');
        $b = $s->create(template: 'ubuntu-node', idempotencyKey: 'my-create-1');
        $this->assertSame($a->id, $b->id);
        $this->assertSame('my-create-1', $this->requestsTo('POST', '/^\/v1\/sandboxes$/')[0]['headers']['idempotency-key']);
        $this->assertCount(1, $s->list());
    }

    public function testGetAndList(): void
    {
        $id = $this->fake->addSandbox(['name' => 'one']);
        $this->fake->addSandbox([], 'p2');
        $s = $this->client()->sandboxes;
        $this->assertSame('one', $s->get($id)->name);
        $this->assertCount(1, $s->list());
        $e = $this->refusal(fn () => $this->client(FakeRedu::KEY_OTHER)->sandboxes->get($id));
        $this->assertSame('sandbox_not_found', $e->errorCode);
        $this->assertSame(404, $e->getCode());
        $this->assertSame('No such sandbox in your account.', $e->getMessage());
        $this->assertStringStartsWith('GET /v1/sandboxes lists', (string) $e->hint);
    }

    public function testAReadIsAskedAgainOnA202AndAfterNoAnswerUpToThreeTimes(): void
    {
        $this->fake->set(['pending' => ['list' => 2]]);
        $this->assertSame([], $this->client()->sandboxes->list());
        $this->assertCount(3, $this->requestsTo('GET', '/^\/v1\/sandboxes$/'));

        $this->fake->reset();
        $this->fake->set(['pending' => ['templates' => 5]]);
        $e = $this->refusal(fn () => $this->client()->sandboxes->templates());
        $this->assertSame(ReduException::STILL_PENDING, $e->errorCode);
        $this->assertCount(3, $this->requestsTo('GET', '/templates$/'));

        $this->fake->reset();
        $id = $this->fake->addSandbox();
        $this->fake->inject(['method' => 'GET', 'path' => self::SB, 'times' => 2, 'respond' => self::proxyPage(504)]);
        $this->assertSame($id, $this->client()->sandboxes->get($id)->id);
        $this->assertCount(3, $this->requestsTo('GET', self::SB));
    }

    public function testDeleteAndItsWait(): void
    {
        $s = $this->client()->sandboxes;
        $id = $this->fake->addSandbox();
        $s->delete($id);
        $this->assertSame([], $s->list());
        $this->assertSame('', $this->requestsTo('DELETE', self::SB)[0]['body']);

        $id = $this->fake->addSandbox();
        $this->fake->set(['pending' => ['delete' => 2]]);
        $s->delete($id);
        $this->assertSame([], $s->list());
        $this->assertCount(3, $this->requestsTo('GET', '/requests\/sandbox-delete-/'));

        $id = $this->fake->addSandbox();
        $this->fake->set(['pending' => ['delete' => 1]]);
        $p = $s->startDelete($id);
        $this->assertNotNull($p);
        $this->assertSame(RequestKind::Delete, $s->waitForRequest($p->workflowId)->kind);
    }

    public function testPublicNames(): void
    {
        $s = $this->client()->sandboxes;
        $id = $this->fake->addSandbox(['public' => true, 'name' => 'web']);
        $n = $s->addPublicName($id, 8000);
        $this->assertInstanceOf(PublicName::class, $n);
        $this->assertSame('web-8000-x1.redu.cloud', $n->domain);
        $this->assertSame('https://web-8000-x1.redu.cloud', $n->url);
        $this->assertSame(8000, $n->port);
        $this->assertSame('{"port":8000}', $this->requestsTo('POST', '/\/dns$/')[0]['body']);
        $this->assertCount(1, $s->get($id)->dns);
        $s->removePublicName($id, $n->id);
        $this->assertSame([], $s->get($id)->dns);

        $this->fake->set(['pending' => ['dnsAdd' => 1]]);
        $n = $s->addPublicName($id, 9000, 'app.example.com');
        $this->assertSame('app.example.com', $n->domain);
        $this->fake->set(['pending' => ['dnsRemove' => 1]]);
        $s->removePublicName($id, $n->id);
        $this->assertSame([], $s->get($id)->dns);

        $plain = $this->fake->addSandbox();
        $e = $this->refusal(fn () => $s->addPublicName($plain, 8000));
        $this->assertSame('sandbox_not_public', $e->errorCode);
    }

    public function testExtend(): void
    {
        $s = $this->client()->sandboxes;
        $id = $this->fake->addSandbox(['created_at' => gmdate('Y-m-d\TH:i:s\Z', time() - 86400)]);
        $x = $s->extend($id, 7200);
        $this->assertInstanceOf(ExtendedSandbox::class, $x);
        $this->assertTrue($x->extended);
        $this->assertFalse($x->capped);
        $this->assertNotNull($x->previousExpiresAt);
        $this->assertNotNull($x->maxExpiresAt);
        $this->assertSame('{"timeout_s":7200}', $this->requestsTo('POST', '/\/extend$/')[0]['body']);
        $this->assertArrayNotHasKey('idempotency-key', $this->requestsTo('POST', '/\/extend$/')[0]['headers']);

        $again = $s->extend($id, 60);
        $this->assertFalse($again->extended);

        $this->fake->set(['pending' => ['extend' => 1]]);
        $x = $s->extend($id, 2592000);
        $this->assertTrue($x->capped);

        $p = $s->startExtend($id, 3600, 'keep-1');
        $this->assertInstanceOf(ExtendedSandbox::class, $p);
        $this->assertSame('keep-1', $this->requestsTo('POST', '/\/extend$/')[3]['headers']['idempotency-key']);
    }

    public function testPauseSuspendResume(): void
    {
        $s = $this->client()->sandboxes;
        $id = $this->fake->addSandbox();
        $r = $s->pause($id);
        $this->assertSame('paused', $r->status);
        $this->assertFalse($r->already);
        $this->assertTrue($s->pause($id)->already);
        $this->assertSame('', $this->requestsTo('POST', '/\/pause$/')[0]['body']);
        $e = $this->refusal(fn () => $s->exec($id, 'true'));
        $this->assertSame('sandbox_not_running', $e->errorCode);

        $this->assertSame('running', $s->resume($id)->status);
        $this->fake->set(['pending' => ['state' => 2]]);
        $r = $s->suspend($id);
        $this->assertSame('suspended', $r->status);
        $e = $this->refusal(fn () => $s->pause($id));
        $this->assertSame('sandbox_suspended', $e->errorCode);
        $r = $s->resume($id);
        $this->assertSame('running', $r->status);
        $this->assertSame('disk', $r->from);

        $this->fake->set(['cannotSuspend' => true]);
        $this->assertSame('sandbox_cannot_suspend', $this->refusal(fn () => $s->suspend($id))->errorCode);

        $this->fake->set(['pending' => ['state' => 5]]);
        $p = $s->startPause($id);
        $this->assertInstanceOf(PendingRequest::class, $p);
        $this->assertSame('sandbox-state-' . $id, $p->workflowId);
        $this->assertSame('sandbox_state_busy', $this->refusal(fn () => $s->startResume($id))->errorCode);
        $this->assertSame('paused', $s->waitForRequest($p->workflowId)->state?->status);

        $s->suspend($id);
        $out = $s->exec($id, 'true');
        $this->assertTrue($out->resumed);
        $this->assertSame('running', $s->get($id)->status);
        foreach ($this->requestsTo('POST', '/\/(pause|resume|suspend)$/') as $r) {
            $this->assertArrayNotHasKey('idempotency-key', $r['headers']);
        }
    }

    public function testRequestKinds(): void
    {
        $u = '0f7d1a40-0000-4000-8000-000000000001';
        $this->assertSame(RequestKind::Create, RequestKind::ofWorkflowId("sandbox-create-$u"));
        $this->assertSame(RequestKind::Delete, RequestKind::ofWorkflowId("sandbox-delete-$u-$u"));
        $this->assertSame(RequestKind::AddPublicName, RequestKind::ofWorkflowId("sandbox-dns-add-$u-80"));
        $this->assertSame(RequestKind::RemovePublicName, RequestKind::ofWorkflowId("SANDBOX-DNS-REMOVE-$u-1-$u"));
        $this->assertSame(RequestKind::Terminal, RequestKind::ofWorkflowId("sandbox-terminal-$u"));
        $this->assertSame(RequestKind::Extend, RequestKind::ofWorkflowId("sandbox-extend-$u-$u"));
        $this->assertSame(RequestKind::StateChange, RequestKind::ofWorkflowId("sandbox-state-$u"));
        $this->assertNull(RequestKind::ofWorkflowId('sandbox-exec-x'));
        $this->assertSame(2400.0, RequestKind::Create->limitSeconds());
        $this->assertSame(600.0, RequestKind::Extend->limitSeconds());
        $this->assertSame(2100.0, RequestKind::StateChange->limitSeconds());
    }

    public function testARequestOfAnotherAccountIsNotFound(): void
    {
        $this->fake->set(['pending' => ['create' => 1]]);
        $p = $this->client()->sandboxes->startCreate(template: 'ubuntu-node');
        $this->assertInstanceOf(PendingRequest::class, $p);
        $e = $this->refusal(fn () => $this->client(FakeRedu::KEY_OTHER)->sandboxes->waitForRequest($p->workflowId));
        $this->assertSame('sandbox_request_not_found', $e->errorCode);
        $this->assertSame($p->workflowId, $e->workflowId);
    }

    public function testAWaitReadsAgainAfterNoAnswerAndOnceAfterSandboxRequestFailed(): void
    {
        $s = $this->client()->sandboxes;
        $this->fake->set(['pending' => ['create' => 1]]);
        $p = $s->startCreate(template: 'ubuntu-node');
        $this->assertInstanceOf(PendingRequest::class, $p);
        $this->fake->inject(['method' => 'GET', 'path' => '/requests/', 'times' => 2, 'respond' => self::proxyPage(502)]);
        $this->fake->inject(['method' => 'GET', 'path' => '/requests/', 'times' => 1, 'respond' => ['status' => 500, 'body' => ['error' => ['code' => 'sandbox_request_failed', 'message' => 'The sandbox request failed.']]]]);
        $this->assertTrue($s->waitForRequest($p->workflowId)->done);

        $this->fake->set(['pending' => ['create' => 1]]);
        $p = $s->startCreate(template: 'ubuntu-node');
        $this->assertInstanceOf(PendingRequest::class, $p);
        $this->fake->inject(['method' => 'GET', 'path' => '/requests/', 'times' => 2, 'respond' => ['status' => 500, 'body' => ['error' => ['code' => 'sandbox_request_failed', 'message' => 'The sandbox request failed.']]]]);
        $e = $this->refusal(fn () => $s->waitForRequest($p->workflowId));
        $this->assertSame('sandbox_request_failed', $e->errorCode);
        $this->assertSame($p->workflowId, $e->workflowId);
    }

    public function testCapabilities(): void
    {
        $this->assertTrue($this->client()->sandboxesEnabled());
        $this->assertFalse($this->client(FakeRedu::KEY_CLOSED)->sandboxesEnabled());
        $this->assertSame('redu.cloud', $this->client()->capabilities()['service']);
    }
}
