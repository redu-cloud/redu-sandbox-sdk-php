<?php

declare(strict_types=1);

namespace Redu\Sandbox;

use Redu\Sandbox\Internal\Fields;

/**
 * The account's free sandbox this calendar month, as GET /v1/sandboxes/limits shows it (SandboxLimits::$freeSandbox):
 * one sandbox of 1 vCPU and 1 GB of memory from a template, never
 * charged, one at a time, with 50 hours a calendar month (UTC) of running and paused time. It never has no end, and it
 * lives at most 30 days after its create. It is created through the redu MCP only (Sandboxes::create(free: true) from
 * this client is refused with 403 free_sandbox_mcp_only); once made it is used as any sandbox.
 *
 * Each field is null when redu does not say it.
 */
final readonly class FreeSandbox
{
    /** Whether the account can have its free sandbox now; when false, $reason says why. */
    public ?bool $available;
    /** Why it cannot, in redu's words, or null. */
    public ?FreeSandboxReason $reason;
    /** Its size: 1 vCPU and 1024 MB. */
    public ?SandboxSize $size;
    /** Its hours in a calendar month: 50. */
    public ?int $hoursPerMonth;
    /** The hours counted this month, and the hours left of them. */
    public ?float $hoursUsed;
    public ?float $hoursLeft;
    /** The calendar month counted (UTC), as YYYY-MM. */
    public ?string $month;
    /** When the hours count from 0 again: the start of the next calendar month (UTC). */
    public ?string $resetsAt;
    /** The id of the account's live free sandbox, or null when it has none. */
    public ?string $sandboxId;
    /** What counts toward the hours, in redu's words. */
    public ?string $counted;
    /** What happens when the hours are used, in redu's words. */
    public ?string $atLimit;
    /**
     * The longest it lives after its create, extends included, in seconds (2592000, 30 days): the free sandbox never
     * has no end, whatever SandboxLimits::$noEnd says of the account's other sandboxes.
     */
    public ?int $maxLifetimeS;

    /** @param array<string, mixed> $data the JSON object redu answered */
    public function __construct(array $data)
    {
        $f = new Fields($data);
        $this->available = $f->optBool('available');
        $reason = $f->optObject('reason');
        $this->reason = $reason === null ? null : new FreeSandboxReason($reason);
        $size = $f->optObject('size');
        $this->size = $size === null ? null : new SandboxSize($size);
        $this->hoursPerMonth = $f->optInt('hours_per_month');
        $this->hoursUsed = $f->optFloat('hours_used');
        $this->hoursLeft = $f->optFloat('hours_left');
        $this->month = $f->optStr('month');
        $this->resetsAt = $f->optStr('resets_at');
        $this->sandboxId = $f->optStr('sandbox_id');
        $this->counted = $f->optStr('counted');
        $this->atLimit = $f->optStr('at_limit');
        $this->maxLifetimeS = $f->optInt('max_lifetime_s');
    }
}
