<?php

declare(strict_types=1);

namespace Redu\Sandbox\Tests;

use Redu\Sandbox\EndedSandbox;
use Redu\Sandbox\ExtendedSandbox;
use Redu\Sandbox\FreeSandbox;
use Redu\Sandbox\FreeSandboxReason;
use Redu\Sandbox\PendingRequest;
use Redu\Sandbox\ReduException;
use Redu\Sandbox\Sandboxes;
use Redu\Sandbox\SandboxSize;
use Redu\Sandbox\Tests\Fake\FakeRedu;
use Redu\Sandbox\Tests\Support\ReduTestCase;

/**
 * The API of 1 Dec 2026, against the fake redu: a sandbox with no end (timeout_s 0 at a create or an extend, where
 * GET /v1/sandboxes/limits says no_end true), finite lifetimes up to the account's own longest life (max_lifetime_s),
 * the account's free sandbox (the create's free), the limits' new fields, and the codes of both.
 */
final class NoEndAndFreeSandboxTest extends ReduTestCase
{
    private const YEAR_S = 31536000;
    private const MONTH_S = 2592000;
    private const CREATES = '/^\/v1\/sandboxes$/';
    private const VOLUME = '6a0e3c43-0d7e-4b8e-9b1f-2a6f5f1b9c01';

    /** @return mixed the last request's JSON body, null when it had none */
    private function lastBody(): mixed
    {
        $seen = $this->fake->seen();
        $b = end($seen)['body'];
        return $b === '' ? null : json_decode($b, true);
    }

    /** A platform that offers no end (SANDBOX_MAX_LIFETIME_DAYS=0) to an account with a card, as p1's has. */
    private function offerNoEnd(): void
    {
        $this->fake->set(['maxLifetimeDays' => 0]);
    }

    /** The sandboxes of p2, an account with no card. */
    private function noCard(): Sandboxes
    {
        return $this->client(FakeRedu::KEY_OTHER)->sandboxes;
    }

    private static function ago(int $seconds): string
    {
        return gmdate('Y-m-d\TH:i:s\Z', time() - $seconds);
    }

    // -- a sandbox with no end ---------------------------------------------------------------------------------

    public function testACreateWithTimeout0HasNoEndInEveryRead(): void
    {
        $this->offerNoEnd();
        $s = $this->client()->sandboxes;
        $sb = $s->create(template: 'ubuntu-node', timeoutS: 0);
        $this->assertSame(0, $this->lastBody()['timeout_s']);
        $this->assertSame([null, null], [$sb->expiresAt, $sb->maxExpiresAt]);
        $one = $s->get($sb->id);
        $this->assertSame([null, null], [$one->expiresAt, $one->maxExpiresAt]);
        $this->assertNull($s->list()[0]->expiresAt);
        $l = $s->getLifecycle($sb->id);
        $this->assertSame([null, null], [$l->expiresAt, $l->maxExpiresAt]);
        $this->assertNull($s->pause($sb->id)->expiresAt);
    }

    public function testNoEndIsRefusedByReduWithItsOwnCodesAndNeverByTheClient(): void
    {
        $s = $this->client()->sandboxes;
        // the platform does not offer it: a validation issue on timeout_s, in redu's words
        $e = $this->refusal(fn () => $s->create(template: 'ubuntu-node', timeoutS: 0));
        $this->assertSame([400, 'validation_error', ['timeout_s']], [$e->status, $e->errorCode, $e->details[0]['path']]);
        $this->assertStringContainsString('not offered', $e->getMessage());
        $this->offerNoEnd();
        // an account with no card: 403 no_end_needs_card, never a billing code
        $e = $this->refusal(fn () => $this->noCard()->create(template: 'ubuntu-node', timeoutS: 0, free: false));
        $this->assertSame([403, ReduException::NO_END_NEEDS_CARD], [$e->status, $e->errorCode]);
        // never with volumes attached
        $e = $this->refusal(fn () => $s->create(template: 'ubuntu-node', timeoutS: 0, volumes: [self::VOLUME]));
        $this->assertSame([400, ['timeout_s']], [$e->status, $e->details[0]['path']]);
        $this->assertStringContainsString('volumes attached', $e->getMessage());
        // not right now: redu's own 503, thrown as it is, and the create is never sent again by the client
        $this->fake->set(['noEndDown' => true]);
        $e = $this->refusal(fn () => $s->create(template: 'ubuntu-node', timeoutS: 0));
        $this->assertSame([503, ReduException::NO_END_UNAVAILABLE], [$e->status, $e->errorCode]);
        $this->assertStringContainsString('Try again in a few minutes', (string) $e->hint);
        $this->assertCount(4, $this->requestsTo('POST', self::CREATES));
        $this->assertSame([], $s->list());
    }

