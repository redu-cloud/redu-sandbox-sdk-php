<?php

declare(strict_types=1);

namespace Redu\Sandbox;

use Redu\Sandbox\Internal\Fields;

/** One host key of a sandbox's SSH server (SandboxSsh::$hostKeys). */
final readonly class SshHostKey
{
    public string $type;
    public string $fingerprint;
    /** The public key, as a known_hosts line carries it. */
    public string $key;

    /** @param array<string, mixed> $data the JSON object redu answered */
    public function __construct(array $data)
    {
        $f = new Fields($data);
        $this->type = $f->str('type');
        $this->fingerprint = $f->str('fingerprint');
        $this->key = $f->str('key');
    }
}
