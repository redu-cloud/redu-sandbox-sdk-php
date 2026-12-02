<?php

declare(strict_types=1);

namespace Redu\Sandbox;

use Redu\Sandbox\Internal\Fields;
use Redu\Sandbox\Internal\Secret;

/**
 * The 202 of a request with no answer within redu's wait (about 40 s). Its $workflowId is read with
 * Sandboxes::getRequest() or Sandboxes::waitForRequest().
 *
 * On a web terminal's open (Sandboxes::startOpenTerminal()) it also carries $kind "web", $username, password() and
 * $note: the password is answered once, here, and never again. It never shows in a dump of this object. The 202 of a
 * session through the platform (a TerminalSession, an SshSession) carries no token: redu keeps none for later, so its
 * $workflowId is not read at /requests: open it again.
 */
final readonly class PendingRequest
{
    public string $status;
    public string $workflowId;
    public string $message;
    /** On a terminal's open: "web" for the web terminal's 202 (with its password); null otherwise. */
    public ?string $kind;
    public ?string $username;
    public ?string $note;
    private ?Secret $password;

    /** @param array<string, mixed> $data the JSON object redu answered */
    public function __construct(#[\SensitiveParameter] array $data)
    {
        $f = new Fields($data);
        $this->status = $f->str('status');
        $this->workflowId = $f->requiredStr('workflow_id');
        $this->message = $f->str('message');
        $this->kind = $f->optStr('kind');
        $this->username = $f->optStr('username');
        $this->note = $f->optStr('note');
        $password = $f->optStr('password');
        $this->password = $password === null || $password === '' ? null : new Secret($password);
    }

    /** The terminal's password, on a terminal's open only; null otherwise. */
    public function password(): ?string
    {
        return $this->password?->reveal();
    }

    /** @return array<string, mixed> */
    public function __debugInfo(): array
    {
        return [
            'status' => $this->status, 'workflowId' => $this->workflowId, 'message' => $this->message, 'kind' => $this->kind,
            'username' => $this->username, 'note' => $this->note, 'password' => $this->password === null ? null : '[hidden]',
        ];
    }

    /** @return array<string, mixed> serialized without the password */
    public function __serialize(): array
    {
        return [
            'status' => $this->status, 'workflow_id' => $this->workflowId, 'message' => $this->message, 'kind' => $this->kind,
            'username' => $this->username, 'note' => $this->note,
        ];
    }

    /** @param array<string, mixed> $data */
    public function __unserialize(array $data): void
    {
        $this->status = (string) ($data['status'] ?? '');
        $this->workflowId = (string) ($data['workflow_id'] ?? '');
        $this->message = (string) ($data['message'] ?? '');
        $this->kind = $data['kind'] ?? null;
        $this->username = $data['username'] ?? null;
        $this->note = $data['note'] ?? null;
        $this->password = null;
    }
}
