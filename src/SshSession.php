<?php

declare(strict_types=1);

namespace Redu\Sandbox;

use Redu\Sandbox\Internal\Fields;
use Redu\Sandbox\Internal\Secret;

/**
 * ONE SSH connection to a sandbox through the platform (Sandboxes::openSsh()): a websocket session (see StreamSession)
 * that carries the bytes of an SSH connection to the sandbox's own SSH server, which still asks for one of its keys
 * (Sandboxes::addSshKey()). ssh() is a ready command for that one connection; it carries the token, so it never shows
 * in a dump of this object either.
 */
final readonly class SshSession extends StreamSession
{
    /** "root". */
    public string $user;
    /** The name its host keys are pinned under in known_hosts: the sandbox's id. */
    public string $hostKeyAlias;
    /** @var list<string> the known_hosts lines that pin its host keys */
    public array $knownHosts;
    private Secret $ssh;

    /** @param array<string, mixed> $data the JSON object redu answered */
    public function __construct(#[\SensitiveParameter] array $data)
    {
        parent::__construct($data);
        $f = new Fields($data);
        $this->user = $f->str('user');
        $this->hostKeyAlias = $f->str('host_key_alias');
        $this->knownHosts = $f->optStrings('known_hosts') ?? [];
        $this->ssh = new Secret($f->str('ssh'));
    }

    /** A ready ssh command for this one connection, within 60 seconds (it needs websocat). It carries the token. */
    public function ssh(): string
    {
        return $this->ssh->reveal();
    }

    /** @return array<string, mixed> */
    public function __debugInfo(): array
    {
        return parent::__debugInfo() + ['user' => $this->user, 'hostKeyAlias' => $this->hostKeyAlias, 'knownHosts' => $this->knownHosts, 'ssh' => '[hidden]'];
    }
}
