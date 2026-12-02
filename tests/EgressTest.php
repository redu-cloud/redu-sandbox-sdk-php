<?php

declare(strict_types=1);

namespace Redu\Sandbox\Tests;

use Redu\Sandbox\EgressEvent;
use Redu\Sandbox\EgressLogPage;
use Redu\Sandbox\EgressPolicy;
use Redu\Sandbox\EgressRule;
use Redu\Sandbox\ReduException;
use Redu\Sandbox\SandboxEgress;
use Redu\Sandbox\Tests\Support\ReduTestCase;

/** Egress rules at a create, as every read shows them, and the egress log: one page, and every page in turn. */
final class EgressTest extends ReduTestCase
{
    private const DENY_PYPI = [
        'default_action' => 'deny',
        'rules' => [
            ['action' => 'allow', 'hosts' => ['pypi.org', '*.pythonhosted.org'], 'ports' => [443]],
            ['action' => 'allow', 'cidrs' => ['198.51.100.0/24']],
            ['action' => 'deny', 'ports' => [25, '8000-8999']],
        ],
    ];

    private const LOG = '/\/egress\/log$/';

    private static function policy(): EgressPolicy
    {
        return new EgressPolicy(EgressRule::DENY, [
            EgressRule::allow(hosts: ['pypi.org', '*.pythonhosted.org'], ports: [443]),
            EgressRule::allow(cidrs: ['198.51.100.0/24']),
            EgressRule::deny(ports: [25, '8000-8999']),
        ]);
    }

    private static function at(int $seq): string
    {
        return sprintf('2026-11-20T10:00:%02d.000Z', $seq % 60);
    }

    /** @return array<string, mixed> */
    private static function connect(int $seq, string $host = 'pypi.org'): array
    {
        return ['type' => 'connect', 'seq' => $seq, 'at' => self::at($seq), 'host' => $host, 'claimed_host' => null,
            'address' => '151.101.0.223', 'requested_address' => null, 'port' => 443, 'protocol' => 'tls'];
    }

    /** @return list<int> */
    private static function seqs(iterable $events): array
    {
        $out = [];
        foreach ($events as $e) {
            $out[] = $e->seq;
        }
        return $out;
    }

    /** @return list<string> the since of each read of the log, in order */
    private function sinces(): array
    {
        return array_map(static function (array $r): string {
            parse_str($r['query'], $q);
            return (string) ($q['since'] ?? '0');
        }, $this->requestsTo('GET', self::LOG));
    }

    // -- rules at a create ---------------------------------------------------------------------------------

    public function testCreateWithEgressRules(): void
    {
        $s = $this->client()->sandboxes;
        $sb = $s->create(template: 'ubuntu-node', egress: self::policy());
        $body = json_decode($this->requestsTo('POST', '/^\/v1\/sandboxes$/')[0]['body'], true);
        $this->assertSame(self::DENY_PYPI, $body['egress']);
        $e = $sb->egress;
        $this->assertInstanceOf(SandboxEgress::class, $e);
        $this->assertSame(EgressRule::DENY, $e->defaultAction);
        $this->assertCount(3, $e->rules);
        $this->assertSame(['pypi.org', '*.pythonhosted.org'], $e->rules[0]->hosts);
        $this->assertSame([443], $e->rules[0]->ports);
        $this->assertNull($e->rules[0]->cidrs);
        $this->assertSame(['198.51.100.0/24'], $e->rules[1]->cidrs);
        $this->assertSame([25, '8000-8999'], $e->rules[2]->ports);
        $this->assertSame(EgressRule::DENY, $e->rules[2]->action);
        $this->assertSame($sb->createdAt, $e->updatedAt);
        $this->assertFalse($e->allowsAll());
        $this->assertSame(EgressRule::DENY, $s->get($sb->id)->egress?->defaultAction);
    }

