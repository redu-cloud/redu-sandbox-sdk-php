<?php

declare(strict_types=1);

namespace Redu\Sandbox;

use Redu\Sandbox\Internal\Fields;

/** How to connect to a sandbox over SSH through the platform (SandboxSsh::$connect). */
final readonly class SshConnect
{
    /** "root". */
    public string $user;
    /** The name its host keys are pinned under in known_hosts: the sandbox's id. */
    public string $hostKeyAlias;
    /** The ssh command, with $sshConfig's block in ~/.ssh/config. */
    public string $ssh;
    /** An ssh_config block whose ProxyCommand opens a new session for each connection. */
    public string $sshConfig;
    public string $note;

    /** @param array<string, mixed> $data the JSON object redu answered */
    public function __construct(array $data)
    {
        $f = new Fields($data);
        $this->user = $f->str('user');
        $this->hostKeyAlias = $f->str('host_key_alias');
        $this->ssh = $f->str('ssh');
        $this->sshConfig = $f->str('ssh_config');
        $this->note = $f->str('note');
    }
}
