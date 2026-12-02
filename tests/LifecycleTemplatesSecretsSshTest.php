<?php

declare(strict_types=1);

namespace Redu\Sandbox\Tests;

use Redu\Sandbox\EndedSandbox;
use Redu\Sandbox\LifecycleChanged;
use Redu\Sandbox\PendingRequest;
use Redu\Sandbox\ReduException;
use Redu\Sandbox\RegistryAuth;
use Redu\Sandbox\RequestKind;
use Redu\Sandbox\SandboxSsh;
use Redu\Sandbox\Sandboxes;
use Redu\Sandbox\SecretInput;
use Redu\Sandbox\SecretView;
use Redu\Sandbox\SshSession;
use Redu\Sandbox\StreamSession;
use Redu\Sandbox\TemplateBuild;
use Redu\Sandbox\TemplateBuildCancel;
use Redu\Sandbox\Terminal;
use Redu\Sandbox\TerminalClosed;
use Redu\Sandbox\TerminalSession;
use Redu\Sandbox\Tests\Fake\FakeRedu;
use Redu\Sandbox\Tests\Support\ReduTestCase;

/**
 * The routes of the API of 27 Nov 2026, against the fake redu: a sandbox's lifecycle (and idlePauseS at create
 * and fork), the account's limits, ended sandboxes, templates built from container images, secrets bound to hosts, SSH,
 * and the terminal over the platform's websocket.
 */
final class LifecycleTemplatesSecretsSshTest extends ReduTestCase
{
    private const U = '11111111-1111-4111-8111-111111111111';
    private const KEY = 'ssh-ed25519 AAAAC3NzaC1lZDI1NTE5AAAAIOMqqnkVzrm0SdG6UOoqKLsabgH5C9okWi0dh2l9GKJl me@laptop';
    private const SECRET_VALUE = 'sk-test-0123456789-never-echoed';

    /** @return array<string, mixed> the last request the fake saw */
    private function last(): array
    {
        $seen = $this->fake->seen();
        return end($seen);
    }

    /** @return mixed the last request's JSON body, null when it had none */
    private function lastBody(): mixed
    {
        $b = $this->last()['body'];
        return $b === '' ? null : json_decode($b, true);
    }