    public function testACreateWhoseRequestEndsWithNoEndUnavailableIsThrownAtOnce(): void
    {
        $this->offerNoEnd();
        $this->fake->set(['noEndDown' => true, 'pending' => ['create' => 1]]);
        $e = $this->refusal(fn () => $this->client()->sandboxes->create(template: 'ubuntu-node', timeoutS: 0, waitTimeout: 5.0));
        $this->assertSame([503, ReduException::NO_END_UNAVAILABLE], [$e->status, $e->errorCode]);
        $this->assertStringStartsWith('sandbox-create-', (string) $e->workflowId);
        // one 202 and the answer: a 503 with one of redu's own codes is how the request ended, never read again as an
        // answer that did not come
        $this->assertCount(2, $this->requestsTo('GET', '/^\/v1\/sandboxes\/requests\//'));
    }

    public function testExtendWith0TakesTheEndAwayAndASandboxWithNoEndKeepsIt(): void
    {
        $this->offerNoEnd();
        $s = $this->client()->sandboxes;
        $id = $this->fake->addSandbox();
        $before = $this->fake->state()['rows'][$id]['sb']['expires_at'];
        $x = $s->extend($id, 0);
        $this->assertSame(['timeout_s' => 0], $this->lastBody());
        $this->assertInstanceOf(ExtendedSandbox::class, $x);
        $this->assertSame([null, null, $before, true, false], [$x->expiresAt, $x->maxExpiresAt, $x->previousExpiresAt, $x->extended, $x->capped]);
        $this->assertNull($s->get($id)->expiresAt);
        // an extend of a sandbox with no end changes nothing
        $y = $s->extend($id, 7200);
        $this->assertSame([null, null, false], [$y->expiresAt, $y->previousExpiresAt, $y->extended]);
        $this->assertFalse($s->extend($id, 0)->extended);
        // nor does a lifecycle change's timeoutS
        $l = $s->setLifecycle($id, timeoutS: 600);
        $this->assertSame([null, null, false], [$l->changed->expiresAt?->from, $l->changed->expiresAt?->to, $l->changed->expiresAt?->extended]);
        $this->assertNull($l->expiresAt);
    }

    public function testA202ExtendToNoEndIsWaitedOn(): void
    {
        $this->offerNoEnd();
        $id = $this->fake->addSandbox();
        $this->fake->set(['pending' => ['extend' => 1]]);
        $x = $this->client()->sandboxes->extend($id, 0);
        $this->assertInstanceOf(ExtendedSandbox::class, $x);
        $this->assertNull($x->expiresAt);
        $this->assertTrue($x->extended);
    }

