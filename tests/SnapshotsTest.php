<?php

declare(strict_types=1);

namespace Redu\Sandbox\Tests;

use Redu\Sandbox\PendingRequest;
use Redu\Sandbox\ReduException;
use Redu\Sandbox\RequestKind;
use Redu\Sandbox\Sandbox;
use Redu\Sandbox\Sandboxes;
use Redu\Sandbox\Snapshot;
use Redu\Sandbox\Tests\Fake\FakeRedu;
use Redu\Sandbox\Tests\Support\ReduTestCase;

/** Snapshots: take, list, get, delete, and a create from one, with the answers that say how a take ended. */
final class SnapshotsTest extends ReduTestCase
{
    private string $id;

    protected function setUp(): void
    {
        parent::setUp();
        $this->id = $this->fake->addSandbox();
    }

    private const TAKE = '/\/snapshots$/';
    private const NO_SUCH = '00000000-0000-4000-8000-000000000000';

    public function testTakeListGetDelete(): void
    {
        $s = $this->client()->sandboxes;
        $snap = $s->takeSnapshot($this->id, 'before-upgrade');
        $this->assertInstanceOf(Snapshot::class, $snap);
        $this->assertSame(['before-upgrade', $this->id, 'ubuntu-node', Snapshot::AVAILABLE], [$snap->name, $snap->sandboxId, $snap->template, $snap->status]);
        $this->assertTrue($snap->isAvailable());
        $this->assertSame(1234567890, $snap->sizeBytes);
        $this->assertSame([1, 1024, 4], [$snap->vcpus, $snap->memoryMb, $snap->diskGb]);
        $take = $this->requestsTo('POST', self::TAKE)[0];
        $this->assertSame('{"name":"before-upgrade"}', $take['body']);
        $this->assertArrayNotHasKey('idempotency-key', $take['headers']);

        $this->assertSame([$snap->id], array_map(static fn (Snapshot $x) => $x->id, $s->listSnapshots()));
        $this->assertSame($snap->id, $s->getSnapshot($snap->id)->id);
        $s->deleteSnapshot($snap->id);
        $this->assertSame('', $this->requestsTo('DELETE', '/^\/v1\/sandboxes\/snapshots\//')[0]['body']);
        $this->assertSame([], $s->listSnapshots());
        $e = $this->refusal(fn () => $s->getSnapshot($snap->id));
        $this->assertSame(ReduException::SNAPSHOT_NOT_FOUND, $e->errorCode);
        $this->assertSame(404, $e->status);
        $this->assertSame('GET /v1/sandboxes/snapshots lists your snapshots.', $e->hint);
    }

    public function testATakeWithoutANameSendsAnEmptyObject(): void
    {
        $this->assertNull($this->client()->sandboxes->takeSnapshot($this->id)->name);
        $this->assertSame('{}', $this->requestsTo('POST', self::TAKE)[0]['body']);
    }

    public function testA202TakeIsWaitedOn(): void
    {
        $this->fake->set(['pending' => ['snapshot' => 2]]);
        $snap = $this->client()->sandboxes->takeSnapshot($this->id, 'slow');
        $this->assertSame('slow', $snap->name);
        $this->assertCount(3, $this->requestsTo('GET', '/^\/v1\/sandboxes\/requests\/sandbox-snapshot-' . $this->id . '$/'));
        $this->assertCount(1, $this->requestsTo('POST', self::TAKE));
    }

    public function testStartTakeSnapshotHandsThe202BackAndSendsTheKey(): void
    {
        $this->fake->set(['pending' => ['snapshot' => 1]]);
        $s = $this->client()->sandboxes;
        $p = $s->startTakeSnapshot($this->id, idempotencyKey: 'snap-1');
        $this->assertInstanceOf(PendingRequest::class, $p);
        $this->assertSame('sandbox-snapshot-' . $this->id, $p->workflowId);
        $this->assertSame('snap-1', $this->requestsTo('POST', self::TAKE)[0]['headers']['idempotency-key']);
        $st = $s->getRequest($p->workflowId);
        $this->assertFalse($st->done);
        $this->assertSame(RequestKind::Snapshot, $st->kind);
        $st = $s->waitForRequest($p->workflowId);
        $this->assertTrue($st->done);
        $this->assertInstanceOf(Snapshot::class, $st->snapshot);
        $this->assertSame($this->id, $st->snapshot->sandboxId);
        // the same key again gets the first answer back, not a second snapshot
        $again = $s->startTakeSnapshot($this->id, idempotencyKey: 'snap-1');
        $this->assertInstanceOf(PendingRequest::class, $again);
        $this->assertSame($p->workflowId, $again->workflowId);
        $this->assertSame(1, $this->fake->state()['snapshotsTaken']);
    }