    /** @return array<string, string> the last request's query */
    private function lastQuery(): array
    {
        parse_str($this->last()['query'], $q);
        return $q;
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

    /** Every way PHP shows an object as text, serialize() included when the object takes it. */
    private function dumps(object $o): string
    {
        ob_start();
        var_dump($o);
        $out = (string) ob_get_clean() . print_r($o, true) . var_export($o, true) . json_encode($o);
        try {
            $out .= serialize($o);
        } catch (\LogicException) {
        }
        return $out;
    }

    /** What an error shows: its message, hint, summary, details, string form and trace. */
    private static function shown(\Throwable $e): string
    {
        $out = $e->getMessage() . (string) $e . $e->getTraceAsString();
        if ($e instanceof ReduException) {
            $out .= $e->hint . $e->summary() . print_r($e->details, true) . json_encode($e->details);
        }
        return $out;
    }

    private function lastToken(): string
    {
        $t = $this->fake->state()['sessionTokens'];
        return end($t);
    }

    // -- sizes ---------------------------------------------------------------------------------------------

    public function testMemorySizesStartAt1024(): void
    {
        $this->assertSame([1024, 2048, 4096, 8192], Sandboxes::MEMORY_MB);
    }

    public function testACreateWith512MbIsRefusedByRedu(): void
    {
        $e = $this->refusal(fn () => $this->client()->sandboxes->create(template: 'ubuntu-node', memoryMb: 512));
        $this->assertSame([400, 'validation_error', ['memory_mb']], [$e->status, $e->errorCode, $e->details[0]['path']]);
    }

    // -- lifecycle -----------------------------------------------------------------------------------------

    public function testGetLifecycleShowsTheIdlePauseTheEndAndTheSpendInOneView(): void
    {
        $id = $this->fake->addSandbox(['idle_pause_s' => 300, 'spend' => 0.2, 'max_spend' => 1.0]);
        $l = $this->client()->sandboxes->getLifecycle($id);
        $this->assertSame('/v1/sandboxes/' . $id . '/lifecycle', $this->last()['path']);
        $this->assertSame([$id, 300, true, 0.2, 1.0, null], [$l->id, $l->idlePauseS, $l->idlePauseChangeable, $l->spend, $l->maxSpend, $l->keySpendCap]);
        $this->assertSame($this->fake->state()['rows'][$id]['sb']['expires_at'], $l->expiresAt);
        $this->assertNotNull($l->maxExpiresAt);
    }

    public function testGetLifecycleReadsA202AgainAndIs404ForAnotherAccounts(): void
    {
        $s = $this->client()->sandboxes;
        $id = $this->fake->addSandbox();
        $this->fake->set(['pending' => ['lifecycleRead' => 1]]);
        $this->assertSame($id, $s->getLifecycle($id)->id);
        $this->assertCount(2, $this->requestsTo('GET', '/\/lifecycle$/'));
        $other = $this->fake->addSandbox([], 'p2');
        $this->assertSame('sandbox_not_found', $this->refusal(fn () => $s->getLifecycle($other))->errorCode);
    }

    public function testSetLifecycleSendsOnlyThePartsGivenAndSaysWhatItChanged(): void
    {
        $s = $this->client()->sandboxes;
        $id = $this->fake->addSandbox(['max_spend' => 2.0, 'spend' => 0.1]);
        $a = $s->setLifecycle($id, idlePauseS: 600);
        $this->assertSame(['idle_pause_s' => 600], $this->lastBody());
        $this->assertSame('PUT', $this->last()['method']);
        $this->assertArrayNotHasKey('idempotency-key', $this->last()['headers']);
        $this->assertInstanceOf(LifecycleChanged::class, $a);
        $this->assertSame([null, 600], [$a->changed->idlePauseS?->from, $a->changed->idlePauseS?->to]);
        $this->assertNull($a->changed->maxSpend);
        $this->assertNull($a->changed->expiresAt);
        $this->assertSame(600, $a->idlePauseS);
        // removeMaxSpend sends max_spend null: the cap is removed
        $b = $s->setLifecycle($id, timeoutS: 7200, removeMaxSpend: true);
        $this->assertSame(['timeout_s' => 7200, 'max_spend' => null], $this->lastBody());
        $this->assertSame([2.0, null], [$b->changed->maxSpend?->from, $b->changed->maxSpend?->to]);
        $this->assertTrue($b->changed->expiresAt?->extended);
        $this->assertFalse($b->changed->expiresAt->capped);
        $this->assertNull($b->maxSpend);
        $this->assertSame(600, $b->idlePauseS, 'a part left out stays as it is');
    }

    public function testSetLifecycleWaitsOnA202AndStartHandsItBack(): void
    {
        $s = $this->client()->sandboxes;
        $id = $this->fake->addSandbox();
        $this->fake->set(['pending' => ['lifecycle' => 2]]);
        $a = $s->setLifecycle($id, idlePauseS: 0);
        $this->assertSame([null, 0], [$a->changed->idlePauseS?->from, $a->changed->idlePauseS?->to]);
        $this->assertCount(3, $this->requestsTo('GET', '/^\/v1\/sandboxes\/requests\/sandbox-lifecycle-' . $id . '$/'));
        $this->fake->set(['pending' => ['lifecycle' => 1]]);
        $p = $s->startSetLifecycle($id, timeoutS: 600);
        $this->assertInstanceOf(PendingRequest::class, $p);
        $this->assertSame('sandbox-lifecycle-' . $id, $p->workflowId);
        $this->assertSame(RequestKind::Lifecycle, RequestKind::ofWorkflowId($p->workflowId));
        $this->assertSame(1500.0, RequestKind::Lifecycle->limitSeconds());
        $e = $this->refusal(fn () => $s->setLifecycle($id, timeoutS: 600));
        $this->assertSame([409, ReduException::LIFECYCLE_BUSY, 'sandbox-lifecycle-' . $id], [$e->status, $e->errorCode, $e->workflowId]);
        $st = $s->waitForRequest($p->workflowId);
        $this->assertTrue($st->done);
        $this->assertSame(RequestKind::Lifecycle, $st->kind);
        $this->assertNotNull($st->lifecycle?->changed->expiresAt);
    }

    public function testSetLifecycleRefusalsAndAFailureThatSaysWhatItApplied(): void
    {
        $s = $this->client()->sandboxes;
        $id = $this->fake->addSandbox(['spend' => 0.5]);
        $this->refused(fn () => $s->setLifecycle($id));
        $this->refused(fn () => $s->setLifecycle($id, maxSpend: 5.0, removeMaxSpend: true));
        $this->assertSame([], $this->requestsTo('PUT', '/\/lifecycle$/'));
        $below = $this->refusal(fn () => $s->setLifecycle($id, maxSpend: 0.4));
        $this->assertSame([409, ReduException::MAX_SPEND_BELOW_SPEND], [$below->status, $below->errorCode]);
        $this->fake->set(['idlePauseChangeable' => false]);
        $this->assertSame(ReduException::IDLE_PAUSE_NOT_CHANGEABLE, $this->refusal(fn () => $s->setLifecycle($id, idlePauseS: 60))->errorCode);
        $this->fake->set(['idlePauseChangeable' => true, 'nextChangeFailure' => ['lifecycle' => [...FakeRedu::A['idle_pause_outcome_unknown'], ['applied' => ['max_spend' => ['from' => null, 'to' => 5]]]]]]);
        $e = $this->refusal(fn () => $s->setLifecycle($id, maxSpend: 5.0, idlePauseS: 60));
        $this->assertSame([502, ReduException::IDLE_PAUSE_OUTCOME_UNKNOWN], [$e->status, $e->errorCode]);
        $this->assertSame(['max_spend' => ['from' => null, 'to' => 5]], $e->details['applied'] ?? null);
        // a 502 of redu's own is its answer, never taken for a lost one, and a change is never sent again
        $this->assertContains('idle_pause_outcome_unknown', Sandboxes::SANDBOX_ANSWER_CODES);
        $this->assertCount(3, $this->requestsTo('PUT', '/\/lifecycle$/'));
    }

    public function testIdlePauseAtCreateAndAtForkAndAForkWithoutItKeepsTheOriginals(): void
    {
        $s = $this->client()->sandboxes;
        $sb = $s->create(template: 'ubuntu-node', idlePauseS: 120);
        $this->assertSame(120, $this->lastBody()['idle_pause_s']);
        $this->assertSame(120, $sb->idlePauseS);
        $f = $s->fork($sb->id, idlePauseS: 30);
        $this->assertSame(['idle_pause_s' => 30], $this->lastBody());
        $this->assertSame(30, $f->idlePauseS);
        $this->assertSame(120, $s->fork($sb->id)->idlePauseS);
        $this->assertSame(120, $s->get($sb->id)->idlePauseS);
    }

    // -- limits and ended sandboxes ------------------------------------------------------------------------

    public function testLimitsShowWhatCountsAgainstThemAndWhatIsLeft(): void
    {
        $this->fake->addSandbox(['vcpus' => 2, 'memory_mb' => 2048, 'disk_gb' => 4]);
        $this->fake->addSandbox(['vcpus' => 1, 'memory_mb' => 1024, 'disk_gb' => 4, 'status' => 'paused']);
        $this->fake->addSandbox(['vcpus' => 4], 'p2');
        $this->fake->set(['pending' => ['limits' => 1]]);
        $l = $this->client()->sandboxes->limits();
        $this->assertCount(2, $this->requestsTo('GET', '/^\/v1\/sandboxes\/limits$/'));
        $this->assertSame([2, 3, 3072, 8], [$l->used->sandboxes, $l->used->vcpus, $l->used->memoryMb, $l->used->diskGb]);
        $this->assertSame([8, 13, 29696, 92], [$l->available->sandboxes, $l->available->vcpus, $l->available->memoryMb, $l->available->diskGb]);
        $this->assertSame([10, 16], [$l->limits->sandboxes, $l->limits->vcpus]);
        $this->assertSame(['starting' => 0, 'running' => 1, 'paused' => 1, 'suspended' => 0], $l->byStatus);
        $this->assertSame([10, 0], [$l->snapshotLimit, $l->snapshotsUsed]);
        $this->assertStringContainsString('support@redu.cloud', $l->raise);
        $this->assertNotSame('', $l->counted);
    }

    public function testListEndedPagesNewestFirstAndGetEndedReadsOne(): void
    {
        $s = $this->client()->sandboxes;
        $old = $this->fake->addEnded(['end_reason' => 'expired'], 3 * 3600);
        $mid = $this->fake->addEnded(['end_reason' => 'max_spend', 'spend' => 1.0, 'max_spend' => 1.0], 2 * 3600);
        $recent = $this->fake->addEnded([], 3600);
        $this->fake->addEnded([], 60, 'p2');
        $p1 = $s->listEnded(limit: 2);
        $this->assertSame('/v1/sandboxes', $this->last()['path']);
        $this->assertSame(['state' => 'ended', 'limit' => '2'], $this->lastQuery());
        $this->assertSame([$recent['id'], $mid['id']], array_map(static fn (EndedSandbox $e): string => $e->id, $p1->sandboxes));
        $this->assertNotNull($p1->nextCursor);
        $p2 = $s->listEnded(limit: 2, cursor: $p1->nextCursor);
        $this->assertSame($p1->nextCursor, $this->lastQuery()['cursor']);
        $this->assertSame([$old['id']], array_map(static fn (EndedSandbox $e): string => $e->id, $p2->sandboxes));
        $this->assertNull($p2->nextCursor);
        $all = $s->listEnded();
        $this->assertSame(['state' => 'ended'], $this->lastQuery());
        $this->assertCount(3, $all->sandboxes);
        $one = $s->getEnded($mid['id']);
        $this->assertSame(['state' => 'ended'], $this->lastQuery());
        $this->assertSame([$mid['id'], 'ended', EndedSandbox::MAX_SPEND, 1.0, 1.0], [$one->id, $one->status, $one->endReason, $one->spend, $one->maxSpend]);
        $this->assertNotNull($one->readableUntil);
        $this->assertSame(EndedSandbox::EXPIRED, $p2->sandboxes[0]->endReason);
    }

    public function testGetEndedOfALiveSandboxIs404AndALimitOutOfRangeIsRedusToRefuse(): void
    {
        $s = $this->client()->sandboxes;
        $e = $this->refusal(fn () => $s->getEnded($this->fake->addSandbox()));
        $this->assertSame([404, 'sandbox_not_found'], [$e->status, $e->errorCode]);
        $this->assertSame('validation_error', $this->refusal(fn () => $s->listEnded(limit: Sandboxes::ENDED_PAGE_MAX_LIMIT + 1))->errorCode);
        $before = \count($this->fake->seen());
        $this->refused(fn () => $s->listEnded(cursor: ''));
        $this->refused(fn () => $s->listEnded(limit: -1));
        $this->assertCount($before, $this->fake->seen());
    }

    // -- templates built from container images -------------------------------------------------------------

    public function testBuildTemplateSendsRegistryAuthOnceAndNeverShowsItThenListGetAndCreateFromIt(): void
    {
        $s = $this->client()->sandboxes;
        $auth = new RegistryAuth('acme', 'tok-secret');
        $b = $s->buildTemplate(name: 'my-py', image: 'ghcr.io/acme/app:1.0', memoryMb: 2048, registryAuth: $auth);
        $this->assertSame('/v1/sandboxes/templates/builds', $this->last()['path']);
        $this->assertSame(['name' => 'my-py', 'image' => 'ghcr.io/acme/app:1.0', 'memory_mb' => 2048, 'registry_auth' => ['username' => 'acme', 'password' => 'tok-secret']], $this->lastBody());
        $this->assertArrayNotHasKey('idempotency-key', $this->last()['headers']);
        $this->assertSame(['my-py', TemplateBuild::QUEUED, null, 2048, false], [$b->name, $b->status, $b->templateId, $b->memoryMb, $b->hasEnded()]);
        $this->assertSame('GBP', $b->price?->currency);
        $this->assertStringNotContainsString('tok-secret', $this->dumps($b));
        $this->assertStringNotContainsString('tok-secret', $this->dumps($auth));
        $this->assertStringContainsString('acme', $this->dumps($auth), 'a known positive: the dump shows the rest');
        $this->assertSame('tok-secret', $auth->password());
        $this->assertSame([$b->id], array_map(static fn (TemplateBuild $x): string => $x->id, $s->listTemplateBuilds()));
        $this->assertNull($s->listTemplateBuilds()[0]->log);
        $this->fake->finishBuild($b->id);
        $done = $s->getTemplateBuild($b->id);
        $this->assertSame([TemplateBuild::DONE, true], [$done->status, $done->hasEnded()]);
        $this->assertStringContainsString('registering', (string) $done->log);
        $this->assertNotNull($done->templateId);
        // a create from one's own template, by its id
        $this->assertSame('my-py', $s->create(template: $done->templateId)->template);
        // registry_auth as an array works too
        $s->buildTemplate('other', 'python:3.12', registryAuth: ['username' => 'u', 'password' => 'p']);
        $this->assertSame(['username' => 'u', 'password' => 'p'], $this->lastBody()['registry_auth']);
    }

    public function testBuildTemplateWaitsOnA202UntilIts201(): void
    {
        $this->fake->set(['pending' => ['build' => 2]]);
        $b = $this->client()->sandboxes->buildTemplate('slow', 'python:3.12');
        $this->assertSame(TemplateBuild::QUEUED, $b->status);
        $reads = $this->requestsTo('GET', '/\/requests\/sandbox-template-build-/');
        $this->assertCount(3, $reads);
        $this->assertSame(RequestKind::TemplateBuild, RequestKind::ofWorkflowId(basename($reads[0]['path'])));
        $this->assertSame(720.0, RequestKind::TemplateBuild->limitSeconds());
        // a build's read and its cancel are not requests read at /requests
        $this->assertNull(RequestKind::ofWorkflowId('sandbox-template-build-get-' . self::U . '-' . self::U));
        $this->assertNull(RequestKind::ofWorkflowId('sandbox-template-build-delete-' . self::U . '-' . self::U));
    }

    public function testOneBuildAtATimeANameOnceAndTheClientsOwnChecks(): void
    {
        $s = $this->client()->sandboxes;
        $one = $s->buildTemplate('one', 'python:3.12');
        $busy = $this->refusal(fn () => $s->buildTemplate('two', 'python:3.12'));
        $this->assertSame([409, ReduException::TEMPLATE_BUILD_IN_PROGRESS], [$busy->status, $busy->errorCode]);
        $leak = $this->refused(fn () => $s->buildTemplate('x', 'python:3.12', registryAuth: ['username' => 'u', 'password' => 'pw-leak-check', 'token' => 1]));
        $this->assertStringNotContainsString('pw-leak-check', self::shown($leak));
        $this->refused(fn () => new RegistryAuth('u', ''));
        $this->assertSame('validation_error', $this->refusal(fn () => $s->buildTemplate('x', 'python:3.12', memoryMb: 512))->errorCode);
        $this->fake->finishBuild($one->id);
        $this->assertSame(ReduException::TEMPLATE_NAME_TAKEN, $this->refusal(fn () => $s->buildTemplate('one', 'python:3.12'))->errorCode);
        // the credentials are never serialized
        $this->expectException(\LogicException::class);
        serialize(new RegistryAuth('u', 'p'));
    }

    public function testCancelTemplateBuildCancellingFinishingForgottenAndPending(): void
    {
        $s = $this->client()->sandboxes;
        $b = $s->buildTemplate('c1', 'python:3.12');
        $c = $s->cancelTemplateBuild($b->id);
        $this->assertSame('DELETE', $this->last()['method']);
        $this->assertSame([$b->id, TemplateBuildCancel::CANCELLING], [$c->id, $c->status]);
        $this->assertNotNull($c->message);
        $this->fake->finishBuild($b->id, 'registering');
        $f = $s->cancelTemplateBuild($b->id);
        $this->assertSame(TemplateBuildCancel::FINISHING, $f->status);
        $this->assertNotNull($f->hint);
        $this->fake->finishBuild($b->id, 'failed');
        $this->assertEquals(new TemplateBuildCancel($b->id, TemplateBuildCancel::FORGOTTEN), $s->cancelTemplateBuild($b->id));
        $e = $this->refusal(fn () => $s->cancelTemplateBuild($b->id));
        $this->assertSame([404, ReduException::TEMPLATE_BUILD_NOT_FOUND], [$e->status, $e->errorCode]);
        // no answer within redu's wait: its id is not read at /requests, so cancel it again
        $wf = 'sandbox-template-build-delete-' . self::U . '-' . self::U;
        $this->fake->inject(['method' => 'DELETE', 'path' => '/\/templates\/builds\//', 'respond' => ['status' => 202, 'body' => ['status' => 'pending', 'workflow_id' => $wf, 'message' => 'Ask again in a moment.']]]);
        $p = $s->cancelTemplateBuild(self::U);
        $this->assertSame([self::U, TemplateBuildCancel::PENDING, $wf], [$p->id, $p->status, $p->workflowId]);
    }

    public function testDeleteTemplateTemplateInUseNamesTheSnapshotsA202IsWaitedOnAnd404(): void
    {
        $s = $this->client()->sandboxes;
        $done = $this->fake->finishBuild($s->buildTemplate('d1', 'python:3.12')->id);
        $tid = $done['template_id'];
        $this->fake->update(static function (array &$st) use ($tid): void {
            $st['privateTemplates'][$tid]['snapshots'][] = ['id' => self::U, 'name' => 'before-upgrade'];
        });
        $e = $this->refusal(fn () => $s->deleteTemplate($tid));
        $this->assertSame([409, ReduException::TEMPLATE_IN_USE], [$e->status, $e->errorCode]);
        $this->assertSame([['id' => self::U, 'name' => 'before-upgrade']], $e->details['snapshots'] ?? null);
        $this->fake->update(static function (array &$st) use ($tid): void {
            $st['privateTemplates'][$tid]['snapshots'] = [];
        });
        $this->fake->set(['pending' => ['templateDelete' => 1]]);
        $s->deleteTemplate($tid);
        $reads = $this->requestsTo('GET', '/\/requests\/sandbox-template-delete-/');
        $this->assertCount(2, $reads);
        $this->assertSame(RequestKind::DeleteTemplate, RequestKind::ofWorkflowId(basename($reads[0]['path'])));
        $this->assertSame(600.0, RequestKind::DeleteTemplate->limitSeconds());
        $this->assertSame([], $this->fake->state()['privateTemplates']);
        $gone = $this->refusal(fn () => $s->deleteTemplate($tid));
        $this->assertSame([404, 'template_not_found'], [$gone->status, $gone->errorCode]);
    }

    public function testStartDeleteTemplateHandsBackThe202AndAFailureAtItsEndCarriesItsSnapshots(): void
    {
        $s = $this->client()->sandboxes;
        $tid = $this->fake->finishBuild($s->buildTemplate('d2', 'python:3.12')->id)['template_id'];
        $this->fake->update(static function (array &$st) use ($tid): void {
            $st['privateTemplates'][$tid]['snapshots'][] = ['id' => self::U, 'name' => null];
        });
        $this->fake->set(['pending' => ['templateDelete' => 1]]);
        $p = $s->startDeleteTemplate($tid);
        $this->assertInstanceOf(PendingRequest::class, $p);
        $this->assertStringStartsWith('sandbox-template-delete-' . $tid . '-', $p->workflowId);
        $e = $this->refusal(fn () => $s->waitForRequest($p->workflowId));
        $this->assertSame([ReduException::TEMPLATE_IN_USE, $p->workflowId], [$e->errorCode, $e->workflowId]);
        $this->assertSame([['id' => self::U, 'name' => null]], $e->details['snapshots'] ?? null);
    }

    // -- secrets -------------------------------------------------------------------------------------------

    public function testSecretsAtCreateAreSentAndEveryReadShowsNamesAndHostsOnly(): void
    {
        $s = $this->client()->sandboxes;
        $sb = $s->create(template: 'ubuntu-node', secrets: [new SecretInput('OPENAI_API_KEY', self::SECRET_VALUE, ['api.openai.com'])]);
        $this->assertSame([['name' => 'OPENAI_API_KEY', 'value' => self::SECRET_VALUE, 'hosts' => ['api.openai.com']]], $this->lastBody()['secrets']);
        $this->assertCount(1, $sb->secrets);
        $this->assertInstanceOf(SecretView::class, $sb->secrets[0]);
        $this->assertSame(['OPENAI_API_KEY', ['api.openai.com']], [$sb->secrets[0]->name, $sb->secrets[0]->hosts]);
        $this->assertStringNotContainsString(self::SECRET_VALUE, $this->dumps($s->get($sb->id)));
        // an array works too
        $s->create(template: 'ubuntu-node', secrets: [['name' => 'TOKEN', 'value' => self::SECRET_VALUE, 'hosts' => ['api.example.com']]]);
        $this->assertSame([['name' => 'TOKEN', 'value' => self::SECRET_VALUE, 'hosts' => ['api.example.com']]], $this->lastBody()['secrets']);
    }

    public function testSetSecretsReplacesThemAndRemoveSecretsRemovesThem(): void
    {
        $s = $this->client()->sandboxes;
        $id = $this->fake->addSandbox();
        $a = $s->setSecrets($id, [['name' => 'TOKEN', 'value' => self::SECRET_VALUE, 'hosts' => ['api.example.com', 'API.Example.com.']]]);
        $this->assertSame('PUT', $this->last()['method']);
        $this->assertSame(['secrets' => [['name' => 'TOKEN', 'value' => self::SECRET_VALUE, 'hosts' => ['api.example.com', 'API.Example.com.']]]], $this->lastBody());
        $this->assertSame([$id, 'TOKEN', ['api.example.com']], [$a->id, $a->secrets[0]->name, $a->secrets[0]->hosts]);
        $this->assertSame('TOKEN', $s->get($id)->secrets[0]->name);
        $this->fake->set(['pending' => ['secrets' => 1]]);
        $r = $s->removeSecrets($id);
        $this->assertSame('', $this->requestsTo('DELETE', '/\/secrets$/')[0]['body']);
        $this->assertSame([$id, []], [$r->id, $r->secrets]);
        $this->assertSame(RequestKind::Secrets, RequestKind::ofWorkflowId('sandbox-secrets-' . $id));
        $this->assertSame(3300.0, RequestKind::Secrets->limitSeconds());
        // [] removes them all
        $s->setSecrets($id, []);
        $this->assertSame(['secrets' => []], $this->lastBody());
    }

    public function testASecretValueIsNeverEchoed(): void
    {
        $s = $this->client()->sandboxes;
        $id = $this->fake->addSandbox();
        $bad = $this->refusal(fn () => $s->setSecrets($id, [new SecretInput('lower', self::SECRET_VALUE, ['api.example.com'])]));
        $this->assertSame('validation_error', $bad->errorCode);
        $this->assertSame(['secrets', 0, 'name'], $bad->details[0]['path']);
        $this->assertStringNotContainsString(self::SECRET_VALUE, self::shown($bad));
        $this->fake->set(['nextChangeFailure' => ['secrets' => FakeRedu::A['secrets_outcome_unknown']]]);
        $lost = $this->refusal(fn () => $s->setSecrets($id, [new SecretInput('TOKEN', self::SECRET_VALUE, ['api.example.com'])]));
        $this->assertSame([502, ReduException::SECRETS_OUTCOME_UNKNOWN], [$lost->status, $lost->errorCode]);
        $this->assertStringNotContainsString(self::SECRET_VALUE, self::shown($lost));
        // redu's own 502: thrown at once, never sent again
        $this->assertCount(2, $this->requestsTo('PUT', '/\/secrets$/'));
        // what the client refuses names the secret by its place and name, never its value
        $e = $this->refused(fn () => $s->setSecrets($id, [['name' => 'TOKEN', 'value' => self::SECRET_VALUE]]));
        $this->assertStringContainsString('secrets[0] (TOKEN)', $e->getMessage());
        $this->assertStringNotContainsString(self::SECRET_VALUE, self::shown($e));
        $e = $this->refused(fn () => $s->create(template: 'ubuntu-node', secrets: [self::SECRET_VALUE]));
        $this->assertStringNotContainsString(self::SECRET_VALUE, self::shown($e));
        $this->refused(fn () => $s->setSecrets($id, ['a' => new SecretInput('A', 'v', ['x.example.com'])]));
        $this->assertCount(2, $this->requestsTo('PUT', '/\/secrets$/'));
        // nor in a dump of the input
        $in = new SecretInput('TOKEN', self::SECRET_VALUE, ['api.example.com']);
        $this->assertStringNotContainsString(self::SECRET_VALUE, $this->dumps($in));
        $this->assertStringContainsString('api.example.com', $this->dumps($in), 'a known positive: the dump shows the rest');
        $this->expectException(\LogicException::class);
        serialize($in);
    }

    public function testSecretsChangeBusyNamesTheChangeUnderWayAndSecretsUnsupported(): void
    {
        $s = $this->client()->sandboxes;
        $id = $this->fake->addSandbox();
        $this->fake->set(['pending' => ['secrets' => 3]]);
        $this->assertInstanceOf(PendingRequest::class, $s->startRemoveSecrets($id));
        $e = $this->refusal(fn () => $s->setSecrets($id, []));
        $this->assertSame([ReduException::SECRETS_CHANGE_BUSY, 'sandbox-secrets-' . $id], [$e->errorCode, $e->workflowId]);
        $other = $this->fake->addSandbox();
        $this->fake->set(['nextChangeFailure' => ['secrets' => FakeRedu::A['secrets_unsupported']]]);
        $this->assertSame(ReduException::SECRETS_UNSUPPORTED, $this->refusal(fn () => $s->setSecrets($other, []))->errorCode);
    }

    // -- SSH -----------------------------------------------------------------------------------------------

    public function testSshUnavailableWhereThePlatformHasNoSsh(): void
    {
        $s = $this->client()->sandboxes;
        $id = $this->fake->addSandbox();
        $this->assertSame(ReduException::SSH_UNAVAILABLE, $this->refusal(fn () => $s->getSsh($id))->errorCode);
        $this->assertSame(ReduException::SSH_UNAVAILABLE, $this->refusal(fn () => $s->openSsh($id))->errorCode);
        $this->assertSame(ReduException::SSH_UNAVAILABLE, $this->refusal(fn () => $s->addSshKey($id, self::KEY))->errorCode);
    }

    public function testAddSshKeyGetSshRemoveOneByItsFingerprintAndRemoveEveryKey(): void
    {
        $this->fake->set(['streams' => true]);
        $s = $this->client()->sandboxes;
        $id = $this->fake->addSandbox();
        $added = $s->addSshKey($id, self::KEY);
        $this->assertSame(['POST', '/v1/sandboxes/' . $id . '/ssh/keys'], [$this->last()['method'], $this->last()['path']]);
        $this->assertSame(['key' => self::KEY], $this->lastBody());
        $this->assertInstanceOf(SandboxSsh::class, $added);
        $this->assertSame([SandboxSsh::RUNNING, 1], [$added->server, \count($added->keys)]);
        $fp = $added->keys[0]->fingerprint;
        $this->assertStringStartsWith('SHA256:', $fp);
        $this->assertSame(['ssh-ed25519', 'me@laptop'], [$added->keys[0]->type, $added->keys[0]->comment]);
        $this->assertSame('root', $added->connect->user);
        $this->assertStringContainsString($id, $added->connect->sshConfig);
        $this->assertStringContainsString($id, $added->knownHosts[0]);
        $this->assertSame('ssh-ed25519', $added->hostKeys[0]->type);
        $this->assertSame($fp, $s->getSsh($id)->keys[0]->fingerprint);
        $removed = $s->removeSshKey($id, $fp);
        // the fingerprint's + and / are sent encoded, so they arrive as they are
        $this->assertSame(['fingerprint' => $fp], $this->lastQuery());
        $this->assertSame([], $removed->keys);
        $s->addSshKey($id, self::KEY);
        $none = $s->removeAllSshKeys($id);
        $this->assertSame(['all' => 'true'], $this->lastQuery());
        $this->assertSame([SandboxSsh::STOPPED, 0], [$none->server, \count($none->keys)]);
    }

    public function testAChangeOfKeysThatAnswers202IsWaitedOnAndOneAtATime(): void
    {
        $this->fake->set(['streams' => true]);
        $s = $this->client()->sandboxes;
        $id = $this->fake->addSandbox();
        $this->fake->set(['pending' => ['ssh' => 1]]);
        $this->assertCount(1, $s->addSshKey($id, self::KEY)->keys);
        $this->assertCount(2, $this->requestsTo('GET', '/^\/v1\/sandboxes\/requests\/sandbox-ssh-keys-' . $id . '$/'));
        $this->fake->set(['pending' => ['ssh' => 1]]);
        $p = $s->startRemoveAllSshKeys($id);
        $this->assertInstanceOf(PendingRequest::class, $p);
        $this->assertSame('sandbox-ssh-revoke-' . $id, $p->workflowId);
        $this->assertSame(RequestKind::SshKeys, RequestKind::ofWorkflowId($p->workflowId));
        $this->assertSame(RequestKind::SshKeys, RequestKind::ofWorkflowId('sandbox-ssh-keys-' . $id));
        $this->assertNull(RequestKind::ofWorkflowId('sandbox-ssh-get-' . $id . '-' . self::U));
        $this->assertSame(10200.0, RequestKind::SshKeys->limitSeconds());
        $st = $s->waitForRequest($p->workflowId);
        $this->assertSame([], $st->ssh?->keys);
        $this->fake->set(['pending' => ['ssh' => 3]]);
        $s->startAddSshKey($id, self::KEY);
        $e = $this->refusal(fn () => $s->removeSshKey($id, 'SHA256:' . str_repeat('A', 43)));
        $this->assertSame([ReduException::SSH_KEYS_BUSY, 'sandbox-ssh-keys-' . $id], [$e->errorCode, $e->workflowId]);
    }

    public function testAKeyReduRefusesIsNotEchoed(): void
    {
        $this->fake->set(['streams' => true]);
        $s = $this->client()->sandboxes;
        $id = $this->fake->addSandbox();
        $e = $this->refusal(fn () => $s->addSshKey($id, '-----BEGIN OPENSSH PRIVATE KEY----- abc'));
        $this->assertSame('validation_error', $e->errorCode);
        $this->assertStringNotContainsString('PRIVATE KEY', self::shown($e));
        $this->refused(fn () => $s->addSshKey($id, ' '));
    }

    public function testOpenSshAnswersTheUrlTheOneTimeTokenKnownHostsAndAReadyCommand(): void
    {
        $this->fake->set(['streams' => true]);
        $s = $this->client()->sandboxes;
        $id = $this->fake->addSandbox();
        $o = $s->openSsh($id, idleTimeoutS: 600);
        $this->assertSame(['idle_timeout_s' => 600], $this->lastBody());
        $this->assertInstanceOf(SshSession::class, $o);
        $this->assertSame([StreamSession::KIND, 600, 'root', $id], [$o->kind, $o->idleTimeoutS, $o->user, $o->hostKeyAlias]);
        $this->assertSame($this->lastToken(), $o->token());
        $this->assertCount(2, $o->subprotocols());
        $this->assertSame($o->protocol, $o->subprotocols()[0]);
        $this->assertStringContainsString($o->token(), $o->ssh());
        $this->assertNotSame([], $o->knownHosts);
        $this->assertStringStartsWith('wss://', $o->url);
        // the token never shows in a dump, and the object is never serialized
        $text = $this->dumps($o);
        $this->assertStringNotContainsString($o->token(), $text);
        $this->assertStringContainsString($o->url, $text, 'a known positive: the dump shows the rest');
        $s->openSsh($id);
        $this->assertNull($this->lastBody());
        $this->expectException(\LogicException::class);
        serialize($o);
    }

    public function testOpenSshOpensAgainOnA202UpToSessionOpenAttemptsAndStartHandsItBack(): void
    {
        $this->fake->set(['streams' => true]);
        $s = $this->client()->sandboxes;
        $id = $this->fake->addSandbox();
        $this->fake->set(['pending' => ['sessions' => 1]]);
        $o = $s->openSsh($id);
        $this->assertSame($this->lastToken(), $o->token());
        $this->assertCount(2, $this->requestsTo('POST', '/\/ssh$/'));
        $this->fake->set(['pending' => ['sessions' => Sandboxes::SESSION_OPEN_ATTEMPTS]]);
        $e = $this->refusal(fn () => $s->openSsh($id));
        $this->assertSame([202, ReduException::STILL_PENDING], [$e->status, $e->errorCode]);
        $this->assertStringStartsWith('sandbox-stream-ssh-', (string) $e->workflowId);
        $this->assertCount(2 + Sandboxes::SESSION_OPEN_ATTEMPTS, $this->requestsTo('POST', '/\/ssh$/'));
        $this->fake->set(['pending' => ['sessions' => 1]]);
        $p = $s->startOpenSsh($id);
        $this->assertInstanceOf(PendingRequest::class, $p);
        $this->assertSame('pending', $p->status);
        $this->assertStringStartsWith('sandbox-stream-ssh-', $p->workflowId);
        $this->assertNull(RequestKind::ofWorkflowId($p->workflowId));
    }

    public function testAnAnswerThisClientDoesNotKnowNeverCarriesTheTokenIntoTheError(): void
    {
        $this->fake->set(['streams' => true]);
        $s = $this->client()->sandboxes;
        $id = $this->fake->addSandbox();
        $this->fake->inject(['method' => 'POST', 'path' => '/\/ssh$/', 'respond' => ['status' => 200, 'body' => ['token' => 'tok-should-not-leak']]]);
        $e = $this->refusal(fn () => $s->openSsh($id));
        $this->assertSame(ReduException::UNEXPECTED_ANSWER, $e->errorCode);
        $this->assertNull($e->details);
        $this->assertStringNotContainsString('tok-should-not-leak', self::shown($e));
        $this->fake->inject(['method' => 'POST', 'path' => '/\/terminal$/', 'respond' => ['status' => 201, 'body' => ['kind' => 'websocket', 'token' => 'tok-should-not-leak']]]);
        $e = $this->refusal(fn () => $s->openTerminal($id));
        $this->assertSame(ReduException::UNEXPECTED_ANSWER, $e->errorCode);
        $this->assertStringNotContainsString('tok-should-not-leak', self::shown($e));
    }

    // -- the terminal over the platform's websocket --------------------------------------------------------

    public function testAnyLiveSandboxGetsATerminalOverTheWebsocketWithItsSizeAndIdleTimeoutSent(): void
    {
        $this->fake->set(['streams' => true]);
        $s = $this->client()->sandboxes;
        $id = $this->fake->addSandbox(); // private: not public
        $t = $s->openTerminal($id, cols: 120, rows: 40, idleTimeoutS: 300);
        $this->assertSame(['cols' => 120, 'rows' => 40, 'idle_timeout_s' => 300], $this->lastBody());
        $this->assertInstanceOf(TerminalSession::class, $t);
        $this->assertSame([StreamSession::KIND, 300], [$t->kind, $t->idleTimeoutS]);
        $this->assertSame($this->lastToken(), $t->token());
        $this->assertStringStartsWith('wss://', $t->url);
        $this->assertNotNull($t->note);
        $this->assertStringNotContainsString($t->token(), $this->dumps($t));
        $c = $s->closeTerminal($id);
        $this->assertSame([TerminalClosed::PLATFORM_ENDED, 1], [$c->platformTerminals, $c->platformTerminalsEnded]);
        $this->assertNotNull($c->platformTerminalsNote);
    }

    public function testATerminalSessions202IsOpenedAgainAndStartHandsItBack(): void
    {
        $this->fake->set(['streams' => true]);
        $s = $this->client()->sandboxes;
        $id = $this->fake->addSandbox();
        $this->fake->set(['pending' => ['sessions' => 2]]);
        $this->assertInstanceOf(TerminalSession::class, $s->openTerminal($id));
        $this->assertCount(3, $this->requestsTo('POST', '/\/terminal$/'));
        $this->fake->set(['pending' => ['sessions' => 1]]);
        $p = $s->startOpenTerminal($id);
        $this->assertInstanceOf(PendingRequest::class, $p);
        $this->assertStringStartsWith('sandbox-stream-terminal-', $p->workflowId);
        $this->assertNull($p->password());
        $this->fake->set(['pending' => ['sessions' => 3]]);
        $e = $this->refusal(fn () => $s->openTerminal($id));
        $this->assertSame([202, ReduException::STILL_PENDING], [$e->status, $e->errorCode]);
        $this->assertCount(3 + 1 + 3, $this->requestsTo('POST', '/\/terminal$/'));
    }

    public function testWithoutItAPublicSandboxStillGetsTheWebTerminalAndACloseSaysThePlatformsWereNotClosed(): void
    {
        $s = $this->client()->sandboxes;
        $id = $this->fake->addSandbox(['public' => true, 'name' => 'web']);
        $t = $s->openTerminal($id);
        $this->assertInstanceOf(Terminal::class, $t);
        $this->assertSame(Terminal::KIND, $t->kind);
        $pw = $this->fake->state()['passwords'];
        $this->assertSame(end($pw), $t->password());
        $c = $s->closeTerminal($id);
        $this->assertSame([TerminalClosed::STOPPED, TerminalClosed::PLATFORM_NOT_CLOSED], [$c->terminal, $c->platformTerminals]);
        // the web terminal's 202 still carries its password, and the request's end its kind
        $this->fake->set(['pending' => ['termOpen' => 1]]);
        $p = $s->startOpenTerminal($id);
        $this->assertInstanceOf(PendingRequest::class, $p);
        $this->assertSame(['web', true], [$p->kind, $p->password() !== null]);
        $this->assertSame('web', $s->waitForRequest($p->workflowId)->terminal?->kind);
    }

    // -- error codes ---------------------------------------------------------------------------------------

    public function testRedusOwn5xxCodesOfTheseRoutesAreInTheAnswerCodes(): void
    {
        foreach (['idle_pause_outcome_unknown', 'usage_not_current', 'secrets_failed', 'secrets_outcome_unknown', 'ssh_failed', 'ssh_outcome_unknown',
            ReduException::LIFECYCLE_BUSY, ReduException::TEMPLATE_IN_USE, ReduException::TEMPLATE_BUILD_RATE_LIMITED, ReduException::SSH_KEYS_REVOKED,
            ReduException::DENIED_BY_SANDBOX_RULES, ReduException::TERMINAL_UNAVAILABLE, ReduException::SESSIONS_NOT_CLOSABLE,
            ReduException::COMMAND_STOP_UNCONFIRMED, ReduException::SPEND_CAP_REACHED] as $code) {
            $this->assertContains($code, Sandboxes::SANDBOX_ANSWER_CODES, $code);
        }
    }

    public function testABuildRefusedWith429TemplateBuildRateLimitedIsNeverSentAgain(): void
    {
        $s = $this->client()->sandboxes;
        $this->fake->set(['nextChangeFailure' => ['build' => FakeRedu::A['template_build_rate_limited']]]);
        $e = $this->refusal(fn () => $s->buildTemplate('r', 'python:3.12'));
        $this->assertSame([429, ReduException::TEMPLATE_BUILD_RATE_LIMITED], [$e->status, $e->errorCode]);
        $this->assertCount(1, $this->requestsTo('POST', '/\/templates\/builds$/'));
        $this->assertSame([], $s->listTemplateBuilds());
    }

    public function testAnApiFromBeforeAnswersTheNewRoutes404(): void
    {
        $this->fake->inject(['method' => 'GET', 'path' => '/\/lifecycle$/', 'respond' => ['status' => 404, 'body' => ['error' => ['code' => 'not_found', 'message' => 'Not found']]]]);
        $e = $this->refusal(fn () => $this->client()->sandboxes->getLifecycle($this->fake->addSandbox()));
        $this->assertSame([404, 'not_found'], [$e->status, $e->errorCode]);
    }

    public function testAnotherKeysScopeRefusalIsPassedOn(): void
    {
        $e = $this->refusal(fn () => $this->client(FakeRedu::KEY_STAR)->sandboxes->limits());
        $this->assertSame([403, 'insufficient_scope'], [$e->status, $e->errorCode]);
    }
}
