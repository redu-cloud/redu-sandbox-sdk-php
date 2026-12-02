<?php

declare(strict_types=1);

namespace Redu\Sandbox;

use Redu\Sandbox\Internal\Fields;

/**
 * The answer of Sandboxes::resize(): the sandbox at its new size, its size before and after, and what an hour of it
 * costs at that size. It is billed at its new size from then on.
 */
final readonly class ResizedSandbox extends Sandbox
{
    /** Its size before the resize. */
    public SandboxSize $resizedFrom;
    /** Its size after the resize. */
    public SandboxSize $resizedTo;
    /** What it costs at its new size; null from an answer without it. */
    public ?SandboxPrice $price;

    /** @param array<string, mixed> $data the JSON object redu answered */
    public function __construct(array $data)
    {
        parent::__construct($data);
        $f = new Fields($data);
        $r = new Fields($f->optObject('resize') ?? []);
        $this->resizedFrom = new SandboxSize($r->optObject('from') ?? []);
        $this->resizedTo = new SandboxSize($r->optObject('to') ?? []);
        $p = $f->optObject('price');
        $this->price = $p === null ? null : new SandboxPrice($p);
    }
}
