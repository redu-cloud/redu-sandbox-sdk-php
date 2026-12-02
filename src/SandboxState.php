<?php

declare(strict_types=1);

namespace Redu\Sandbox;

use Redu\Sandbox\Internal\Fields;

/**
 * The answer of a pause, a suspend or a resume.
 *
 * "paused": its CPUs stop and it keeps its memory (billed for that memory, never for CPU; it runs no commands).
 * "suspended": its memory and disk are saved and its memory freed (no memory charge; its next command or a
 * resume brings it back). "running": it runs again. Paused or suspended, it is still deleted at $expiresAt (null: no
 * end) and still counts against the account's limits.
 */
final readonly class SandboxState
{
    public string $id;
    /** "pause", "suspend" or "resume". */
    public string $action;
    /** "running", "paused" or "suspended". */
    public string $status;
    /** True when it was in that state already: nothing changed. */
    public bool $already;
    /** "disk" for a resume of a suspended sandbox, else null. */
    public ?string $from;
    public ?string $expiresAt;

    /** @param array<string, mixed> $data the JSON object redu answered */
    public function __construct(array $data)
    {
        $f = new Fields($data);
        $this->id = $f->str('id');
        $this->action = $f->requiredStr('action');
        $this->status = $f->requiredStr('status');
        $this->already = $f->bool('already');
        $from = $f->optStr('from');
        $this->from = $from === '' ? null : $from;
        $this->expiresAt = $f->optStr('expires_at');
    }
}
