<?php

declare(strict_types=1);

namespace Redu\Sandbox\Tests;

use Redu\Sandbox\Command;
use Redu\Sandbox\CommandOutput;
use Redu\Sandbox\Ran;
use Redu\Sandbox\ReduException;
use Redu\Sandbox\Tests\Support\ReduTestCase;

/** Background commands: start (with exec's key rules), list, read, follow, wait and stop. */
final class CommandsTest extends ReduTestCase
{
    private string $id;

    protected function setUp(): void
    {
        parent::setUp();
        $this->id = $this->fake->addSandbox();
    }

    /** @param list<array<string, mixed>> ...$scripts the steps of the next commands, one applied per read */
    private function scripts(array ...$scripts): void
    {
        $this->fake->set(['commandScripts' => $scripts]);
    }

    private const ONE = '/\/commands\/[0-9a-f-]{36}$/';

    public function testStartCommand(): void
    {
        $c = $this->client()->sandboxes->startCommand($this->id, 'npm run build', cwd: '/root/app', timeoutMs: 60000);
        $this->assertSame(Command::RUNNING, $c->status);
        $this->assertTrue($c->isRunning());
        $this->assertSame('npm run build', $c->cmdline);
        $this->assertSame(1, $c->attempts);
        $r = $this->requestsTo('POST', self::COMMANDS)[0];
        $this->assertSame($c->idempotencyKey, $r['headers']['idempotency-key']);
        $this->assertSame(['command' => 'npm run build', 'cwd' => '/root/app', 'timeout_ms' => 60000], json_decode($r['body'], true));
    }

    public function testALostStartIsSentAgainWithTheSameKeyAndStartsOnce(): void
    {
        $this->fake->inject(['method' => 'POST', 'path' => self::COMMANDS, 'after' => true, 'respond' => self::proxyPage(502)]);
        $c = $this->client()->sandboxes->startCommand($this->id, ['sleep', '5']);
        $this->assertSame(2, $c->attempts);
        $keys = array_map(static fn ($r) => $r['headers']['idempotency-key'], $this->requestsTo('POST', self::COMMANDS));
        $this->assertCount(1, array_unique($keys));
        $this->assertSame(1, $this->fake->state()['commandsStarted']);
        $this->assertCount(1, $this->client()->sandboxes->listCommands($this->id));

        $this->fake->set(['startPlans' => [[['pending' => true], []]]]);
        $c = $this->client()->sandboxes->startCommand($this->id, 'sleep 6');
        $this->assertSame(2, $c->attempts);
        $this->assertSame(2, $this->fake->state()['commandsStarted']);
    }

    public function testBusyAndNotStarted(): void
    {
        $this->fake->set(['startPlans' => [[['answer' => 'busy']], [[]]]]);
        $c = $this->client()->sandboxes->startCommand($this->id, 'make');
        $this->assertSame(2, $c->attempts, 'its own key: once more under a new key');

        $this->fake->set(['startPlans' => [[['answer' => 'not_started']]]]);
        $e = $this->refusal(fn () => $this->client()->sandboxes->startCommand($this->id, 'make', idempotencyKey: 'cmd-1'));
        $this->assertSame('exec_not_started', $e->errorCode);
        $this->assertSame(Ran::No, $e->ran);
        $this->assertSame('cmd-1', $e->idempotencyKey);
    }

    public function testSixteenRunningIsSandboxBusy(): void
    {
        $s = $this->client()->sandboxes;
        for ($i = 0; $i < 16; $i++) {
            $s->startCommand($this->id, "sleep $i");
        }
        $e = $this->refusal(fn () => $s->startCommand($this->id, 'sleep 99', idempotencyKey: 'seventeen'));
        $this->assertSame('sandbox_busy', $e->errorCode);
        $this->assertSame(Ran::No, $e->ran);
    }

