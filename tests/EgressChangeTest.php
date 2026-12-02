<?php

declare(strict_types=1);

namespace Redu\Sandbox\Tests;

use Redu\Sandbox\EgressChange;
use Redu\Sandbox\EgressPolicy;
use Redu\Sandbox\EgressRule;
use Redu\Sandbox\PendingRequest;
use Redu\Sandbox\ReduException;
use Redu\Sandbox\RequestKind;
use Redu\Sandbox\Sandboxes;
use Redu\Sandbox\Tests\Support\ReduTestCase;

/** A change of a running sandbox's egress rules (PUT /v1/sandboxes/{id}/egress, 21 Nov 2026). */
final class EgressChangeTest extends ReduTestCase
{
    private const EGRESS = '/^\/v1\/sandboxes\/[0-9a-f-]{36}\/egress$/';

    private string $id;

    protected function setUp(): void
    {
        parent::setUp();
        $this->id = $this->fake->addSandbox();
    }

    private static function policy(): EgressPolicy
    {
        return new EgressPolicy(EgressRule::DENY, [EgressRule::allow(hosts: ['pypi.org'], ports: [443])]);
    }

    /** @return array<string, mixed> the body of the last change */
    private function lastBody(): array
    {
        $r = $this->requestsTo('PUT', self::EGRESS);
        return json_decode(end($r)['body'], true);
    }

    public function testAChangeReplacesTheRulesAndEveryReadShowsThem(): void
    {
        $s = $this->client()->sandboxes;
        $this->fake->set(['connectionsClosed' => 3]);
        $ch = $s->changeEgress($this->id, self::policy());
        $this->assertSame(['default_action' => 'deny', 'rules' => [['action' => 'allow', 'hosts' => ['pypi.org'], 'ports' => [443]]]], $this->lastBody());
        $this->assertInstanceOf(EgressChange::class, $ch);
        $this->assertSame([$this->id, 'deny', 1, 3], [$ch->id, $ch->egress->defaultAction, \count($ch->egress->rules), $ch->connectionsClosed]);
        $this->assertNotNull($ch->egress->updatedAt);
        $g = $s->get($this->id)->egress;
        $this->assertSame(['deny', ['pypi.org']], [$g?->defaultAction, $g?->rules[0]->hosts]);
        // allowAll() removes every rule
        $ch = $s->changeEgress($this->id, EgressPolicy::allowAll());
        $this->assertSame(['default_action' => 'allow', 'rules' => []], $this->lastBody());
        $this->assertTrue($ch->egress->allowsAll());
        $this->assertTrue($s->get($this->id)->egress?->allowsAll());
    }

    public function testARulesReadCanBeSentBack(): void
    {
        $s = $this->client()->sandboxes;
        $other = $this->fake->addSandbox();
        $s->changeEgress($other, self::policy());
        $s->changeEgress($this->id, $s->get($other)->egress?->toPolicy() ?? EgressPolicy::allowAll());
        $this->assertSame('deny', $s->get($this->id)->egress?->defaultAction);
    }

    public function testWhatTheClientRefusesBeforeSending(): void
    {
        $s = $this->client()->sandboxes;
        foreach ([fn () => $s->changeEgress('', self::policy()), fn () => new EgressPolicy('block')] as $fn) {
            try {
                $fn();
                $this->fail('expected an InvalidArgumentException');
            } catch (\InvalidArgumentException) {
            }
        }
        $this->assertSame([], $this->requestsTo('PUT', self::EGRESS));
    }

    public function testRedusAnswerToRulesItRefuses(): void
    {
        $s = $this->client()->sandboxes;
        // the body is the policy itself: a field's path has no "egress" in front
        $both = new EgressPolicy(EgressRule::DENY, [EgressRule::allow(hosts: ['a.example'], cidrs: ['192.0.2.0/24'])]);
        $e = $this->refusal(fn () => $s->changeEgress($this->id, $both));
        $this->assertSame(['validation_error', ['rules', 0]], [$e->errorCode, $e->details[0]['path']]);
        $this->fake->inject(['method' => 'PUT', 'path' => self::EGRESS, 'respond' => ['status' => 400, 'body' => ['error' => [
            'code' => 'egress_rules_refused', 'message' => 'These egress rules were refused as written. Nothing changed.']]]]);
        $e = $this->refusal(fn () => $s->changeEgress($this->id, self::policy()));
        $this->assertSame([400, ReduException::EGRESS_RULES_REFUSED], [$e->status, $e->errorCode]);
        $this->assertSame('allow', $s->get($this->id)->egress?->defaultAction);
    }

    public function testA202IsFollowedThroughTheRequest(): void
    {
        $s = $this->client()->sandboxes;
        $this->fake->set(['pending' => ['egress' => 2]]);
        $this->assertSame('deny', $s->changeEgress($this->id, self::policy())->egress->defaultAction);
        $this->assertCount(3, $this->requestsTo('GET', '/^\/v1\/sandboxes\/requests\/sandbox-egress-rules-' . $this->id . '$/'));
        $this->assertCount(1, $this->requestsTo('PUT', self::EGRESS));
        $this->assertSame(RequestKind::ChangeEgress, RequestKind::ofWorkflowId('sandbox-egress-rules-' . $this->id));
        $this->assertSame(900.0, RequestKind::ChangeEgress->limitSeconds());
    }

