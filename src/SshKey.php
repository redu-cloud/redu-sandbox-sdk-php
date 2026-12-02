<?php

declare(strict_types=1);

namespace Redu\Sandbox;

use Redu\Sandbox\Internal\Fields;

/** One authorized key of a sandbox (public data, SandboxSsh::$keys). */
final readonly class SshKey
{
    /** Its type, such as ssh-ed25519. */
    public string $type;
    /** Its SHA256 fingerprint, as ssh-keygen -lf prints it: Sandboxes::removeSshKey() takes it. */
    public string $fingerprint;
    public string $comment;

    /** @param array<string, mixed> $data the JSON object redu answered */
    public function __construct(array $data)
    {
        $f = new Fields($data);
        $this->type = $f->str('type');
        $this->fingerprint = $f->requiredStr('fingerprint');
        $this->comment = $f->str('comment');
    }
}