    public function testASandboxWithoutRulesReadsAllowAllAndAnOlderApiReadsNull(): void
    {
        $s = $this->client()->sandboxes;
        $sb = $s->create(template: 'ubuntu-node');
        $this->assertSame('{"template":"ubuntu-node"}', $this->requestsTo('POST', '/^\/v1\/sandboxes$/')[0]['body'], 'no egress is sent when none is given');
        $this->assertTrue($sb->egress?->allowsAll());
        $this->assertNull($sb->egress?->updatedAt);
        $this->assertNull($sb->fromSnapshot);
        $this->assertNull($sb->forkedFrom);
        $old = ['id' => $sb->id, 'name' => null, 'template' => 'ubuntu-node', 'status' => 'running'];
        $this->fake->inject(['method' => 'GET', 'path' => self::SB, 'respond' => ['status' => 200, 'body' => $old]]);
        $one = $s->get($sb->id);
        $this->assertNull($one->egress);
        $this->assertNull($one->fromSnapshot);
        $this->assertNull($one->forkedFrom);
    }

    public function testASandboxsRulesMakeThePolicyOfAnother(): void
    {
        $s = $this->client()->sandboxes;
        $a = $s->create(template: 'ubuntu-node', egress: self::policy());
        $this->assertEquals(self::policy(), $a->egress?->toPolicy());
        $s->create(template: 'ubuntu-node', egress: $a->egress?->toPolicy());
        $this->assertSame(self::DENY_PYPI, json_decode($this->requestsTo('POST', '/^\/v1\/sandboxes$/')[1]['body'], true)['egress']);
        $this->assertSame(['default_action' => 'allow', 'rules' => []], EgressPolicy::allowAll()->toArray());
        $s->create(template: 'ubuntu-node', egress: EgressPolicy::allowAll());
        $this->assertSame('{"template":"ubuntu-node","egress":{"default_action":"allow","rules":[]}}', $this->requestsTo('POST', '/^\/v1\/sandboxes$/')[2]['body']);
    }

    public function testRulesCheckTheirTypesBeforeAnythingIsSent(): void
    {
        foreach ([
            static fn () => new EgressPolicy('block'),
            static fn () => new EgressPolicy(EgressRule::DENY, ['not a rule']),
            static fn () => new EgressPolicy(EgressRule::DENY, ['a' => EgressRule::allow(ports: [443])]),
            static fn () => EgressRule::allow(hosts: ['pypi.org', 443]),
            static fn () => EgressRule::allow(hosts: ['x' => 'pypi.org']),
            static fn () => EgressRule::deny(cidrs: [10]),
            static fn () => EgressRule::allow(ports: [443.5]),
            static fn () => EgressRule::allow(ports: ['a' => 443]),
        ] as $i => $make) {
            try {
                $make();
                $this->fail("case $i was not refused");
            } catch (\InvalidArgumentException) {
            }
        }
        $this->assertSame([], $this->fake->seen());
        $this->assertSame(['action' => 'deny', 'cidrs' => ['192.0.2.0/24']], EgressRule::deny(cidrs: ['192.0.2.0/24'])->toArray());
    }

    public function testWhatRedusSchemaRefusesComesBackAs400(): void
    {
        $s = $this->client()->sandboxes;
        // hosts and cidrs in one rule: the client checks only the types, redu refuses it, with the rule's path
        $bad = new EgressPolicy(EgressRule::DENY, [EgressRule::allow(ports: [443]), EgressRule::allow(hosts: ['a.example'], cidrs: ['1.2.3.0/24'])]);
        $e = $this->refusal(fn () => $s->create(template: 'ubuntu-node', egress: $bad));
        $this->assertSame('validation_error', $e->errorCode);
        $this->assertSame(400, $e->status);
        $this->assertSame(['egress', 'rules', 1], $e->details[0]['path'] ?? null);
        $e = $this->refusal(fn () => $s->create(template: 'ubuntu-node', egress: new EgressPolicy(EgressRule::DENY, [EgressRule::allow()])));
        $this->assertSame(['egress', 'rules', 0], $e->details[0]['path'] ?? null);
        $this->assertSame([], $s->list());
    }

    // -- the log -------------------------------------------------------------------------------------------

