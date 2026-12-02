<?php

declare(strict_types=1);

namespace Redu\Sandbox\Tests;

use Redu\Sandbox\AuditChain;
use Redu\Sandbox\AuditChainException;
use Redu\Sandbox\AuditEvent;
use Redu\Sandbox\AuditLogPage;
use Redu\Sandbox\Internal\AuditJson;
use Redu\Sandbox\ReduException;
use Redu\Sandbox\Tests\Support\ReduTestCase;

/**
 * The sandbox's own audit log: its records passed on as they were written, the pages followed to the end, and the
 * hash chain checked as Python's json module writes what it hashes (tests/fixtures/audit-chain.json).
 */
final class AuditLogTest extends ReduTestCase
{
    private const LOG = '/\/audit$/';

    /** @return array<string, mixed> */
    private static function fixture(): array
    {
        return json_decode((string) file_get_contents(__DIR__ . '/fixtures/audit-chain.json'), true, 512, JSON_THROW_ON_ERROR);
    }

    /** The service's records 1 to 15 (13 withheld, as redu answers it) and a forged guest record after them. */
    private function addLog(string $id): void
    {
        $f = self::fixture();
        $records = $f['records'];
        $records[12] = $f['withheld_13'];
        $records[] = $f['forged'];
        $this->fake->addAuditRecords($id, ...$records);
    }

    /** @return list<AuditEvent> the service's whole records, 13 left out */
    private static function whole(): array
    {
        $out = [];
        foreach (self::fixture()['records'] as $i => $t) {
            if ($i !== 12) {
                $out[] = new AuditEvent($t);
            }
        }
        return $out;
    }

    /** @param callable(): mixed $fn */
    private function broken(callable $fn): AuditChainException
    {
        try {
            $fn();
        } catch (AuditChainException $e) {
            return $e;
        }
        $this->fail('expected an AuditChainException');
    }

    public function testAPagePassesEachRecordOnAsItWasWritten(): void
    {
        $id = $this->fake->addSandbox();
        $this->addLog($id);
        $f = self::fixture();
        $page = $this->client()->sandboxes->auditLog($id);
        $this->assertInstanceOf(AuditLogPage::class, $page);
        $this->assertSame([16, false], [$page->nextSince, $page->more]);
        $this->assertSame(range(1, 16), array_map(static fn (AuditEvent $e): int => $e->seq, $page->events));
        $first = $page->events[0];
        $this->assertSame($f['records'][0], $first->text);
        $this->assertSame(['seq', 't_ns', 'mono_ns', 'sandbox_id', 'source', 'kind', 'trust', 'data', 'prev', 'h'], array_keys($first->record));
        $this->assertSame([1794026871643201794, 'shim.start', 'engine', 'host'], [$first->tNs, $first->kind, $first->source, $first->trust]);
        $this->assertSame(AuditChain::GENESIS, $first->prev);
        $this->assertFalse($first->isWithheld());
        // numbers stay as written: past 2**53 exact, and a float a float
        $this->assertSame([9007199254740993, 1234.0], [$page->events[8]->data['bytes_down'], $page->events[8]->data['duration_ms']]);
        $w = $page->events[12];
        $this->assertTrue($w->isWithheld());
        $this->assertSame(['not_json', 395, 'x.forged', 'guest', $f['withheld_13']['at']], [$w->withheld, $w->bytes, $w->kind, $w->trust, $w->at]);
        $this->assertSame([$f['withheld_13']['prev'], $f['withheld_13']['h']], [$w->prev, $w->h]);
        // a lone surrogate a program in the sandbox wrote is read, not refused
        $this->assertSame($f['forged'], $page->events[15]->text);
        $this->assertSame("\xED\xA0\x80 \xED\xBF\xBF", $page->events[15]->data['argv'][1]);
        // a dump shows no record's text or data
        $this->assertStringNotContainsString('argv', print_r($page->events[5], true));
    }

    public function testTheChainOfTheWholeLogHolds(): void
    {
        $id = $this->fake->addSandbox();
        $this->addLog($id);
        $s = $this->client()->sandboxes;
        $chain = new AuditChain();
        $events = $s->auditEvents($id, limit: 4);
        foreach ($events as $e) {
            $chain->add($e);
        }
        $this->assertSame([16, 15, 1, 16], [$chain->seq(), $chain->checked(), $chain->withheld(), $events->getReturn()]);
        // json_decode() refuses the forged record's lone surrogates: its h is read from its text
        preg_match('/"h": "([0-9a-f]{64})"\}$/D', self::fixture()['forged'], $m);
        $this->assertSame($m[1], $chain->h());
        $sinces = array_map(static function (array $r): string {
            parse_str($r['query'], $q);
            return (string) ($q['since'] ?? '0');
        }, $this->requestsTo('GET', self::LOG));
        $this->assertSame(['0', '4', '8', '12'], $sinces);
        // verify, and a check that goes on from a record already checked
        $page = $s->auditLog($id)->events;
        $this->assertSame(15, AuditChain::verify($page)->checked());
        $tail = AuditChain::verify(\array_slice($page, 10), 10, (string) $page[9]->h);
        $this->assertSame([16, 5, 1], [$tail->seq(), $tail->checked(), $tail->withheld()]);
    }

