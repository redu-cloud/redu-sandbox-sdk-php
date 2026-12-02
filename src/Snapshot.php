<?php

declare(strict_types=1);

namespace Redu\Sandbox;

use Redu\Sandbox\Internal\Fields;

/**
 * A snapshot of a sandbox, as /v1/sandboxes/snapshots answers it: the sandbox's files, memory and running programs
 * at one moment. It is kept until it is deleted, also after the sandbox is gone, on the server the sandbox ran on
 * (it is not a backup). Sandboxes::create(snapshot: ...) starts sandboxes from it.
 */
final readonly class Snapshot
{
    /** The values of $status. A sandbox is created only from an available snapshot. */
    public const CREATING = 'creating';
    public const AVAILABLE = 'available';
    public const DELETING = 'deleting';
    public const ERROR = 'error';

    public string $id;
    /** The name given at its take, or null. */
    public ?string $name;
    /** The sandbox it was taken of. */
    public string $sandboxId;
    /** The sandbox's template: a sandbox created from the snapshot gets it, and its size. */
    public string $template;
    /** CREATING, AVAILABLE, DELETING or ERROR. */
    public string $status;
    public ?int $vcpus;
    public ?int $memoryMb;
    public ?int $diskGb;
    /** What it holds on its server: its memory, and the blocks of its disk that were used. */
    public ?int $sizeBytes;
    public ?string $createdAt;
    /** What it costs to keep; null from an API before snapshots were priced. */
    public ?SnapshotPrice $price;

    /** @param array<string, mixed> $data the JSON object redu answered */
    public function __construct(array $data)
    {
        $f = new Fields($data);
        $this->id = $f->requiredStr('id');
        $this->name = $f->optStr('name');
        $this->sandboxId = $f->str('sandbox_id');
        $this->template = $f->str('template');
        $this->status = $f->str('status');
        $this->vcpus = $f->optInt('vcpus');
        $this->memoryMb = $f->optInt('memory_mb');
        $this->diskGb = $f->optInt('disk_gb');
        $this->sizeBytes = $f->optInt('size_bytes');
        $this->createdAt = $f->optStr('created_at');
        $price = $f->optObject('price');
        $this->price = $price === null ? null : new SnapshotPrice($price);
    }

    /** Whether a sandbox can be created from it now. */
    public function isAvailable(): bool
    {
        return $this->status === self::AVAILABLE;
    }
}