    public function testExtendWith0IsRefusedWithoutACardWithVolumesAndWhenItCannotBeGiven(): void
    {
        $this->offerNoEnd();
        $theirs = $this->fake->addSandbox([], 'p2');
        $e = $this->refusal(fn () => $this->noCard()->extend($theirs, 0));
        $this->assertSame([403, ReduException::NO_END_NEEDS_CARD], [$e->status, $e->errorCode]);
        $s = $this->client()->sandboxes;
        $mounted = $this->fake->addSandbox(['volumes' => [['volume_id' => self::VOLUME, 'mount_path' => '/w', 'status' => 'attached']]]);
        $e = $this->refusal(fn () => $s->extend($mounted, 0));
        $this->assertSame([400, ['timeout_s']], [$e->status, $e->details[0]['path']]);
        $id = $this->fake->addSandbox();
        $before = $this->fake->state()['rows'][$id]['sb']['expires_at'];
        $this->fake->set(['noEndDown' => true]);
        $e = $this->refusal(fn () => $s->extend($id, 0));
        $this->assertSame([503, ReduException::NO_END_UNAVAILABLE], [$e->status, $e->errorCode]);
        // it keeps the end it had, and the extend is not sent again
        $this->assertSame($before, $s->get($id)->expiresAt);
        $this->assertCount(1, $this->requestsTo('POST', '/\/' . $id . '\/extend$/'));
    }

    public function testAFiniteTimeoutIsSentAsGivenAndReduHoldsTheAccountsLongestLife(): void
    {
        // with a card, on a platform with no longest life: up to 365 days at once, and no latest end
        $this->offerNoEnd();
        $s = $this->client()->sandboxes;
        $sb = $s->create(template: 'ubuntu-node', timeoutS: self::YEAR_S);
        $this->assertSame(self::YEAR_S, $this->lastBody()['timeout_s']);
        $this->assertGreaterThan(time() + self::YEAR_S - 120, strtotime((string) $sb->expiresAt));
        $this->assertNull($sb->maxExpiresAt);
        $this->assertFalse($s->extend($sb->id, self::YEAR_S)->capped);
        $e = $this->refusal(fn () => $s->create(template: 'ubuntu-node', timeoutS: self::YEAR_S + 1));
        $this->assertSame([400, ['timeout_s']], [$e->status, $e->details[0]['path']]);
        // an account with no card: 30 days, said by redu, and the ask sent as it was given
        $e = $this->refusal(fn () => $this->noCard()->create(template: 'ubuntu-node', timeoutS: self::MONTH_S + 1, free: false));
        $this->assertStringContainsString('at most 2592000 (30 days) for an account with no card', $e->getMessage());
        $this->assertSame(self::MONTH_S + 1, $this->lastBody()['timeout_s']);
    }

    public function testWhereThePlatformHolds30DaysTheLatestEndIsRead(): void
    {
        $s = $this->client()->sandboxes;
        $sb = $s->create(template: 'ubuntu-node', timeoutS: self::MONTH_S);
        $this->assertNotNull($sb->maxExpiresAt);
        $this->assertEqualsWithDelta(strtotime((string) $sb->createdAt) + self::MONTH_S, strtotime((string) $sb->maxExpiresAt), 1);
        $e = $this->refusal(fn () => $s->create(template: 'ubuntu-node', timeoutS: self::MONTH_S + 1));
        $this->assertSame([400, ['timeout_s']], [$e->status, $e->details[0]['path']]);
        $old = $this->fake->addSandbox(['created_at' => self::ago(86400)]);
        $this->assertTrue($s->extend($old, self::MONTH_S)->capped);
    }

    public function testAForkAndALifecycleChangeStayFinite(): void
    {
        $this->offerNoEnd();
        $s = $this->client()->sandboxes;
        $id = $this->fake->addSandbox();
        $e = $this->refusal(fn () => $s->fork($id, timeoutS: 0));
        $this->assertSame([['timeout_s' => 0], ['timeout_s']], [$this->lastBody(), $e->details[0]['path']]);
        $e = $this->refusal(fn () => $s->setLifecycle($id, timeoutS: 0));
        $this->assertSame([['timeout_s' => 0], ['timeout_s']], [$this->lastBody(), $e->details[0]['path']]);
        $copy = $s->fork($id, timeoutS: self::YEAR_S);
        $this->assertGreaterThan(time() + self::YEAR_S - 120, strtotime((string) $copy->expiresAt));
    }

    // -- the limits ------------------------------------------------------------------------------------------