    public function testATakeAlreadyUnderWayNamesIt(): void
    {
        $this->fake->set(['pending' => ['snapshot' => 1]]);
        $s = $this->client()->sandboxes;
        $s->startTakeSnapshot($this->id);
        $e = $this->refusal(fn () => $s->takeSnapshot($this->id));
        $this->assertSame(ReduException::SNAPSHOT_IN_PROGRESS, $e->errorCode);
        $this->assertSame(409, $e->status);
        $this->assertSame('sandbox-snapshot-' . $this->id, $e->workflowId);
        $this->assertSame(RequestKind::Snapshot, $s->waitForRequest((string) $e->workflowId)->kind);
    }

    public function testTakeRefusals(): void
    {
        $s = $this->client()->sandboxes;
        $cmd = $s->startCommand($this->id, 'sleep 100');
        $e = $this->refusal(fn () => $s->takeSnapshot($this->id));
        $this->assertSame(ReduException::SNAPSHOT_SANDBOX_BUSY, $e->errorCode);
        $this->assertSame('sandbox_busy_for_snapshot', $e->errorCode);
        $this->assertSame(409, $e->status);
        $s->stopCommand($this->id, $cmd->id, 'KILL');

        $s->suspend($this->id);
        $e = $this->refusal(fn () => $s->takeSnapshot($this->id));
        $this->assertSame(ReduException::SNAPSHOT_NOT_POSSIBLE, $e->errorCode);
        $s->resume($this->id);

        for ($i = 0; $i < FakeRedu::SNAPSHOT_LIMIT; $i++) {
            $this->fake->addSnapshot();
        }
        $e = $this->refusal(fn () => $s->takeSnapshot($this->id));
        $this->assertSame(ReduException::SNAPSHOT_LIMIT_REACHED, $e->errorCode);
        $this->assertSame(409, $e->status);

        $e = $this->refusal(fn () => $s->takeSnapshot(self::NO_SUCH));
        $this->assertSame('sandbox_not_found', $e->errorCode);
        $this->assertSame(0, $this->fake->state()['snapshotsTaken']);
        $this->expectException(\InvalidArgumentException::class);
        $s->takeSnapshot('');
    }

    public function testNotTakenAndOutcomeUnknownAreToldApart(): void
    {
        $s = $this->client()->sandboxes;
        $this->fake->set(['nextSnapshotFailure' => FakeRedu::A['snapshot_not_taken']]);
        $e = $this->refusal(fn () => $s->takeSnapshot($this->id));
        $this->assertSame(ReduException::SNAPSHOT_NOT_TAKEN, $e->errorCode);
        $this->assertSame(503, $e->status);
        $this->assertSame('It is safe to try again.', $e->hint);

        $this->fake->set(['nextSnapshotFailure' => FakeRedu::A['snapshot_outcome_unknown']]);
        $e = $this->refusal(fn () => $s->takeSnapshot($this->id));
        $this->assertSame(ReduException::SNAPSHOT_OUTCOME_UNKNOWN, $e->errorCode);
        $this->assertNotSame(ReduException::SNAPSHOT_NOT_TAKEN, $e->errorCode);
        $this->assertSame(503, $e->status);
        $this->assertStringStartsWith('Wait a few minutes before you take another.', (string) $e->hint);
        // neither is sent again by the client: a 503 with redu's own code is its answer, not a lost one
        $this->assertCount(2, $this->requestsTo('POST', self::TAKE));
        $this->assertNotSame(ReduException::SNAPSHOT_NOT_TAKEN, ReduException::SNAPSHOT_OUTCOME_UNKNOWN);
    }