    public function testGetCommandReadsFromTheOffsets(): void
    {
        $this->scripts([['stdout' => "one\n"], ['stdout' => "two\n", 'stderr' => 'warn'], ['exit' => 3]]);
        $s = $this->client()->sandboxes;
        $c = $s->startCommand($this->id, 'job');
        $o = $s->getCommand($this->id, $c->id);
        $this->assertSame("one\n", $o->stdout);
        $this->assertSame(4, $o->stdoutNext);
        $this->assertSame(4242, $o->command->pid);
        $o = $s->getCommand($this->id, $c->id, stdoutOffset: $o->stdoutNext, stderrOffset: $o->stderrNext, waitMs: 1500);
        $this->assertSame("two\n", $o->stdout);
        $this->assertSame('warn', $o->stderr);
        $this->assertSame(4, $o->stdoutOffset);
        $q = $this->requestsTo('GET', self::ONE)[1]['query'];
        $this->assertSame('stdout_offset=4&wait_ms=1500', $q);
        $o = $s->getCommand($this->id, $c->id, 8, 4);
        $this->assertSame(Command::EXITED, $o->command->status);
        $this->assertSame(3, $o->command->exitCode);
        $this->assertSame(1234.5, $o->command->durationMs);
        $this->assertSame('', $this->requestsTo('GET', self::ONE)[0]['query']);
    }

    public function testListCommandsAndNotFound(): void
    {
        $s = $this->client()->sandboxes;
        $a = $s->startCommand($this->id, 'a');
        $s->startCommand($this->id, 'b');
        $list = $s->listCommands($this->id);
        $this->assertSame([$a->id], [$list[0]->id]);
        $this->assertCount(2, $list);
        $e = $this->refusal(fn () => $s->getCommand($this->id, '0f7d1a40-0000-4000-8000-00000000dead'));
        $this->assertSame('command_not_found', $e->errorCode);
    }

    public function testStopCommand(): void
    {
        $this->scripts([['stdout' => 'x']]);
        $s = $this->client()->sandboxes;
        $c = $s->startCommand($this->id, 'server');
        $stopped = $s->stopCommand($this->id, $c->id);
        $this->assertSame(15, $stopped->signal);
        $this->assertSame(Command::EXITED, $stopped->status);
        $this->assertStringEndsWith('?signal=TERM', $this->requestsTo('DELETE', '/commands/')[0]['path'] . '?' . $this->requestsTo('DELETE', '/commands/')[0]['query']);
        $c2 = $s->startCommand($this->id, 'server2');
        $this->assertSame(9, $s->stopCommand($this->id, $c2->id, 'KILL')->signal);
        $this->expectException(\InvalidArgumentException::class);
        $s->stopCommand($this->id, $c2->id, 'STOP');
    }

    public function testFollowCommandHandsEachOutputAndTheEnd(): void
    {
        $this->scripts([['stdout' => "a\n"], [], ['stdout' => "b\n"], ['exit' => 0]]);
        $s = $this->client()->sandboxes;
        $c = $s->startCommand($this->id, 'job');
        $got = [];
        $end = $s->followCommand($this->id, $c->id, static function (CommandOutput $o) use (&$got): void {
            $got[] = $o->stdout;
        });
        $this->assertSame(["a\n", "b\n", ''], $got);
        $this->assertSame(0, $end->exitCode);
        foreach ($this->requestsTo('GET', self::ONE) as $r) {
            $this->assertStringContainsString('wait_ms=20000', $r['query']);
        }
    }

    public function testAFollowWaitLongerThanTheApiTakesIsSentAs20000(): void
    {
        $this->scripts([['exit' => 0]]);
        $s = $this->client()->sandboxes;
        $c = $s->startCommand($this->id, 'job');
        $s->followCommand($this->id, $c->id, static function (CommandOutput $o): void {
        }, waitMs: 30000);
        $reads = $this->requestsTo('GET', self::ONE);
        $this->assertNotEmpty($reads);
        foreach ($reads as $r) {
            $this->assertStringContainsString('wait_ms=20000', $r['query']);
        }
    }

    public function testWaitForCommandReadsOnWhileThereIsMore(): void
    {
        $this->fake->set(['maxOutputBytes' => 3]);
        $this->scripts([['stdout' => 'abcdefgh', 'exit' => 0]]);
        $s = $this->client()->sandboxes;
        $c = $s->startCommand($this->id, 'job');
        $end = $s->waitForCommand($this->id, $c->id);
        $this->assertSame('abcdefgh', $end->stdout);
        $this->assertCount(3, $this->requestsTo('GET', self::ONE));
    }

