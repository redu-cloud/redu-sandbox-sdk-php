<?php

declare(strict_types=1);

namespace Redu\Sandbox;

/**
 * The sizes a resize of one sandbox may ask (Sandbox::$resizeRange), as the sandbox service reports them: vCPUs from
 * $minVcpus to $maxVcpus, memory from $minMemoryMb to $maxMemoryMb in steps of $memoryStepMb from $minMemoryMb. Set by
 * the size it was created at, and fixed while it lives.
 */
final readonly class SandboxResizeRange
{
    public function __construct(
        public int $minVcpus,
        public int $maxVcpus,
        public int $minMemoryMb,
        public int $maxMemoryMb,
        public int $memoryStepMb,
    ) {
    }

    /**
     * The range redu answered, or null unless every field is a whole number (redu sends it whole, or not at all).
     *
     * @param array<string, mixed> $data
     */
    public static function fromJson(array $data): ?self
    {
        $v = [];
        foreach (['min_vcpus', 'max_vcpus', 'min_memory_mb', 'max_memory_mb', 'memory_step_mb'] as $k) {
            if (!\is_int($data[$k] ?? null) || $data[$k] < 1) {
                return null;
            }
            $v[] = $data[$k];
        }
        return new self(...$v);
    }

    /** Whether a resize to $vcpus and $memoryMb (either null: not asked) is inside this range. */
    public function allows(?int $vcpus = null, ?int $memoryMb = null): bool
    {
        $okV = $vcpus === null || ($vcpus >= $this->minVcpus && $vcpus <= $this->maxVcpus);
        $okM = $memoryMb === null || ($memoryMb >= $this->minMemoryMb && $memoryMb <= $this->maxMemoryMb
            && ($memoryMb - $this->minMemoryMb) % $this->memoryStepMb === 0);
        return $okV && $okM;
    }
}
