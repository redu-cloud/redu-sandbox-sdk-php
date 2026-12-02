<?php

declare(strict_types=1);

namespace Redu\Sandbox\Tests;

use Redu\Sandbox\PendingRequest;
use Redu\Sandbox\ReduException;
use Redu\Sandbox\RequestKind;
use Redu\Sandbox\ResizedSandbox;
use Redu\Sandbox\Sandboxes;
use Redu\Sandbox\Tests\Fake\FakeRedu;
use Redu\Sandbox\Tests\Support\ReduTestCase;

/** A create's size and private network (20 Nov 2026), and the live resize. */
final class ResizeTest extends ReduTestCase
{
    private const CREATE = '/^\/v1\/sandboxes$/';
    private const RESIZE = '/\/resize$/';

    /** @return array<string, mixed> the body of the last request to the path */
    private function lastBody(string $method, string $path): array
    {
        $r = $this->requestsTo($method, $path);
        return json_decode(end($r)['body'], true);
    }

    /** @param callable(): mixed $fn */
    private function refused(callable $fn): \InvalidArgumentException
    {
        try {
            $fn();
        } catch (\InvalidArgumentException $e) {
            return $e;
        }
        $this->fail('expected an InvalidArgumentException');
    }

    // -- a create's size and network -----------------------------------------------------------------------

    public function testACreateSendsItsSizeAndNetworkAndEveryReadShowsThem(): void
    {
        $s = $this->client()->sandboxes;
        $sb = $s->create(template: 'ubuntu-node', vcpus: 2, memoryMb: 2048, diskGb: 8, networkId: FakeRedu::NETWORK_ID);
        $this->assertSame(['template' => 'ubuntu-node', 'vcpus' => 2, 'memory_mb' => 2048, 'disk_gb' => 8, 'network_id' => FakeRedu::NETWORK_ID],
            $this->lastBody('POST', self::CREATE));
        $this->assertSame([2, 2048, 10, FakeRedu::NETWORK_ID], [$sb->vcpus, $sb->memoryMb, $sb->diskGb, $sb->networkId]);
        $g = $s->get($sb->id);
        $this->assertSame([2, 2048, 10, FakeRedu::NETWORK_ID], [$g->vcpus, $g->memoryMb, $g->diskGb, $g->networkId]);
        // left out: the template's own size, and no network
        $t = $s->create(template: 'ubuntu-node');
        $this->assertSame(['template' => 'ubuntu-node'], $this->lastBody('POST', self::CREATE));
        $this->assertSame([1, 1024, 10, null], [$t->vcpus, $t->memoryMb, $t->diskGb, $t->networkId]);
    }

    public function testWhatTheClientRefusesBeforeSending(): void
    {
        $s = $this->client()->sandboxes;
        $snap = $this->fake->addSnapshot();
        $this->assertStringContainsString("snapshot's size", $this->refused(fn () => $s->create(snapshot: $snap['id'], vcpus: 2))->getMessage());
        $this->assertStringContainsString('not both', $this->refused(fn () => $s->create(template: 'ubuntu-node', public: true, networkId: FakeRedu::NETWORK_ID))->getMessage());
        $this->refused(fn () => $s->create(template: 'ubuntu-node', networkId: ''));
        $this->assertSame([], $this->requestsTo('POST', self::CREATE));
    }

    public function testTheBoundsAreRedusToCheck(): void
    {
        $s = $this->client()->sandboxes;
        $e = $this->refusal(fn () => $s->create(template: 'ubuntu-node', memoryMb: 3000));
        $this->assertSame(['validation_error', ['memory_mb']], [$e->errorCode, $e->details[0]['path']]);
        $e = $this->refusal(fn () => $s->create(template: 'ubuntu-node', vcpus: 5));
        $this->assertSame(['vcpus'], $e->details[0]['path']);
        $e = $this->refusal(fn () => $s->create(template: 'ubuntu-node', networkId: '33333333-3333-4333-8333-333333333333'));
        $this->assertSame([404, ReduException::NETWORK_NOT_FOUND], [$e->status, $e->errorCode]);
        $this->assertStringContainsString('private_networks', (string) $e->hint);
        $this->fake->inject(['method' => 'POST', 'respond' => ['status' => 400, 'body' => ['error' => ['code' => 'size_unsupported', 'message' => 'This template cannot be made at that size.']]]]);
        $e = $this->refusal(fn () => $s->create(template: 'ubuntu-node', vcpus: 4));
        $this->assertSame(ReduException::SIZE_UNSUPPORTED, $e->errorCode);
    }

    // -- resize --------------------------------------------------------------------------------------------