    /**
     * A take that answers snapshot_outcome_unknown has ended without a record of redu's: a snapshot's take throws
     * SNAPSHOT_OUTCOME_UNKNOWN before the snapshot's record, the only writer of a snapshot's row, and
     * GET /v1/sandboxes/snapshots answers only recorded snapshots. A snapshot it made is
     * never listed, so nothing this client says may send a caller to listSnapshots() to find out whether it was taken:
     * an empty list there would read as "nothing was taken".
     */
    public function testOutcomeUnknownNeverSendsTheCallerToTheList(): void
    {
        $this->fake->set(['nextSnapshotFailure' => FakeRedu::A['snapshot_outcome_unknown']]);
        $e = $this->refusal(fn () => $this->client()->sandboxes->takeSnapshot($this->id));
        $this->assertStringContainsString('without being listed', (string) $e->hint, "redu's own hint reaches the caller unchanged");

        $readme = (string) file_get_contents(\dirname(__DIR__) . '/README.md');
        $found = preg_match('/if \(\$e->errorCode === Redu\\\\Sandbox\\\\ReduException::SNAPSHOT_OUTCOME_UNKNOWN\) \{\n(.*?)\n    \}/s', $readme, $m);
        $this->assertSame(1, $found, "the README's example of SNAPSHOT_OUTCOME_UNKNOWN");
        $code = array_filter(explode("\n", $m[1]), static fn (string $l): bool => !str_starts_with(ltrim($l), '//'));
        $this->assertStringNotContainsString('listSnapshots', implode("\n", $code));
        $this->assertStringContainsString('without being listed', $m[1]);

        $docs = [
            (string) (new \ReflectionClassConstant(ReduException::class, 'SNAPSHOT_OUTCOME_UNKNOWN'))->getDocComment(),
            (string) (new \ReflectionMethod(Sandboxes::class, 'takeSnapshot'))->getDocComment(),
        ];
        foreach ($docs as $i => $doc) {
            $text = (string) preg_replace('/\s*\n\s*\*\s?/', ' ', $doc);
            $this->assertStringContainsString('without being listed', $text, "doc $i");
            $this->assertStringNotContainsString('list the snapshots', $text, "doc $i");
        }
    }

    public function testAnOutcomeAfterA202EndsTheWaitAtOnce(): void
    {
        $s = $this->client()->sandboxes;
        foreach ([ReduException::SNAPSHOT_OUTCOME_UNKNOWN, ReduException::SNAPSHOT_NOT_TAKEN] as $code) {
            $before = \count($this->requestsTo('GET', '/requests/'));
            $this->fake->set(['pending' => ['snapshot' => 1], 'nextSnapshotFailure' => FakeRedu::A[$code]]);
            $e = $this->refusal(fn () => $s->takeSnapshot($this->id, waitTimeout: 5.0));
            $this->assertSame($code, $e->errorCode);
            $this->assertSame('sandbox-snapshot-' . $this->id, $e->workflowId);
            // one read that said "still running", one that answered how it ended: never read again as no answer
            $this->assertCount($before + 2, $this->requestsTo('GET', '/requests/'));
        }
    }

    public function testATakeWhoseAnswerWasLostIsNeverSentAgain(): void
    {
        $this->fake->inject(['method' => 'POST', 'path' => self::TAKE, 'after' => true, 'respond' => self::proxyPage(502)]);
        $s = $this->client()->sandboxes;
        $e = $this->refusal(fn () => $s->takeSnapshot($this->id, 'lost'));
        $this->assertSame('bad_gateway', $e->errorCode);
        $this->assertCount(1, $this->requestsTo('POST', self::TAKE));
        // it was taken: the list shows it
        $this->assertSame(1, $this->fake->state()['snapshotsTaken']);
        $this->assertSame(['lost'], array_map(static fn (Snapshot $x) => $x->name, $s->listSnapshots()));

        $this->fake->inject(['method' => 'POST', 'path' => self::TAKE, 'delayMs' => 600]);
        $e = $this->refusal(fn () => $this->client(requestTimeout: 0.2)->sandboxes->takeSnapshot($this->id, 'slow'));
        $this->assertSame(ReduException::NETWORK_ERROR, $e->errorCode);
        usleep(600_000);
        $this->assertCount(2, $this->requestsTo('POST', self::TAKE));
    }