    public function testEveryBreakIsFoundAtItsRecord(): void
    {
        $events = self::whole();
        $records = self::fixture()['records'];
        // a changed record: its own h no longer covers it
        $changed = $events;
        $changed[6] = new AuditEvent(str_replace('"exit_code": 0', '"exit_code": 1', $records[6]));
        $e = $this->broken(fn () => AuditChain::verify($changed));
        $this->assertSame([7, AuditChainException::HASH], [$e->seq, $e->reason]);
        // a removed record: the seq after it does not follow
        $e = $this->broken(fn () => AuditChain::verify([...\array_slice($events, 0, 4), ...\array_slice($events, 5)]));
        $this->assertSame([6, AuditChainException::SEQ], [$e->seq, $e->reason]);
        // the withheld record left out: 14 does not follow 12
        $e = $this->broken(fn () => AuditChain::verify($events));
        $this->assertSame([14, AuditChainException::SEQ], [$e->seq, $e->reason]);
        // a record put in from another chain: its prev is not the h before it
        $other = new AuditEvent((string) preg_replace('/"prev": "[0-9a-f]{64}"/', '"prev": "' . str_repeat('1', 64) . '"', $records[3]));
        $e = $this->broken(fn () => AuditChain::verify([...\array_slice($events, 0, 3), $other]));
        $this->assertSame([4, AuditChainException::PREV], [$e->seq, $e->reason]);
        // a log that does not start at seq 1
        $e = $this->broken(fn () => AuditChain::verify(\array_slice($events, 1)));
        $this->assertSame([2, AuditChainException::SEQ], [$e->seq, $e->reason]);
        // nothing changes at a break: the chain goes on from the last record that held
        $chain = new AuditChain();
        foreach (\array_slice($events, 0, 3) as $ev) {
            $chain->add($ev);
        }
        $this->broken(fn () => $chain->add($events[4]));
        $this->assertSame([3, 3], [$chain->seq(), $chain->checked()]);
        $this->assertSame(4, $chain->add($events[3])->seq());
    }

    public function testAPageReadWithKindChecksEachRecordAlone(): void
    {
        $id = $this->fake->addSandbox();
        $this->addLog($id);
        $s = $this->client()->sandboxes;
        $page = $s->auditLog($id, kind: ['exec', 'file']);
        $r = $this->requestsTo('GET', self::LOG);
        parse_str(end($r)['query'], $q);
        $this->assertSame('exec,file', $q['kind']);
        $this->assertSame(['exec.request', 'exec.result', 'file.write', 'file.read'], array_map(static fn (AuditEvent $e): ?string => $e->kind, $page->events));
        $this->assertSame(4, AuditChain::verifyEach($page->events));
        $this->broken(fn () => AuditChain::verify($page->events));
        $this->assertSame(['vm.paused', 'vm.paused'], array_map(static fn (AuditEvent $e): ?string => $e->kind, $s->auditLog($id, kind: 'vm.paused')->events));
        $e = $this->refusal(fn () => $s->auditLog($id, kind: 'Exec'));
        $this->assertSame(['kind'], $e->details[0]['path']);
        try {
            $s->auditLog($id, kind: [5]);
            $this->fail('a kind that is not a string is refused');
        } catch (\InvalidArgumentException) {
            $this->assertTrue(true);
        }
    }

    public function testTheHashIsPythonsForEveryVector(): void
    {
        $f = self::fixture();
        foreach ($f['vectors'] as $v) {
            $this->assertSame($v['canonical'], AuditChain::canonical($v['text']));
            $this->assertSame($v['h'], AuditChain::digest($v['text']));
        }
        // a known positive: the vectors hold a float written with an exponent
        $this->assertNotEmpty(array_filter($f['vectors'], static fn (array $v): bool => str_contains($v['canonical'], '1e+22')));
        foreach ($f['not_json'] as $t) {
            try {
                AuditChain::canonical($t);
                $this->fail("not a JSON object, read: $t");
            } catch (\UnexpectedValueException) {
                $this->assertTrue(true);
            }
        }
    }