    public function testStartChangeEgressHandsTheRequestBackAndTheRequestReadsAsAChange(): void
    {
        $s = $this->client()->sandboxes;
        $this->fake->set(['pending' => ['egress' => 1]]);
        $p = $s->startChangeEgress($this->id, self::policy());
        $this->assertInstanceOf(PendingRequest::class, $p);
        $this->assertSame('sandbox-egress-rules-' . $this->id, $p->workflowId);
        $this->assertFalse($s->getRequest($p->workflowId)->done);
        $st = $s->getRequest($p->workflowId);
        $this->assertTrue($st->done);
        $this->assertSame(RequestKind::ChangeEgress, $st->kind);
        $this->assertSame('deny', $st->egress?->egress->defaultAction);
        $this->assertNull($st->sandbox);
    }

    public function testEgressChangeUnavailableAndBusy(): void
    {
        $s = $this->client()->sandboxes;
        $this->fake->set(['egressChangeOffered' => false]);
        $e = $this->refusal(fn () => $s->changeEgress($this->id, self::policy()));
        $this->assertSame([409, ReduException::EGRESS_CHANGE_UNAVAILABLE], [$e->status, $e->errorCode]);
        $this->assertStringContainsString('create a sandbox with them', (string) $e->hint);
        // after a 202, the failure is how the request ended, with its workflow id
        $this->fake->set(['pending' => ['egress' => 1]]);
        $e = $this->refusal(fn () => $s->changeEgress($this->id, self::policy()));
        $this->assertSame([ReduException::EGRESS_CHANGE_UNAVAILABLE, 'sandbox-egress-rules-' . $this->id], [$e->errorCode, $e->workflowId]);
        $this->fake->set(['egressChangeOffered' => true, 'pending' => ['egress' => 5]]);
        $s->startChangeEgress($this->id, self::policy());
        $e = $this->refusal(fn () => $s->changeEgress($this->id, EgressPolicy::allowAll()));
        $this->assertSame([ReduException::EGRESS_CHANGE_BUSY, 'sandbox-egress-rules-' . $this->id], [$e->errorCode, $e->workflowId]);
    }

    public function testALostOutcomeIsThrownAndNeverSentAgain(): void
    {
        $s = $this->client()->sandboxes;
        $this->fake->inject(['method' => 'PUT', 'path' => self::EGRESS, 'respond' => ['status' => 502, 'body' => ['error' => [
            'code' => 'egress_change_outcome_unknown', 'message' => 'The egress rules may have been changed, but the answer was lost.']]]]);
        $e = $this->refusal(fn () => $s->changeEgress($this->id, self::policy()));
        $this->assertSame(ReduException::EGRESS_CHANGE_OUTCOME_UNKNOWN, $e->errorCode);
        $this->assertCount(1, $this->requestsTo('PUT', self::EGRESS));
        // no answer at all is not sent again either
        $this->fake->inject(['method' => 'PUT', 'path' => self::EGRESS, 'delayMs' => 600]);
        $e = $this->refusal(fn () => $this->client(requestTimeout: 0.2)->sandboxes->changeEgress($this->id, self::policy()));
        $this->assertSame(ReduException::NETWORK_ERROR, $e->errorCode);
        usleep(600_000);
        $this->assertCount(2, $this->requestsTo('PUT', self::EGRESS));
    }

    public function testASuspendedAnUnknownAndAnotherAccountsSandbox(): void
    {
        $s = $this->client()->sandboxes;
        $suspended = $this->fake->addSandbox(['status' => 'suspended']);
        $this->assertSame('sandbox_suspended', $this->refusal(fn () => $s->changeEgress($suspended, self::policy()))->errorCode);
        $e = $this->refusal(fn () => $s->changeEgress('00000000-0000-4000-8000-000000000000', self::policy()));
        $this->assertSame([404, 'sandbox_not_found'], [$e->status, $e->errorCode]);
        $theirs = $this->fake->addSandbox([], 'p2');
        $this->assertSame(404, $this->refusal(fn () => $s->changeEgress($theirs, self::policy()))->status);
    }

    public function testTheCodesAreRedusAnswers(): void
    {
        foreach ([ReduException::EGRESS_CHANGE_UNAVAILABLE, ReduException::EGRESS_CHANGE_UNSUPPORTED,
            ReduException::EGRESS_CHANGE_BUSY, ReduException::EGRESS_CHANGE_OUTCOME_UNKNOWN,
            ReduException::EGRESS_NOT_FILTERED, ReduException::EGRESS_RULES_REFUSED,
            ReduException::SANDBOX_CHANGING] as $code) {
            $this->assertContains($code, Sandboxes::SANDBOX_ANSWER_CODES);
        }
    }
}
