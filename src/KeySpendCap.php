<?php

declare(strict_types=1);

namespace Redu\Sandbox;

use Redu\Sandbox\Internal\Fields;

/** An API key's monthly sandbox spend cap, and what its sandboxes and snapshots have cost this month, in GBP. */
final readonly class KeySpendCap
{
    public float $cap;
    public float $spent;

    /** @param array<string, mixed> $data the JSON object redu answered */
    public function __construct(array $data)
    {
        $f = new Fields($data);
        $this->cap = $f->float('cap');
        $this->spent = $f->float('spent');
    }
}
