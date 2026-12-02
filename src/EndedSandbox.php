<?php

declare(strict_types=1);

namespace Redu\Sandbox;

use Redu\Sandbox\Internal\Fields;

/**
 * A sandbox that ended in the last 7 days, from redu's own record (GET /v1/sandboxes?state=ended,
 * GET /v1/sandboxes/{id}?state=ended). Money is in GBP, as floats.
 */
final readonly class EndedSandbox
{
    /** The values of $endReason, as far as redu's record tells; null when no reason was recorded. */
    public const DELETED = 'deleted';
    public const EXPIRED = 'expired';
    /** Its own spend cap was reached. */
    public const MAX_SPEND = 'max_spend';
    /** The monthly cap of the API key that made it was reached. */
    public const KEY_SPEND_CAP = 'key_spend_cap';
    /** A sandbox with no end that a hardware failure ended: the platform deleted it. */
    public const LOST = 'lost';

    public string $id;
    public ?string $name;
    public string $template;
    /** "ended". */
    public string $status;
    public ?int $vcpus;
    public ?int $memoryMb;
    public ?int $diskGb;
    public ?string $createdAt;
    public ?string $endedAt;
    /** DELETED, EXPIRED, MAX_SPEND, KEY_SPEND_CAP, LOST, another reason redu adds later, or null. */
    public ?string $endReason;
    /** What it cost in all. */
    public float $spend;
    public ?float $maxSpend;
    /** Until when it can be read: 7 days after it ended. */
    public ?string $readableUntil;
    public ?string $fromSnapshot;
    public ?string $forkedFrom;
    public ?string $networkId;

    /** @param array<string, mixed> $data the JSON object redu answered */
    public function __construct(array $data)
    {
        $f = new Fields($data);
        $this->id = $f->requiredStr('id');
        $this->name = $f->optStr('name');
        $this->template = $f->str('template');
        $this->status = $f->str('status');
        $this->vcpus = $f->optInt('vcpus');
        $this->memoryMb = $f->optInt('memory_mb');
        $this->diskGb = $f->optInt('disk_gb');
        $this->createdAt = $f->optStr('created_at');
        $this->endedAt = $f->optStr('ended_at');
        $this->endReason = $f->optStr('end_reason');
        $this->spend = $f->float('spend');
        $this->maxSpend = $f->optFloat('max_spend');
        $this->readableUntil = $f->optStr('readable_until');
        $this->fromSnapshot = $f->optStr('from_snapshot');
        $this->forkedFrom = $f->optStr('forked_from');
        $this->networkId = $f->optStr('network_id');
    }
}
