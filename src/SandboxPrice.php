<?php

declare(strict_types=1);

namespace Redu\Sandbox;

use Redu\Sandbox\Internal\Fields;

/** What a template's size costs, in GBP. Every amount is a float. */
final readonly class SandboxPrice
{
    public string $currency;
    /** Per vCPU-hour of busy CPU time: an idle CPU costs nothing. */
    public float $cpuPerVcpuHourBusy;
    /** Per GB-hour of memory while the sandbox runs or is paused. */
    public float $memoryPerGbHour;
    /** The disk included in the price. */
    public float $includedDiskGb;
    /** An hour running with its CPU idle: its memory only. */
    public float $idlePerHour;
    /** An hour with every vCPU busy all the time, and its memory. */
    public float $busyPerHour;
    /**
     * The storage rate, per GB-month: what a paused or suspended sandbox's memory, and a snapshot's size, cost. This
     * and the two below need the redu API version that prices storage; null before it.
     */
    public ?float $storagePerGbMonth;
    /** An hour paused or suspended: storage only, its memory at the storage rate. */
    public ?float $pausedOrSuspendedPerHour;
    /** A month (730 hours) paused or suspended: what the hour's rounding hides shows here. */
    public ?float $pausedOrSuspendedPerMonth;

    /** @param array<string, mixed> $data the JSON object redu answered */
    public function __construct(array $data)
    {
        $f = new Fields($data);
        $this->currency = $f->str('currency');
        $this->cpuPerVcpuHourBusy = $f->float('cpu_per_vcpu_hour_busy');
        $this->memoryPerGbHour = $f->float('memory_per_gb_hour');
        $this->includedDiskGb = $f->float('included_disk_gb');
        $this->idlePerHour = $f->float('idle_per_hour');
        $this->busyPerHour = $f->float('busy_per_hour');
        $this->storagePerGbMonth = $f->optFloat('storage_per_gb_month');
        $this->pausedOrSuspendedPerHour = $f->optFloat('paused_or_suspended_per_hour');
        $this->pausedOrSuspendedPerMonth = $f->optFloat('paused_or_suspended_per_month');
    }
}