    public function testATakeThatWaitsTooLongSaysTheSnapshotMayStillBeTaken(): void
    {
        $this->fake->set(['pending' => ['snapshot' => 1000]]);
        $e = $this->refusal(fn () => $this->client(pollInterval: 0.01)->sandboxes->takeSnapshot($this->id, waitTimeout: 0.05));
        $this->assertSame(ReduException::WAIT_TIMEOUT, $e->errorCode);
        $this->assertSame('sandbox-snapshot-' . $this->id, $e->workflowId);
        $this->assertStringContainsString('listSnapshots() shows it', (string) $e->hint);
        $this->assertCount(1, $this->requestsTo('POST', self::TAKE));
    }

    public function testSnapshotReadsAskAgainOnA202(): void
    {
        $s = $this->client()->sandboxes;
        $snap = $this->fake->addSnapshot();
        $this->fake->set(['pending' => ['snapshots' => 2]]);
        $this->assertSame([$snap['id']], array_map(static fn (Snapshot $x) => $x->id, $s->listSnapshots()));
        $this->assertCount(3, $this->requestsTo('GET', '/^\/v1\/sandboxes\/snapshots$/'));
        $this->fake->set(['pending' => ['snapshotGet' => 1]]);
        $this->assertSame($snap['id'], $s->getSnapshot($snap['id'])->id);
        $this->assertCount(2, $this->requestsTo('GET', '/^\/v1\/sandboxes\/snapshots\/' . FakeRedu::UUID . '$/'));

        $e = $this->refusal(fn () => $s->getSnapshot('not-a-uuid'));
        $this->assertSame('validation_error', $e->errorCode);
        $other = $this->fake->addSnapshot([], 'p2');
        $this->assertSame(ReduException::SNAPSHOT_NOT_FOUND, $this->refusal(fn () => $s->getSnapshot($other['id']))->errorCode);
        $this->assertSame([$snap['id']], array_map(static fn (Snapshot $x) => $x->id, $s->listSnapshots()), 'only the account\'s own');
    }

    public function testA202DeleteAndItsRefusals(): void
    {
        $s = $this->client()->sandboxes;
        $a = $this->fake->addSnapshot();
        $this->fake->set(['pending' => ['snapshotDelete' => 2]]);
        $s->deleteSnapshot($a['id']);
        $this->assertTrue($this->fake->state()['snapshots'][$a['id']]['deleted']);
        $this->assertCount(3, $this->requestsTo('GET', '/requests\/sandbox-snapshot-delete-/'));

        $b = $this->fake->addSnapshot();
        $this->fake->set(['pending' => ['snapshotDelete' => 1]]);
        $p = $s->startDeleteSnapshot($b['id']);
        $this->assertInstanceOf(PendingRequest::class, $p);
        $this->assertStringStartsWith('sandbox-snapshot-delete-' . $b['id'] . '-', $p->workflowId);
        $st = $s->waitForRequest($p->workflowId);
        $this->assertTrue($st->done);
        $this->assertSame(RequestKind::DeleteSnapshot, $st->kind);
        $this->assertNull($s->startDeleteSnapshot($this->fake->addSnapshot()['id']), 'a 204 at once');

        $taking = $this->fake->addSnapshot(['status' => Snapshot::CREATING]);
        $e = $this->refusal(fn () => $s->deleteSnapshot($taking['id']));
        $this->assertSame(ReduException::SNAPSHOT_DELETING, $e->errorCode);
        $this->assertSame(409, $e->status);
        $this->assertSame(ReduException::SNAPSHOT_NOT_FOUND, $this->refusal(fn () => $s->deleteSnapshot($a['id']))->errorCode);
    }