    public function testLimitsSayHowLongTheAccountsSandboxesMayLive(): void
    {
        $l = $this->client()->sandboxes->limits();
        $this->assertSame([self::MONTH_S, false], [$l->maxLifetimeS, $l->noEnd]);
        $this->offerNoEnd();
        $l = $this->client()->sandboxes->limits();
        $this->assertSame([self::YEAR_S, true], [$l->maxLifetimeS, $l->noEnd]);
        $l = $this->noCard()->limits();
        $this->assertSame([self::MONTH_S, false], [$l->maxLifetimeS, $l->noEnd]);
    }

    public function testLimitsCarryTheFreeSandboxsMonth(): void
    {
        $this->fake->set(['freeHoursUsed' => 12.5]);
        $f = $this->client()->sandboxes->limits()->freeSandbox;
        $this->assertInstanceOf(FreeSandbox::class, $f);
        $this->assertSame([true, null, 12.5, 37.5, 50], [$f->available, $f->reason, $f->hoursUsed, $f->hoursLeft, $f->hoursPerMonth]);
        $this->assertSame(gmmktime(0, 0, 0, (int) gmdate('n') + 1, 1, (int) gmdate('Y')), strtotime((string) $f->resetsAt));
        $this->assertSame([gmdate('Y-m'), null], [$f->month, $f->sandboxId]);
        $this->assertInstanceOf(SandboxSize::class, $f->size);
        $this->assertSame([1, 1024], [$f->size->vcpus, $f->size->memoryMb]);
        $this->assertStringContainsString('suspended time does not', (string) $f->counted);
        $this->assertStringContainsString('deleted', (string) $f->atLimit);
        // the free sandbox's own longest life, 30 days, also where the account's other sandboxes may have no end
        $this->assertSame(self::MONTH_S, $f->maxLifetimeS);
        $this->offerNoEnd();
        $l = $this->client()->sandboxes->limits();
        $this->assertSame([true, self::MONTH_S], [$l->noEnd, $l->freeSandbox?->maxLifetimeS]);
    }

    public function testAFreeSandboxViewWithoutItsFieldsReadsNull(): void
    {
        $f = new FreeSandbox([]);
        $fields = ['available', 'reason', 'size', 'hoursPerMonth', 'hoursUsed', 'hoursLeft', 'month', 'resetsAt', 'sandboxId', 'counted', 'atLimit', 'maxLifetimeS'];
        // one property for each field of the API's view, each null when redu leaves it out
        $this->assertSame($fields, array_map(static fn (\ReflectionProperty $p): string => $p->getName(), (new \ReflectionClass(FreeSandbox::class))->getProperties()));
        foreach ($fields as $k) {
            $this->assertNull($f->$k, $k);
        }
        // available is what redu says, never a guess: false only when it says false
        $this->assertFalse((new FreeSandbox(['available' => false]))->available);
    }

    public function testAFreeSandboxTheAccountCannotHaveSaysWhy(): void
    {
        $this->fake->set(['freeRefusal' => FakeRedu::A['free_sandbox_unavailable']]);
        $s = $this->client()->sandboxes;
        $f = $s->limits()->freeSandbox;
        $this->assertFalse($f?->available);
        $this->assertInstanceOf(FreeSandboxReason::class, $f?->reason);
        $this->assertSame(ReduException::FREE_SANDBOX_UNAVAILABLE, $f->reason->code);
        $this->assertStringContainsString('setup is not complete', $f->reason->message);
        $this->assertStringContainsString("Complete the account's setup", (string) $f->reason->hint);
        // a create of it is refused with the same answer, before its options are looked at
        $e = $this->refusal(fn () => $s->create(template: 'ubuntu-node', free: true, vcpus: 2));
        $this->assertSame([403, ReduException::FREE_SANDBOX_UNAVAILABLE], [$e->status, $e->errorCode]);
        // a reason without a hint reads it null
        $this->fake->inject(['method' => 'GET', 'path' => '/^\/v1\/sandboxes\/limits$/', 'respond' => ['status' => 200, 'body' => [
            'limits' => ['sandboxes' => 10], 'used' => ['sandboxes' => 0], 'max_lifetime_s' => self::MONTH_S, 'no_end' => false,
            'free_sandbox' => ['available' => false, 'reason' => ['code' => 'trial_exhausted', 'message' => 'Your seven-day free trial has expired, and with it the free sandbox.']],
        ]]]);
        $f = $s->limits()->freeSandbox;
        $this->assertSame(['trial_exhausted', null, null], [$f?->reason?->code, $f?->reason?->hint, $f?->hoursLeft]);
    }