    public function testOnePageOfEveryKindOfEvent(): void
    {
        $id = $this->fake->addSandbox();
        $this->fake->addEgressRecords(
            $id, self::connect(1), 2,
            ['type' => 'denied', 'seq' => 3, 'at' => self::at(3), 'connect_seq' => 1, 'rule' => 2],
            ['type' => 'denied', 'seq' => 4, 'at' => self::at(4), 'connect_seq' => 1, 'rule' => 'default'],
            ['type' => 'closed', 'seq' => 5, 'at' => self::at(5), 'connect_seq' => 1, 'bytes_out' => 517, 'bytes_in' => 4096, 'duration_ms' => 12.5],
            ['type' => 'failed', 'seq' => 6, 'at' => null, 'connect_seq' => 1],
            ['type' => 'refused', 'seq' => 7, 'at' => self::at(7), 'reason' => 'too_fast',
                'counts' => ['too_many_open' => 0, 'too_fast' => 3, 'local_address' => 0], 'address' => '192.0.2.1', 'port' => 80],
        );
        $page = $this->client()->sandboxes->egressLog($id);
        $this->assertSame('', $this->requestsTo('GET', self::LOG)[0]['query'], 'since 0 and the default limit are left to redu');
        $this->assertInstanceOf(EgressLogPage::class, $page);
        $this->assertSame([7, false], [$page->nextSince, $page->more]);
        [$c, $d, $dd, $cl, $f, $r] = $page->events;
        $this->assertSame([EgressEvent::CONNECT, 1, 'pypi.org', null, '151.101.0.223', 443, 'tls'], [$c->type, $c->seq, $c->host, $c->claimedHost, $c->address, $c->port, $c->protocol]);
        $this->assertSame(self::at(1), $c->at);
        $this->assertSame([EgressEvent::DENIED, 1, 2], [$d->type, $d->connectSeq, $d->rule]);
        $this->assertSame('default', $dd->rule);
        $this->assertSame([EgressEvent::CLOSED, 517, 4096, 12.5], [$cl->type, $cl->bytesOut, $cl->bytesIn, $cl->durationMs]);
        $this->assertSame([EgressEvent::FAILED, null, 1], [$f->type, $f->at, $f->connectSeq]);
        $this->assertSame([EgressEvent::REFUSED, EgressEvent::TOO_FAST, 3, '192.0.2.1', 80], [$r->type, $r->reason, $r->counts['too_fast'] ?? null, $r->address, $r->port]);
        $this->assertNull($c->rule);
        $this->assertNull($r->connectSeq);
    }

    public function testSinceAndLimit(): void
    {
        $id = $this->fake->addSandbox();
        $this->fake->addEgressRecords($id, self::connect(1), self::connect(2), self::connect(3), self::connect(4), self::connect(5));
        $page = $this->client()->sandboxes->egressLog($id, since: 2, limit: 2);
        $this->assertSame('since=2&limit=2', $this->requestsTo('GET', self::LOG)[0]['query']);
        $this->assertSame([3, 4], self::seqs($page->events));
        $this->assertSame([4, true], [$page->nextSince, $page->more]);
    }

    public function testEgressEventsFollowsNextSinceToTheEnd(): void
    {
        $s = $this->client()->sandboxes;
        $id = $this->fake->addSandbox();
        $this->fake->addEgressRecords($id, self::connect(1), self::connect(2), 3, self::connect(4), self::connect(5), self::connect(6));
        $events = $s->egressEvents($id, limit: 2);
        $this->assertSame([1, 2, 4, 5, 6], self::seqs($events));
        $this->assertSame(6, $events->getReturn(), 'where to read on from later');
        $this->assertSame(['0', '2', '5'], $this->sinces());
        // the since it returned reads only what came after it
        $this->fake->addEgressRecords($id, self::connect(7, 'files.pythonhosted.org'));
        $later = [];
        foreach ($s->egressEvents($id, since: 6) as $e) {
            $later[] = $e->host;
        }
        $this->assertSame(['files.pythonhosted.org'], $later);
    }

    public function testAnEmptyPageThatSaysMoreIsFollowedOn(): void
    {
        $id = $this->fake->addSandbox();
        $this->fake->set(['egressScanMax' => 3]);
        $this->fake->addEgressRecords($id, 1, 2, 3, 4, 5, self::connect(6));
        $events = $this->client()->sandboxes->egressEvents($id);
        $this->assertSame([6], self::seqs($events));
        $this->assertSame(6, $events->getReturn());
        $this->assertSame(['0', '3'], $this->sinces());
    }

    public function testAnEmptyLogEndsAtOnce(): void
    {
        $id = $this->fake->addSandbox();
        $events = $this->client()->sandboxes->egressEvents($id, since: 4);
        $this->assertSame([], self::seqs($events));
        $this->assertSame(4, $events->getReturn());
        $this->assertCount(1, $this->requestsTo('GET', self::LOG));
    }