    public function testAResizeAnswersTheSandboxAtItsNewSize(): void
    {
        $s = $this->client()->sandboxes;
        $id = $this->fake->addSandbox(['vcpus' => 1, 'memory_mb' => 1024, 'disk_gb' => 10]);
        $r = $s->resize($id, vcpus: 2, memoryMb: 2048);
        $this->assertSame(['vcpus' => 2, 'memory_mb' => 2048], $this->lastBody('POST', self::RESIZE));
        $this->assertInstanceOf(ResizedSandbox::class, $r);
        $this->assertSame([$id, 2, 2048, 10], [$r->id, $r->vcpus, $r->memoryMb, $r->diskGb]);
        $this->assertSame([1, 1024, 2, 2048], [$r->resizedFrom->vcpus, $r->resizedFrom->memoryMb, $r->resizedTo->vcpus, $r->resizedTo->memoryMb]);
        $this->assertSame(['GBP', 0.024], [$r->price?->currency, $r->price?->idlePerHour]);
        // only the fields given are sent
        $s->resize($id, memoryMb: 4096);
        $this->assertSame(['memory_mb' => 4096], $this->lastBody('POST', self::RESIZE));
        $this->assertSame(4096, $s->get($id)->memoryMb);
    }

    public function testWhatTheClientRefusesBeforeSendingAResize(): void
    {
        $s = $this->client()->sandboxes;
        $id = $this->fake->addSandbox();
        $this->refused(fn () => $s->resize($id));
        $this->refused(fn () => $s->resize('', vcpus: 2));
        $this->assertSame([], $this->requestsTo('POST', self::RESIZE));
        $e = $this->refusal(fn () => $s->resize($id, vcpus: 5));
        $this->assertSame(['vcpus'], $e->details[0]['path']);
    }

    public function testA202IsFollowedThroughTheRequest(): void
    {
        $s = $this->client()->sandboxes;
        $id = $this->fake->addSandbox();
        $this->fake->set(['pending' => ['resize' => 2]]);
        $this->assertSame(3, $s->resize($id, vcpus: 3)->vcpus);
        $this->assertCount(3, $this->requestsTo('GET', '/^\/v1\/sandboxes\/requests\/sandbox-resize-' . $id . '$/'));
        $this->assertSame(RequestKind::Resize, RequestKind::ofWorkflowId('sandbox-resize-' . $id));
        $this->assertSame(1200.0, RequestKind::Resize->limitSeconds());
    }

    public function testStartResizeHandsTheRequestBackAndTheRequestReadsAsAResize(): void
    {
        $s = $this->client()->sandboxes;
        $id = $this->fake->addSandbox();
        $this->fake->set(['pending' => ['resize' => 1]]);
        $p = $s->startResize($id, vcpus: 2);
        $this->assertInstanceOf(PendingRequest::class, $p);
        $this->assertSame('sandbox-resize-' . $id, $p->workflowId);
        $this->assertFalse($s->getRequest($p->workflowId)->done);
        $st = $s->getRequest($p->workflowId);
        $this->assertTrue($st->done);
        $this->assertSame(RequestKind::Resize, $st->kind);
        $this->assertSame(2, $st->resized?->resizedTo->vcpus);
    }

    public function testResizeNotAvailableAndResizeBusy(): void
    {
        $s = $this->client()->sandboxes;
        $id = $this->fake->addSandbox();
        $this->fake->set(['resizeOffered' => false]);
        $e = $this->refusal(fn () => $s->resize($id, vcpus: 2));
        $this->assertSame([409, ReduException::RESIZE_NOT_AVAILABLE], [$e->status, $e->errorCode]);
        $this->fake->set(['resizeOffered' => true, 'pending' => ['resize' => 5]]);
        $s->startResize($id, vcpus: 2);
        $e = $this->refusal(fn () => $s->resize($id, vcpus: 3));
        $this->assertSame([ReduException::RESIZE_BUSY, 'sandbox-resize-' . $id], [$e->errorCode, $e->workflowId]);
    }

    public function testALostOutcomeIsThrownAndNeverSentAgain(): void
    {
        $s = $this->client()->sandboxes;
        $id = $this->fake->addSandbox();
        $this->fake->inject(['method' => 'POST', 'path' => self::RESIZE, 'respond' => ['status' => 502, 'body' => ['error' => [
            'code' => 'resize_outcome_unknown', 'message' => 'The resize may not have finished: its answer was lost.']]]]);
        $e = $this->refusal(fn () => $s->resize($id, vcpus: 2));
        $this->assertSame(ReduException::RESIZE_OUTCOME_UNKNOWN, $e->errorCode);
        $this->assertCount(1, $this->requestsTo('POST', self::RESIZE));
    }

    public function testTheNewCodesAreRedusAnswers(): void
    {
        foreach ([ReduException::RESIZE_NOT_AVAILABLE, ReduException::RESIZE_OUT_OF_RANGE, ReduException::RESIZE_REFUSED,
            ReduException::RESIZE_FAILED, ReduException::RESIZE_INCOMPLETE, ReduException::RESIZE_OUTCOME_UNKNOWN,
            ReduException::RESIZE_LIMIT_REACHED, ReduException::RESIZE_BUSY, ReduException::SIZE_UNSUPPORTED,
            ReduException::NETWORK_NOT_FOUND, ReduException::NETWORK_UNUSABLE, ReduException::EVENT_LOG_UNREADABLE,
            ReduException::TOO_MANY_LOG_READS] as $code) {
            $this->assertContains($code, Sandboxes::SANDBOX_ANSWER_CODES);
        }
    }
}