    public function testLimitsFromAnApiWithoutTheNewFieldsReadNull(): void
    {
        $this->fake->set(['limitsLifetime' => false, 'limitsFree' => false]);
        $l = $this->client()->sandboxes->limits();
        $this->assertSame([null, null, null], [$l->maxLifetimeS, $l->noEnd, $l->freeSandbox]);
        $this->assertSame(10, $l->limits->sandboxes);
    }

    // -- the free sandbox ------------------------------------------------------------------------------------

    public function testFreeIsSentOnlyWhenGiven(): void
    {
        $s = $this->client()->sandboxes;
        $paid = $s->create(template: 'ubuntu-node');
        $this->assertArrayNotHasKey('free', $this->lastBody());
        $this->assertFalse($paid->free);
        $s->create(template: 'ubuntu-node', free: false);
        $this->assertFalse($this->lastBody()['free']);
        $this->fake->set(['pending' => ['create' => 1]]);
        $this->assertInstanceOf(PendingRequest::class, $s->startCreate(template: 'ubuntu-node', free: false));
        $this->assertFalse($this->lastBody()['free']);
    }

    public function testTheFreeSandboxIsCreatedThroughTheReduMcpOnly(): void
    {
        $e = $this->refusal(fn () => $this->client()->sandboxes->create(template: 'ubuntu-node', free: true));
        $this->assertSame([403, ReduException::FREE_SANDBOX_MCP_ONLY], [$e->status, $e->errorCode]);
        $this->assertTrue($this->lastBody()['free']);
        $this->assertStringContainsString('redu MCP', (string) $e->hint);
        // an account with no card asks for its free sandbox unless it says free: false
        $e = $this->refusal(fn () => $this->noCard()->create(template: 'ubuntu-node'));
        $this->assertSame(ReduException::FREE_SANDBOX_MCP_ONLY, $e->errorCode);
        $this->assertArrayNotHasKey('free', $this->lastBody());
        $this->assertSame([], $this->fake->state()['rows']);
    }

    public function testOnceMadeTheFreeSandboxIsOneAtATimeAndItsRefusalsCarryTheirCodes(): void
    {
        $this->fake->set(['mcpSigned' => true]); // as a request of the redu MCP's own would be
        $s = $this->client()->sandboxes;
        $sb = $s->create(template: 'python', free: true);
        $this->assertSame([true, 1, 1024], [$sb->free, $sb->vcpus, $sb->memoryMb]);
        $this->assertTrue($s->get($sb->id)->free);
        $this->assertSame($sb->id, $s->limits()->freeSandbox?->sandboxId);
        $e = $this->refusal(fn () => $s->create(template: 'ubuntu-node', free: true));
        $this->assertSame([403, ReduException::FREE_SANDBOX_EXISTS], [$e->status, $e->errorCode]);
        $this->assertStringContainsString($sb->id, $e->getMessage());
        $s->delete($sb->id);
        $this->fake->set(['freeCreating' => true]);
        $e = $this->refusal(fn () => $s->create(template: 'ubuntu-node', free: true));
        $this->assertSame([409, ReduException::FREE_SANDBOX_CREATING], [$e->status, $e->errorCode]);
        $this->fake->set(['freeCreating' => false, 'freeHoursUsed' => 50]);
        $e = $this->refusal(fn () => $s->create(template: 'ubuntu-node', free: true));
        $this->assertSame([402, ReduException::FREE_SANDBOX_HOURS_USED], [$e->status, $e->errorCode]);
        $e = $this->refusal(fn () => $s->create(template: 'ubuntu-node', free: true, vcpus: 2));
        $this->assertSame([403, ReduException::FREE_SANDBOX_OPTIONS], [$e->status, $e->errorCode]);
    }

