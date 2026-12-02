<?php

declare(strict_types=1);

namespace Redu\Sandbox;

use Redu\Sandbox\Internal\Fields;

/**
 * A sandbox's SSH (GET /v1/sandboxes/{id}/ssh, and every change of its keys): whether its SSH server runs, its
 * authorized keys, its host keys with the known_hosts lines that pin them, and how to connect.
 */
final readonly class SandboxSsh
{
    /** The values of $server. */
    public const RUNNING = 'running';
    public const STOPPED = 'stopped';

    public string $id;
    /** RUNNING or STOPPED. */
    public string $server;
    /** @var list<SshKey> */
    public array $keys;
    /** @var list<SshHostKey> */
    public array $hostKeys;
    /** @var list<string> the lines for ~/.ssh/known_hosts, naming the sandbox's id */
    public array $knownHosts;
    public SshConnect $connect;

    /** @param array<string, mixed> $data the JSON object redu answered */
    public function __construct(array $data)
    {
        $f = new Fields($data);
        $this->id = $f->requiredStr('id');
        $this->server = $f->str('server');
        $this->keys = array_map(static fn (array $k): SshKey => new SshKey($k), $f->objects('keys'));
        $this->hostKeys = array_map(static fn (array $k): SshHostKey => new SshHostKey($k), $f->objects('host_keys'));
        $this->knownHosts = $f->optStrings('known_hosts') ?? [];
        $this->connect = new SshConnect($f->optObject('connect') ?? []);
    }
}
