<?php

declare(strict_types=1);

namespace Redu\Sandbox;

use Redu\Sandbox\Internal\Fields;

/** Sandboxes, vCPUs, memory and disk: an account's limits, what counts against them, or what is left (SandboxLimits). */
final readonly class SandboxCounts
{
    public int $sandboxes;
    public int $vcpus;
    public int $memoryMb;
    public int $diskGb;

    /** @param array<string, mixed> $data the JSON object redu answered */
    public function __construct(array $data)
    {
        $f = new Fields($data);
        $this->sandboxes = $f->int('sandboxes');
        $this->vcpus = $f->int('vcpus');
        $this->memoryMb = $f->int('memory_mb');
        $this->diskGb = $f->int('disk_gb');
    }
}
