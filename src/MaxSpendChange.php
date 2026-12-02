<?php

declare(strict_types=1);

namespace Redu\Sandbox;

use Redu\Sandbox\Internal\Fields;

/** A change of a sandbox's spend cap, in GBP: null is no cap (before it, or after a removal). */
final readonly class MaxSpendChange
{
    public ?float $from;
    public ?float $to;

    /** @param array<string, mixed> $data the JSON object redu answered */
    public function __construct(array $data)
    {
        $f = new Fields($data);
        $this->from = $f->optFloat('from');
        $this->to = $f->optFloat('to');
    }
}