    public function testTheFreeSandboxNeverHasNoEndAndLivesAtMost30Days(): void
    {
        $this->offerNoEnd(); // p1 has a card: its paid sandboxes may have no end, its free one never
        $this->fake->set(['mcpSigned' => true]);
        $s = $this->client()->sandboxes;
        $e = $this->refusal(fn () => $s->create(template: 'ubuntu-node', free: true, timeoutS: 0));
        $this->assertSame([403, ReduException::FREE_SANDBOX_OPTIONS], [$e->status, $e->errorCode]);
        $this->assertSame(0, $this->lastBody()['timeout_s']);
        $e = $this->refusal(fn () => $s->create(template: 'ubuntu-node', free: true, timeoutS: self::MONTH_S + 1));
        $this->assertSame([400, ['timeout_s']], [$e->status, $e->details[0]['path']]);
        $this->assertStringContainsString('for the free sandbox', $e->getMessage());
        $sb = $s->create(template: 'ubuntu-node', free: true, timeoutS: 600);
        // its extend: never 0, at most 30 days after its create; its lifecycle: no maxSpend; its size: its own
        $e = $this->refusal(fn () => $s->extend($sb->id, 0));
        $this->assertSame([403, ReduException::FREE_SANDBOX_OPTIONS, ['timeout_s' => 0]], [$e->status, $e->errorCode, $this->lastBody()]);
        $this->assertStringContainsString('takes no end', $e->getMessage());
        $e = $this->refusal(fn () => $s->extend($sb->id, self::MONTH_S + 1));
        $this->assertSame([400, ['timeout_s']], [$e->status, $e->details[0]['path']]);
        $e = $this->refusal(fn () => $s->setLifecycle($sb->id, maxSpend: 5.0));
        $this->assertSame([403, ReduException::FREE_SANDBOX_OPTIONS], [$e->status, $e->errorCode]);
        $e = $this->refusal(fn () => $s->resize($sb->id, vcpus: 2));
        $this->assertSame([403, ReduException::FREE_SANDBOX_SIZE], [$e->status, $e->errorCode]);
        // a free sandbox made a day ago lives 29 more days at most, whatever the ask
        $older = $this->fake->addSandbox(['free' => true, 'vcpus' => 1, 'memory_mb' => 1024, 'created_at' => self::ago(86400)]);
        $this->assertTrue($s->extend($older, self::MONTH_S)->capped);
    }

    public function testTheCodesOfNoEndAndTheFreeSandboxAreRedusOwnAnswers(): void
    {
        $codes = [ReduException::NO_END_NEEDS_CARD, ReduException::NO_END_UNAVAILABLE, ReduException::FREE_SANDBOX_OPTIONS,
            ReduException::FREE_SANDBOX_MCP_ONLY, ReduException::FREE_SANDBOX_EXISTS, ReduException::FREE_SANDBOX_CREATING,
            ReduException::FREE_SANDBOX_HOURS_USED, ReduException::FREE_SANDBOX_SIZE, ReduException::FREE_SANDBOX_UNAVAILABLE];
        $this->assertSame(['no_end_needs_card', 'no_end_unavailable', 'free_sandbox_options', 'free_sandbox_mcp_only', 'free_sandbox_exists',
            'free_sandbox_creating', 'free_sandbox_hours_used', 'free_sandbox_size', 'free_sandbox_unavailable'], $codes);
        foreach ($codes as $c) {
            // a 5xx with one of these is redu's answer about the request, never one that did not come
            $this->assertContains($c, Sandboxes::SANDBOX_ANSWER_CODES);
        }
    }

    public function testASandboxWithNoEndLostToAHardwareFailureEndsAsLost(): void
    {
        $this->assertSame('lost', EndedSandbox::LOST);
        $ended = $this->fake->addEnded(['end_reason' => 'lost']);
        $this->assertSame(EndedSandbox::LOST, $this->client()->sandboxes->getEnded($ended['id'])->endReason);
    }
}