    /**
     * A page whose next_since does not move past its since would answer the same page again for ever: whatever redu
     * answers, one read ends the iteration, with unexpected_answer and none of that page's events.
     */
    public function testARepeatedNextSinceNeverLoops(): void
    {
        $s = $this->client()->sandboxes;
        $cases = [
            // events, and more, with next_since where it was
            [0, ['events' => [self::connect(5)], 'next_since' => 0, 'more' => true]],
            // an empty page that says more, with a next_since that went back
            [7, ['events' => [], 'next_since' => 3, 'more' => true]],
            // events on a page that says nothing more follows: they would be handed on twice
            [9, ['events' => [self::connect(9)], 'next_since' => 9, 'more' => false]],
        ];
        foreach ($cases as $i => [$since, $answer]) {
            $id = $this->fake->addSandbox();
            $path = '/\/' . $id . '\/egress\/log$/';
            $this->fake->inject(['method' => 'GET', 'path' => $path, 'times' => 10, 'respond' => ['status' => 200, 'body' => $answer]]);
            $seen = [];
            $e = $this->refusal(function () use ($s, $id, $since, &$seen): void {
                foreach ($s->egressEvents($id, since: $since) as $ev) {
                    $seen[] = $ev->seq;
                }
            });
            $this->assertSame(ReduException::UNEXPECTED_ANSWER, $e->errorCode, "case $i");
            $this->assertSame([], $seen, "case $i: no event of that page is handed on");
            $this->assertStringContainsString('did not move on', $e->getMessage());
            $this->assertSame("Read it again later from since $since.", $e->hint);
            $this->assertCount(1, $this->requestsTo('GET', $path), "case $i: read once");
        }
    }

    public function testAnEmptyPageWithNothingMoreAndTheSameSinceIsThePlainEnd(): void
    {
        $id = $this->fake->addSandbox();
        $this->fake->inject(['method' => 'GET', 'path' => self::LOG, 'times' => 10, 'respond' => ['status' => 200, 'body' => ['events' => [], 'next_since' => 12, 'more' => false]]]);
        $events = $this->client()->sandboxes->egressEvents($id, since: 12);
        $this->assertSame([], self::seqs($events));
        $this->assertSame(12, $events->getReturn());
        $this->assertCount(1, $this->requestsTo('GET', self::LOG));
    }

    public function testA202ReadIsAskedAgain(): void
    {
        $id = $this->fake->addSandbox();
        $this->fake->addEgressRecords($id, self::connect(1));
        $this->fake->set(['pending' => ['egressLog' => 2]]);
        $this->assertSame([1], self::seqs($this->client()->sandboxes->egressLog($id)->events));
        $this->assertCount(3, $this->requestsTo('GET', self::LOG));
    }

    public function testRefusals(): void
    {
        $s = $this->client()->sandboxes;
        $id = $this->fake->addSandbox();
        $e = $this->refusal(fn () => $s->egressLog('00000000-0000-4000-8000-000000000000'));
        $this->assertSame('sandbox_not_found', $e->errorCode);
        foreach ([
            static fn () => $s->egressLog($id, since: -1),
            static fn () => $s->egressLog($id, limit: -1),
            static fn () => $s->egressEvents($id, since: -1),
            static fn () => $s->egressEvents(''),
        ] as $i => $call) {
            try {
                $call();
                $this->fail("case $i was not refused");
            } catch (\InvalidArgumentException) {
            }
        }
        $this->assertCount(1, $this->fake->seen(), 'nothing more was sent');
        $e = $this->refusal(fn () => $s->egressLog($id, limit: 501));
        $this->assertSame('validation_error', $e->errorCode);
        $this->assertSame(['limit'], $e->details[0]['path'] ?? null);
        // a page of the wrong shape is unexpected_answer, never a half-read page
        $this->fake->inject(['method' => 'GET', 'path' => self::LOG, 'respond' => ['status' => 200, 'body' => ['events' => [['type' => 'connect', 'seq' => 'x']], 'next_since' => 1, 'more' => false]]]);
        $this->assertSame(ReduException::UNEXPECTED_ANSWER, $this->refusal(fn () => $s->egressLog($id))->errorCode);
    }
}
