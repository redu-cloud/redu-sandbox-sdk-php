<?php

declare(strict_types=1);

namespace Redu\Sandbox;

use Redu\Sandbox\Internal\Fields;

/** A template a sandbox can be made from, with the size every sandbox made from it gets. */
final readonly class Template
{
    public string $id;
    public string $name;
    public ?int $vcpus;
    public ?int $memoryMb;
    public ?int $diskGb;
    /** What a sandbox of this size costs. Needs the redu API version that adds sandbox billing; null before it. */
    public ?SandboxPrice $price;

    /** @param array<string, mixed> $data the JSON object redu answered */
    public function __construct(array $data)
    {
        $f = new Fields($data);
        $this->id = $f->str('id');
        $this->name = $f->str('name');
        $this->vcpus = $f->optInt('vcpus');
        $this->memoryMb = $f->optInt('memory_mb');
        $this->diskGb = $f->optInt('disk_gb');
        $price = $f->optObject('price');
        $this->price = $price === null ? null : new SandboxPrice($price);
    }
}
