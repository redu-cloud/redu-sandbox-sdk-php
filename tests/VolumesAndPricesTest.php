<?php

declare(strict_types=1);

namespace Redu\Sandbox\Tests;

use Redu\Sandbox\ReduException;
use Redu\Sandbox\Sandbox;
use Redu\Sandbox\SandboxPrice;
use Redu\Sandbox\SandboxResizeRange;
use Redu\Sandbox\Sandboxes;
use Redu\Sandbox\Snapshot;
use Redu\Sandbox\SnapshotPrice;
use Redu\Sandbox\Tests\Fake\FakeRedu;
use Redu\Sandbox\Tests\Support\ReduTestCase;
use Redu\Sandbox\VolumeMount;

/** Volumes at create, each sandbox's own resize range, and the storage prices of templates and snapshots. */
final class VolumesAndPricesTest extends ReduTestCase
{
    private const CREATE = '/^\/v1\/sandboxes$/';
    private const V1 = '6a0e3c43-0d7e-4b8e-9b1f-2a6f5f1b9c01';
    private const V2 = '6a0e3c43-0d7e-4b8e-9b1f-2a6f5f1b9c02';

    /** @return array<string, mixed> the body of the last create */
    private function lastCreate(): array
    {
        $r = $this->requestsTo('POST', self::CREATE);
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

    /** @return list<array{0: string, 1: ?string, 2: string}> */
    private static function vols(Sandbox $sb): array
    {
        return array_map(static fn ($v) => [$v->volumeId, $v->mountPath, $v->status], $sb->volumes);
    }

    // -- volumes at create ---------------------------------------------------------------------------------

    public function testACreateSendsItsVolumesAndEveryReadShowsThem(): void
    {
        $s = $this->client()->sandboxes;
        $sb = $s->create(template: 'ubuntu-node', volumes: [new VolumeMount(self::V1, mountPath: '/work'), self::V2]);
        $this->assertSame([['id' => self::V1, 'mount_path' => '/work'], ['id' => self::V2]], $this->lastCreate()['volumes']);
        $want = [[self::V1, '/work', 'attached'], [self::V2, '/mnt/volumes/' . self::V2, 'attached']];
        $this->assertSame($want, self::vols($sb));
        $this->assertSame($want, self::vols($s->get($sb->id)));
        // none: nothing sent, and an empty list
        $t = $s->create(template: 'ubuntu-node');
        $this->assertArrayNotHasKey('volumes', $this->lastCreate());
        $this->assertSame([], $t->volumes);
        // format is sent only when given
        $this->assertSame(['id' => self::V1, 'format' => false], (new VolumeMount(self::V1, format: false))->toArray());
        $s->create(template: 'ubuntu-node', volumes: [new VolumeMount(self::V1, format: true)]);
        $this->assertSame([['id' => self::V1, 'format' => true]], $this->lastCreate()['volumes']);
    }

    public function testWhatTheClientRefusesBeforeSending(): void
    {
        $s = $this->client()->sandboxes;
        $snap = $this->fake->addSnapshot();
        $this->assertStringContainsString('from a template', $this->refused(fn () => $s->create(snapshot: $snap['id'], volumes: [self::V1]))->getMessage());
        $this->refused(fn () => $s->create(template: 'ubuntu-node', volumes: [42]));
        $this->refused(fn () => $s->create(template: 'ubuntu-node', volumes: ['a' => self::V1]));
        $this->refused(fn () => new VolumeMount(''));
        $this->assertSame([], $this->requestsTo('POST', self::CREATE));
    }

    public function testTheBoundsAreRedusToCheck(): void
    {
        $s = $this->client()->sandboxes;
        $this->assertSame(2, Sandboxes::VOLUMES_MAX);
        $e = $this->refusal(fn () => $s->create(template: 'ubuntu-node', volumes: [self::V1, self::V2, '6a0e3c43-0d7e-4b8e-9b1f-2a6f5f1b9c03']));
        $this->assertSame(['validation_error', ['volumes']], [$e->errorCode, $e->details[0]['path']]);
        $e = $this->refusal(fn () => $s->create(template: 'ubuntu-node', volumes: []));
        $this->assertSame(['volumes'], $e->details[0]['path']);
        $e = $this->refusal(fn () => $s->create(template: 'ubuntu-node', volumes: [self::V1, strtoupper(self::V1)]));
        $this->assertSame(['volumes', 1, 'id'], $e->details[0]['path']);
        $this->assertCount(3, $this->requestsTo('POST', self::CREATE));
    }

    public function testTheVolumeRefusalsAreRedusAnswers(): void
    {
        $s = $this->client()->sandboxes;
        $e = $this->refusal(fn () => $s->create(template: 'ubuntu-node', volumes: [FakeRedu::MISSING_VOLUME]));
        $this->assertSame([404, ReduException::VOLUME_NOT_FOUND], [$e->status, $e->errorCode]);
        $e = $this->refusal(fn () => $s->create(template: 'ubuntu-node', volumes: [FakeRedu::BUSY_VOLUME]));
        $this->assertSame([409, ReduException::VOLUME_IN_USE], [$e->status, $e->errorCode]);
        $this->fake->set(['volumesOffered' => false]);
        $e = $this->refusal(fn () => $s->create(template: 'ubuntu-node', volumes: [self::V1]));
        $this->assertSame([409, ReduException::VOLUMES_UNAVAILABLE], [$e->status, $e->errorCode]);
        $this->fake->inject(['method' => 'POST', 'path' => self::CREATE, 'respond' => ['status' => 502, 'body' => ['error' => [
            'code' => 'volume_attach_failed', 'message' => 'The volumes could not be attached to the new sandbox, so no sandbox was made.']]]]);
        $e = $this->refusal(fn () => $s->create(template: 'ubuntu-node', volumes: [self::V1]));
        $this->assertSame([502, ReduException::VOLUME_ATTACH_FAILED], [$e->status, $e->errorCode]);
        $this->assertCount(4, $this->requestsTo('POST', self::CREATE));
        foreach ([ReduException::VOLUME_NOT_FOUND, ReduException::VOLUME_IN_USE, ReduException::VOLUME_NOT_AVAILABLE,
            ReduException::VOLUME_UNSUPPORTED, ReduException::TOO_MANY_VOLUMES, ReduException::VOLUMES_UNAVAILABLE,
            ReduException::VOLUME_ATTACH_FAILED, ReduException::SANDBOX_HAS_VOLUMES] as $code) {
            $this->assertContains($code, Sandboxes::SANDBOX_ANSWER_CODES);
        }
    }

    // -- resize range --------------------------------------------------------------------------------------

    public function testEveryReadShowsTheSandboxsOwnResizeRange(): void
    {
        $s = $this->client()->sandboxes;
        $sb = $s->create(template: 'ubuntu-node', memoryMb: 1024);
        $r = $sb->resizeRange;
        $this->assertInstanceOf(SandboxResizeRange::class, $r);
        $this->assertSame([1, 4, 1024, 4096, 2], [$r->minVcpus, $r->maxVcpus, $r->minMemoryMb, $r->maxMemoryMb, $r->memoryStepMb]);
        $this->assertEquals($r, $s->get($sb->id)->resizeRange);
        $this->assertTrue($r->allows(vcpus: 2, memoryMb: 2048));
        $this->assertTrue($r->allows(memoryMb: 1026));
        $this->assertFalse($r->allows(memoryMb: 1025));
        $this->assertFalse($r->allows(memoryMb: 512));
        $this->assertFalse($r->allows(vcpus: 5));
        $this->assertFalse($r->allows(memoryMb: 8192));
        // a resize answers it too, and one outside it is redu's to refuse
        $this->assertEquals($r, $s->resize($sb->id, vcpus: 2)->resizeRange);
        $this->assertSame(ReduException::RESIZE_OUT_OF_RANGE, $this->refusal(fn () => $s->resize($sb->id, memoryMb: 8192))->errorCode);
    }

    public function testAnExplicitNullRangeReadsNull(): void
    {
        // null: the sandbox service reports that this sandbox cannot be resized; absent: it reported nothing
        $s = $this->client()->sandboxes;
        $id = $this->fake->addSandbox(['resize_range' => null]);
        $this->assertArrayHasKey('resize_range', $this->fake->state()['rows'][$id]['sb']); // answered as null
        $this->assertNull($s->get($id)->resizeRange);
        $this->assertNull((new Sandbox(['id' => 'x', 'resize_range' => null]))->resizeRange);
    }

    public function testNoRangeOrAPartialOneIsNull(): void
    {
        $s = $this->client()->sandboxes;
        $this->assertNull($s->get($this->fake->addSandbox())->resizeRange);
        $part = ['min_vcpus' => 1, 'max_vcpus' => 4, 'min_memory_mb' => 1024, 'max_memory_mb' => 4096];
        $this->assertNull(SandboxResizeRange::fromJson($part));
        $this->assertNull((new Sandbox(['id' => 'x', 'resize_range' => $part + ['memory_step_mb' => 2.5]]))->resizeRange);
    }

    // -- prices --------------------------------------------------------------------------------------------

    public function testATemplatesPriceShowsWhatAPausedOrSuspendedSandboxCosts(): void
    {
        $p = $this->client()->sandboxes->templates()[0]->price;
        $this->assertSame([0.07, 0.000096, 0.07], [$p?->storagePerGbMonth, $p?->pausedOrSuspendedPerHour, $p?->pausedOrSuspendedPerMonth]);
        // an API from before storage was priced: null
        $old = new SandboxPrice(['currency' => 'GBP', 'cpu_per_vcpu_hour_busy' => 0.038]);
        $this->assertNull($old->storagePerGbMonth);
        $this->assertNull($old->pausedOrSuspendedPerMonth);
    }

    public function testASnapshotCarriesItsPrice(): void
    {
        $s = $this->client()->sandboxes;
        $snap = $s->takeSnapshot($this->fake->addSandbox());
        $this->assertInstanceOf(SnapshotPrice::class, $snap->price);
        $this->assertSame(['GBP', 0.07, 0.0805], [$snap->price->currency, $snap->price->perGbMonth, $snap->price->perMonth]);
        $this->assertSame(0.0805, $s->listSnapshots()[0]->price?->perMonth);
        $this->assertSame(0.0805, $s->getSnapshot($snap->id)->price?->perMonth);
        $unknown = new Snapshot(['id' => 's', 'price' => ['currency' => 'GBP', 'per_gb_month' => 0.07, 'per_month' => null]]);
        $this->assertNull($unknown->price?->perMonth);
        $this->assertNull((new Snapshot(['id' => 's']))->price);
    }
}
