<?php

declare(strict_types=1);

namespace Redu\Sandbox\Tests;

use Redu\Sandbox\PendingRequest;
use Redu\Sandbox\ReduException;
use Redu\Sandbox\Terminal;
use Redu\Sandbox\TerminalClosed;
use Redu\Sandbox\Tests\Support\ReduTestCase;

/** The web terminal, and that its password never shows in a dump, a string or an error. */
final class TerminalTest extends ReduTestCase
{
    private string $id;

    protected function setUp(): void
    {
        parent::setUp();
        $this->id = $this->fake->addSandbox(['public' => true, 'name' => 'web']);
    }

    private function lastPassword(): string
    {
        $p = $this->fake->state()['passwords'];
        return end($p);
    }

    /** Every way PHP shows an object as text. */
    private function dumps(object $o): string
    {
        ob_start();
        var_dump($o);
        $dump = (string) ob_get_clean();
        $out = $dump . print_r($o, true) . var_export($o, true) . json_encode($o) . serialize($o);
        try {
            $out .= (string) $o;
        } catch (\Error) {
        }
        return $out;
    }

    public function testOpenTerminal(): void
    {
        $t = $this->client()->sandboxes->openTerminal($this->id);
        $this->assertSame('https://web-terminal-x2.redu.cloud', $t->url);
        $this->assertSame(Terminal::PORT, $t->port);
        $this->assertSame('redu', $t->username);
        $this->assertSame($this->lastPassword(), $t->password());
        $this->assertNotNull($t->note);
        $this->assertSame('', $this->requestsTo('POST', '/\/terminal$/')[0]['body']);
        $this->assertArrayNotHasKey('idempotency-key', $this->requestsTo('POST', '/\/terminal$/')[0]['headers']);
    }

    public function testThePasswordNeverShowsInADump(): void
    {
        $t = $this->client()->sandboxes->openTerminal($this->id);
        $pw = $this->lastPassword();
        $this->assertSame($pw, $t->password());
        $text = $this->dumps($t);
        $this->assertStringNotContainsString($pw, $text);
        $this->assertStringContainsString('[hidden]', $text);
        $this->assertStringContainsString($t->url, $text, 'a known positive: the dump does show the rest');
        $back = unserialize(serialize($t));
        $this->assertInstanceOf(Terminal::class, $back);
        $this->assertNull($back->password());
        $this->assertSame($t->url, $back->url);
    }

    public function testA202KeepsThePasswordOfThe202(): void
    {
        $this->fake->set(['pending' => ['termOpen' => 2]]);
        $t = $this->client()->sandboxes->openTerminal($this->id);
        $this->assertSame($this->lastPassword(), $t->password());
        $this->assertSame('redu', $t->username);
        $this->assertSame('https://web-terminal-x2.redu.cloud', $t->url);
        $this->assertNotNull($t->note);
    }

    public function testStartOpenTerminalHandsBackThePasswordAndTheWorkflowId(): void
    {
        $this->fake->set(['pending' => ['termOpen' => 1]]);
        $s = $this->client()->sandboxes;
        $p = $s->startOpenTerminal($this->id);
        $this->assertInstanceOf(PendingRequest::class, $p);
        $pw = $this->lastPassword();
        $this->assertSame($pw, $p->password());
        $this->assertSame('sandbox-terminal-' . $this->id, $p->workflowId);
        $this->assertStringNotContainsString($pw, $this->dumps($p));
        $st = $s->waitForRequest($p->workflowId);
        $this->assertNotNull($st->terminal);
        $this->assertNull($st->terminal->password());
    }

    public function testRefusals(): void
    {
        $s = $this->client()->sandboxes;
        $plain = $this->fake->addSandbox();
        $this->assertSame('sandbox_not_public', $this->refusal(fn () => $s->openTerminal($plain))->errorCode);
        $this->fake->set(['pending' => ['termOpen' => 3]]);
        $s->startOpenTerminal($this->id);
        $e = $this->refusal(fn () => $s->openTerminal($this->id));
        $this->assertSame('terminal_busy', $e->errorCode);
        $this->assertSame(409, $e->status);
    }

    public function testAFailureAfterThe202IsThrown(): void
    {
        $this->fake->set(['pending' => ['termOpen' => 1], 'nextTerminalFailure' => [502, 'terminal_not_started', 'The terminal did not start in the sandbox.', '']]);
        $e = $this->refusal(fn () => $this->client()->sandboxes->openTerminal($this->id));
        $this->assertSame('terminal_not_started', $e->errorCode);
        $this->assertSame('sandbox-terminal-' . $this->id, $e->workflowId);
    }

    public function testAnUnexpectedTerminalAnswerHoldsNoPassword(): void
    {
        $pw = 'secret-password-in-a-body';
        $this->fake->inject(['method' => 'POST', 'path' => '/\/terminal$/', 'respond' => ['status' => 201, 'body' => ['password' => $pw, 'username' => 'redu']]]);
        $e = $this->refusal(fn () => $this->client()->sandboxes->openTerminal($this->id));
        $this->assertSame(ReduException::UNEXPECTED_ANSWER, $e->errorCode);
        $this->assertNull($e->details);
        $this->assertStringNotContainsString($pw, $e->getMessage() . $e->summary() . print_r($e->details, true) . $e->getTraceAsString() . (string) $e);
    }

    public function testCloseTerminal(): void
    {
        $s = $this->client()->sandboxes;
        $t = $s->openTerminal($this->id);
        $c = $s->closeTerminal($this->id);
        $this->assertSame(TerminalClosed::STOPPED, $c->terminal);
        $this->assertTrue($c->stopped);
        $this->assertSame($t->dnsId, $c->dnsId);
        $this->assertSame([], $s->get($this->id)->dns);
        $c = $s->closeTerminal($this->id);
        $this->assertSame(TerminalClosed::NONE, $c->terminal);
        $this->assertNull($c->dnsId);

        $s->openTerminal($this->id);
        $this->fake->set(['pending' => ['termClose' => 1]]);
        $c = $s->closeTerminal($this->id);
        $this->assertTrue($c->stopped);
    }

    public function testClosingOnAPausedSandboxIsNotStoppedWithItsHint(): void
    {
        $s = $this->client()->sandboxes;
        $s->openTerminal($this->id);
        $s->pause($this->id);
        $c = $s->closeTerminal($this->id);
        $this->assertSame(TerminalClosed::NOT_STOPPED, $c->terminal);
        $this->assertFalse($c->stopped);
        $this->assertStringStartsWith('Close it again', (string) $c->hint);
    }
}