    public function testCreateFromASnapshot(): void
    {
        $s = $this->client()->sandboxes;
        $snap = $this->fake->addSnapshot(['template' => 'python']);
        $sb = $s->create(snapshot: $snap['id'], name: 'again', timeoutS: 600);
        $this->assertSame(['snapshot' => $snap['id'], 'name' => 'again', 'timeout_s' => 600], json_decode($this->requestsTo('POST', '/^\/v1\/sandboxes$/')[0]['body'], true));
        $this->assertSame($snap['id'], $sb->fromSnapshot);
        $this->assertNull($sb->forkedFrom);
        $this->assertSame('python', $sb->template, 'a create from a snapshot is recorded with its template');
        $this->assertSame($snap['id'], $s->get($sb->id)->fromSnapshot);

        // a 202 is waited on as a create's is
        $this->fake->set(['pending' => ['create' => 1]]);
        $sb = $s->create(snapshot: $snap['id']);
        $this->assertSame($snap['id'], $sb->fromSnapshot);
        $this->assertCount(2, $this->requestsTo('GET', '/requests\/sandbox-create-/'));
    }

    public function testExactlyOneOfTemplateAndSnapshot(): void
    {
        $s = $this->client()->sandboxes;
        foreach ([
            static fn () => $s->create(),
            static fn () => $s->create(template: 'ubuntu-node', snapshot: self::NO_SUCH),
            static fn () => $s->startCreate(snapshot: ''),
            static fn () => $s->startCreate(template: ''),
            static fn () => $s->startCreate(template: '', snapshot: self::NO_SUCH),
        ] as $i => $call) {
            try {
                $call();
                $this->fail("case $i was not refused");
            } catch (\InvalidArgumentException) {
            }
        }
        $this->assertSame([], $this->fake->seen(), 'nothing was sent');
        // the calls written before snapshots existed send what they sent before
        $s->create('ubuntu-node');
        $s->create('ubuntu-node', 'named', 600);
        $s->create(template: 'ubuntu-node');
        $bodies = array_map(static fn (array $r) => $r['body'], $this->requestsTo('POST', '/^\/v1\/sandboxes$/'));
        $this->assertSame(['{"template":"ubuntu-node"}', '{"template":"ubuntu-node","name":"named","timeout_s":600}', '{"template":"ubuntu-node"}'], $bodies);
    }

    public function testCreateFromASnapshotRefusals(): void
    {
        $s = $this->client()->sandboxes;
        $e = $this->refusal(fn () => $s->create(snapshot: self::NO_SUCH));
        $this->assertSame(ReduException::SNAPSHOT_NOT_FOUND, $e->errorCode);
        $taking = $this->fake->addSnapshot(['status' => Snapshot::CREATING]);
        $e = $this->refusal(fn () => $s->create(snapshot: $taking['id']));
        $this->assertSame(ReduException::SNAPSHOT_UNAVAILABLE, $e->errorCode);
        $this->assertSame(409, $e->status);
        $other = $this->fake->addSnapshot([], 'p2');
        $this->assertSame(ReduException::SNAPSHOT_NOT_FOUND, $this->refusal(fn () => $s->create(snapshot: $other['id']))->errorCode);
        $e = $this->refusal(fn () => $s->create(snapshot: 'not-a-uuid'));
        $this->assertSame('validation_error', $e->errorCode);
        $this->assertSame(['snapshot'], $e->details[0]['path'] ?? null);
        $this->assertSame([$this->id], self::ids($s->list()), 'nothing was made');
    }

    /**
     * @param list<Sandbox> $sandboxes
     *
     * @return list<string>
     */
    private static function ids(array $sandboxes): array
    {
        return array_map(static fn (Sandbox $x) => $x->id, $sandboxes);
    }

