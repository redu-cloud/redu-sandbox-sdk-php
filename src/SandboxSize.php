<?php

declare(strict_types=1);

namespace Redu\Sandbox;

use Redu\Sandbox\Internal\Fields;

/** A sandbox's vCPUs and memory: what a resize changes. */
final readonly class SandboxSize
{
    public ?int $vcpus;
    public ?int $memoryMb;

    /** @param array<string, mixed> $data the JSON object redu answered */
    public function __construct(array $data)
    {
        $f = new Fields($data);
        $this->vcpus = $f->optInt('vcpus');
        $this->memoryMb = $f->optInt('memory_mb');
    }
}