    public function testFloatsAsPythonWritesThem(): void
    {
        foreach ([[0.1, '0.1'], [12.0, '12.0'], [1e16, '1e+16'], [1e15, '1000000000000000.0'], [0.0001, '0.0001'],
            [0.00001, '1e-05'], [-2.5e-07, '-2.5e-07'], [5e-324, '5e-324'], [-0.0, '-0.0'], [1.7976931348623157e308, '1.7976931348623157e+308'],
            [123456789.0, '123456789.0'], [INF, 'Infinity'], [2.0 ** -1022, '2.2250738585072014e-308'], [9.999999999999999e22, '1e+23']] as [$f, $want]) {
            $this->assertSame($want, AuditJson::pythonFloat($f));
        }
    }

    public function testThePagesNeverLoop(): void
    {
        $id = $this->fake->addSandbox();
        $stuck = '{"events":[' . self::fixture()['records'][0] . '],"next_since":0,"more":true}';
        $this->fake->inject(['method' => 'GET', 'path' => '/\/' . $id . '\/audit$/', 'times' => 10, 'respond' => ['status' => 200, 'body' => $stuck]]);
        $e = $this->refusal(function () use ($id): void {
            foreach ($this->client()->sandboxes->auditEvents($id) as $ev) {
                $this->fail('no event of that page is handed on');
            }
        });
        $this->assertStringContainsString('did not move on', $e->getMessage());
        $this->assertCount(1, $this->requestsTo('GET', self::LOG));
        // an empty log ends at once, with the since it was read from
        $other = $this->fake->addSandbox();
        $events = $this->client()->sandboxes->auditEvents($other, since: 7);
        $this->assertSame([], iterator_to_array($events));
        $this->assertSame(7, $events->getReturn());
    }

    public function testABusyReadIsAskedAgain(): void
    {
        $id = $this->fake->addSandbox();
        $this->addLog($id);
        $this->fake->set(['pending' => ['auditLog' => 1]]);
        $busy = ['status' => 429, 'headers' => ['Retry-After' => '0'], 'body' => ['error' => ['code' => 'too_many_log_reads', 'message' => 'Too many sandbox logs are being read at once.']]];
        $this->fake->inject(['method' => 'GET', 'path' => self::LOG, 'respond' => $busy]);
        $this->assertCount(16, $this->client()->sandboxes->auditLog($id)->events);
        $this->assertCount(3, $this->requestsTo('GET', self::LOG));
        // past its tries, thrown with its Retry-After
        $this->fake->inject(['method' => 'GET', 'path' => self::LOG, 'times' => 3, 'respond' => $busy]);
        $e = $this->refusal(fn () => $this->client()->sandboxes->auditLog($id));
        $this->assertSame([ReduException::TOO_MANY_LOG_READS, 0.0], [$e->errorCode, $e->retryAfter]);
    }

    public function testRefusals(): void
    {
        $s = $this->client()->sandboxes;
        $id = $this->fake->addSandbox();
        $this->fake->inject(['method' => 'GET', 'path' => self::LOG, 'respond' => ['status' => 502, 'body' => ['error' => [
            'code' => 'event_log_unreadable', 'message' => "The sandbox's log cannot be read past this point."]]]]);
        $e = $this->refusal(fn () => $s->auditLog($id, since: 3));
        $this->assertSame(ReduException::EVENT_LOG_UNREADABLE, $e->errorCode);
        $this->assertCount(1, $this->requestsTo('GET', self::LOG));
        $this->assertSame('sandbox_not_found', $this->refusal(fn () => $s->auditLog('00000000-0000-4000-8000-000000000000'))->errorCode);
        $this->fake->inject(['method' => 'GET', 'path' => self::LOG, 'respond' => ['status' => 200, 'body' => ['events' => [1], 'next_since' => 1, 'more' => false]]]);
        $this->assertSame(ReduException::UNEXPECTED_ANSWER, $this->refusal(fn () => $s->auditLog($id))->errorCode);
        $this->fake->inject(['method' => 'GET', 'path' => self::LOG, 'respond' => ['status' => 200, 'body' => '{"events": [']]);
        $this->assertSame(ReduException::UNEXPECTED_ANSWER, $this->refusal(fn () => $s->auditLog($id))->errorCode);
        try {
            $s->auditLog($id, since: -1);
            $this->fail('a negative since is refused');
        } catch (\InvalidArgumentException) {
            $this->assertTrue(true);
        }
    }
}