    public function testWaitForCommandCountsLostOutput(): void
    {
        $this->fake->set(['keepBytes' => 4]);
        $this->scripts([['stdout' => 'abcdefgh', 'exit' => 0]]);
        $s = $this->client()->sandboxes;
        $c = $s->startCommand($this->id, 'job');
        $end = $s->waitForCommand($this->id, $c->id);
        $this->assertSame('efgh', $end->stdout);
        $this->assertSame(4, $end->stdoutLost);
    }

    public function testALostCommand(): void
    {
        $this->scripts([['stdout' => 'half', 'lost' => 'The connection to the sandbox ended.']]);
        $s = $this->client()->sandboxes;
        $c = $s->startCommand($this->id, 'job');
        $end = $s->waitForCommand($this->id, $c->id);
        $this->assertSame(Command::LOST, $end->command->status);
        $this->assertSame('The connection to the sandbox ended.', $end->command->error);
        $this->assertNull($end->command->exitCode);
    }

    public function testAFollowTimeoutIsWaitTimeoutWithTheOffsetsAndEachReadWaitsOnlyTheTimeLeft(): void
    {
        $this->scripts(array_fill(0, 200, ['stdout' => '.']));
        $s = $this->client()->sandboxes;
        $c = $s->startCommand($this->id, 'forever');
        $e = $this->refusal(fn () => $s->followCommand($this->id, $c->id, static function (): void {
            usleep(20_000);
        }, waitMs: 5000, timeout: 0.15));
        $this->assertSame(ReduException::WAIT_TIMEOUT, $e->errorCode);
        $this->assertGreaterThan(0, $e->details['stdout_offset'] ?? 0);
        $this->assertStringContainsString('stdoutOffset ' . $e->details['stdout_offset'], (string) $e->hint);
        $waits = [];
        foreach ($this->requestsTo('GET', self::ONE) as $r) {
            parse_str($r['query'], $q);
            $waits[] = (int) ($q['wait_ms'] ?? 0);
        }
        $this->assertNotEmpty($waits);
        foreach ($waits as $w) {
            $this->assertLessThanOrEqual(150, $w, 'no read waits longer than the follow has left');
        }
        $this->assertLessThan(150, end($waits));
    }

    public function testABusyReadIsReadAgainAndTheFollowGoesOn(): void
    {
        $s = $this->client()->sandboxes;
        $c = $s->startCommand($this->id, 'job');
        $this->fake->inject(['method' => 'GET', 'path' => self::ONE, 'times' => 2, 'respond' => ['status' => 429,
            'body' => ['error' => ['code' => 'sandbox_busy', 'message' => 'Too many commands are running in your sandboxes at once.']]]]);
        $end = $s->waitForCommand($this->id, $c->id);
        $this->assertSame("ran: job\n", $end->stdout);

        $c = $s->startCommand($this->id, 'job2');
        $this->fake->inject(['method' => 'GET', 'path' => self::ONE, 'times' => 3, 'respond' => ['status' => 429,
            'body' => ['error' => ['code' => 'sandbox_busy', 'message' => 'Too many commands are running in your sandboxes at once.']]]]);
        $e = $this->refusal(fn () => $s->getCommand($this->id, $c->id));
        $this->assertSame('sandbox_busy', $e->errorCode);
    }

    public function testAReadThatGetsNoAnswerIsReadAgain(): void
    {
        $s = $this->client()->sandboxes;
        $c = $s->startCommand($this->id, 'job');
        $this->fake->inject(['method' => 'GET', 'path' => self::ONE, 'times' => 1, 'respond' => self::proxyPage(502)]);
        $this->assertSame("ran: job\n", $s->getCommand($this->id, $c->id)->stdout);
    }

    public function testAPausedSandboxRefusesAStartAndASuspendedOneIsResumedByIt(): void
    {
        $s = $this->client()->sandboxes;
        $s->pause($this->id);
        $e = $this->refusal(fn () => $s->startCommand($this->id, 'job'));
        $this->assertSame('sandbox_not_running', $e->errorCode);
        $this->assertSame(Ran::No, $e->ran);
        $s->resume($this->id);
        $s->suspend($this->id);
        $s->startCommand($this->id, 'job');
        $this->assertSame('running', $s->get($this->id)->status);
    }
}
