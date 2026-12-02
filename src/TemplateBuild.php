<?php

declare(strict_types=1);

namespace Redu\Sandbox;

use Redu\Sandbox\Internal\Fields;

/**
 * A template of your account built from a container image, as redu answers it (POST and GET
 * /v1/sandboxes/templates/builds). It goes on by itself from QUEUED to DONE, with its $templateId, or FAILED, with its
 * $error. It never carries the registry credentials it was built with.
 */
final readonly class TemplateBuild
{
    /** The values of $status: under way (QUEUED to REGISTERING), or ended (DONE, FAILED). */
    public const QUEUED = 'queued';
    public const PULLING = 'pulling';
    public const UNPACKING = 'unpacking';
    public const BUILDING = 'building';
    public const UPLOADING = 'uploading';
    /** Registering its template: a cancel no longer stops it. */
    public const REGISTERING = 'registering';
    public const DONE = 'done';
    public const FAILED = 'failed';

    public string $id;
    /** The template's name. */
    public string $name;
    public string $image;
    /** One of the constants above, or a status redu adds later. */
    public string $status;
    /** The template it made, once it is DONE: create(template: $templateId) makes sandboxes from it. */
    public ?string $templateId;
    public ?string $digest;
    /** Why it failed, when it did. */
    public ?string $error;
    /** The size of the template it made: what it is billed for while it is kept. */
    public ?int $sizeBytes;
    public ?int $vcpus;
    public ?int $memoryMb;
    public ?int $diskGb;
    /** True once a cancel was asked for while it ran. */
    public bool $cancelRequested;
    public ?string $createdAt;
    public ?string $startedAt;
    public ?string $finishedAt;
    /** What a month of keeping its template costs: a built template is billed as a snapshot is, until it is deleted. */
    public ?SnapshotPrice $price;
    /** Its log: on Sandboxes::getTemplateBuild() only, null elsewhere. */
    public ?string $log;

    /** @param array<string, mixed> $data the JSON object redu answered */
    public function __construct(array $data)
    {
        $f = new Fields($data);
        $this->id = $f->requiredStr('id');
        $this->name = $f->str('name');
        $this->image = $f->str('image');
        $this->status = $f->requiredStr('status');
        $this->templateId = $f->optStr('template_id');
        $this->digest = $f->optStr('digest');
        $this->error = $f->optStr('error');
        $this->sizeBytes = $f->optInt('size_bytes');
        $this->vcpus = $f->optInt('vcpus');
        $this->memoryMb = $f->optInt('memory_mb');
        $this->diskGb = $f->optInt('disk_gb');
        $this->cancelRequested = $f->bool('cancel_requested');
        $this->createdAt = $f->optStr('created_at');
        $this->startedAt = $f->optStr('started_at');
        $this->finishedAt = $f->optStr('finished_at');
        $price = $f->optObject('price');
        $this->price = $price === null ? null : new SnapshotPrice($price);
        $this->log = $f->optStr('log');
    }

    /** Whether it has ended: DONE or FAILED. */
    public function hasEnded(): bool
    {
        return $this->status === self::DONE || $this->status === self::FAILED;
    }
}
