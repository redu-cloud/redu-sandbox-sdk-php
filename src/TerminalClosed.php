<?php

declare(strict_types=1);

namespace Redu\Sandbox;

use Redu\Sandbox\Internal\Fields;

/** What DELETE /v1/sandboxes/{id}/terminal found: of the web terminal ($terminal), and of the ones through the platform. */
final readonly class TerminalClosed
{
    /** A terminal was running and is stopped. */
    public const STOPPED = 'stopped';
    /** No terminal was running, so none was stopped. */
    public const NONE = 'none';
    /**
     * The terminal could not be stopped (the sandbox is paused or not running, or the stop failed). Its public
     * name is removed, but it may run again with its old password when the sandbox runs.
     */
    public const NOT_STOPPED = 'not_stopped';

    /** The values of $platformTerminals: the close ended the terminals opened through the platform's websocket. */
    public const PLATFORM_ENDED = 'ended';
    /**
     * The close could not end them: each ends when its connection closes, after its idle timeout, or when the sandbox
     * is deleted.
     */
    public const PLATFORM_NOT_CLOSED = 'not_closed';

    public string $id;
    /** TerminalClosed::STOPPED, NONE or NOT_STOPPED. */
    public string $terminal;
    /** True only when a running terminal was stopped. */
    public bool $stopped;
    /** The public name removed, or null when it had none. */
    public ?string $dnsId;
    public string $note;
    public ?string $hint;
    /**
     * What the close did to the terminals opened through the platform (TerminalSession): PLATFORM_ENDED (how many in
     * $platformTerminalsEnded; a token handed out before no longer opens one) or PLATFORM_NOT_CLOSED. Null from an API
     * from before them.
     */
    public ?string $platformTerminals;
    public ?int $platformTerminalsEnded;
    public ?string $platformTerminalsNote;

    /** @param array<string, mixed> $data the JSON object redu answered */
    public function __construct(array $data)
    {
        $f = new Fields($data);
        $this->id = $f->str('id');
        $this->terminal = $f->requiredStr('terminal');
        $this->stopped = $f->bool('stopped');
        $id = $data['dns_id'] ?? null;
        $this->dnsId = \is_int($id) ? (string) $id : $f->optStr('dns_id');
        $this->note = $f->str('note');
        $this->hint = $f->optStr('hint');
        $this->platformTerminals = $f->optStr('platform_terminals');
        $this->platformTerminalsEnded = $f->optInt('platform_terminals_ended');
        $this->platformTerminalsNote = $f->optStr('platform_terminals_note');
    }
}