    public function testSnapshotServerUnavailableIsThrownAndNeverSentAgain(): void
    {
        $s = $this->client()->sandboxes;
        $snap = $this->fake->addSnapshot();
        $this->fake->set(['snapshotServerDown' => true]);
        $e = $this->refusal(fn () => $s->create(snapshot: $snap['id']));
        $this->assertSame([ReduException::SNAPSHOT_SERVER_UNAVAILABLE, 503], [$e->errorCode, $e->status]);
        $this->assertCount(1, $this->requestsTo('POST', '/^\/v1\/sandboxes$/'));

        // after a 202 it is how the create ended: thrown at once with its workflow id, not waited on to the limit
        $this->fake->set(['snapshotServerDown' => true, 'pending' => ['create' => 1]]);
        $e = $this->refusal(fn () => $s->create(snapshot: $snap['id'], waitTimeout: 5.0));
        $this->assertSame(ReduException::SNAPSHOT_SERVER_UNAVAILABLE, $e->errorCode);
        $this->assertStringStartsWith('sandbox-create-', (string) $e->workflowId);
        $this->assertCount(2, $this->requestsTo('GET', '/requests\/sandbox-create-/'));
        $this->assertSame([$this->id], self::ids($s->list()), 'nothing was made');
    }

    public function testRequestKindsOfTheNewRequests(): void
    {
        $u = '0b1c2d3e-4f50-4617-8899-aabbccddeeff';
        $this->assertSame(RequestKind::Snapshot, RequestKind::ofWorkflowId("sandbox-snapshot-$u"));
        $this->assertSame(RequestKind::Snapshot, RequestKind::ofWorkflowId('sandbox-snapshot-' . strtoupper($u)));
        $this->assertSame(RequestKind::DeleteSnapshot, RequestKind::ofWorkflowId("sandbox-snapshot-delete-$u-$u"));
        $this->assertNull(RequestKind::ofWorkflowId("sandbox-snapshot-get-$u-$u"));
        $this->assertNull(RequestKind::ofWorkflowId("sandbox-snapshots-p1-$u"));
        $this->assertNull(RequestKind::ofWorkflowId("sandbox-snapshot-$u-extra"));
        $this->assertSame(RequestKind::Fork, RequestKind::ofWorkflowId("sandbox-fork-$u"));
        $this->assertNull(RequestKind::ofWorkflowId("sandbox-egress-log-$u-0-200"));
        // each one's limit is its workflow's execution timeout (a take 40 m, its delete 30 m, a fork 45 m)
        $this->assertSame(2400.0, RequestKind::Snapshot->limitSeconds());
        $this->assertSame(1800.0, RequestKind::DeleteSnapshot->limitSeconds());
        $this->assertSame(2700.0, RequestKind::Fork->limitSeconds());
    }

    public function testEveryNewCodeIsOneOfRedusAnswers(): void
    {
        $codes = [
            ReduException::SNAPSHOT_NOT_FOUND, ReduException::SNAPSHOT_LIMIT_REACHED, ReduException::SNAPSHOT_SANDBOX_BUSY,
            ReduException::SNAPSHOT_NOT_POSSIBLE, ReduException::SNAPSHOT_NOT_TAKEN, ReduException::SNAPSHOT_OUTCOME_UNKNOWN,
            ReduException::SNAPSHOT_UNAVAILABLE, ReduException::SNAPSHOT_SERVER_UNAVAILABLE, ReduException::SNAPSHOT_DELETING,
            ReduException::SNAPSHOT_IN_PROGRESS, ReduException::FORK_NOT_NOW, ReduException::FORK_UNSUPPORTED, ReduException::FORK_NO_ROOM,
        ];
        $this->assertCount(13, array_unique($codes));
        foreach ($codes as $code) {
            $this->assertContains($code, Sandboxes::SANDBOX_ANSWER_CODES);
        }
        // the constants are redu's own codes, as the API answers them
        $answered = array_map(static fn (array $a) => $a[1], FakeRedu::A);
        foreach (array_diff($codes, [ReduException::SNAPSHOT_IN_PROGRESS]) as $code) {
            $this->assertContains($code, $answered);
        }
    }

    public function testASandboxMadeFromASnapshotReadsBackAsOne(): void
    {
        $snap = $this->fake->addSnapshot();
        $sb = $this->client()->sandboxes->create(snapshot: $snap['id']);
        $this->assertInstanceOf(Sandbox::class, $sb);
        $listed = $this->client()->sandboxes->list();
        $this->assertSame([null, $snap['id']], array_map(static fn (Sandbox $x) => $x->fromSnapshot, $listed));
    }
}
