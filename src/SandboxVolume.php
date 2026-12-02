<?php

declare(strict_types=1);

namespace Redu\Sandbox;

use Redu\Sandbox\Internal\Fields;

/** A volume attached to a sandbox, as every read of it shows it (Sandbox::$volumes). */
final readonly class SandboxVolume
{
    public string $volumeId;
    /** Where it is mounted in the sandbox; null when the sandbox service does not say. */
    public ?string $mountPath;
    /** "attaching", "attached", "detaching" or "error". */
    public string $status;

    /** @param array<string, mixed> $data the JSON object redu answered */
    public function __construct(array $data)
    {
        $f = new Fields($data);
        $this->volumeId = $f->str('volume_id');
        $this->mountPath = $f->optStr('mount_path');
        $this->status = $f->str('status');
    }
}
