<?php

declare(strict_types=1);

namespace Redu\Sandbox;

use Redu\Sandbox\Internal\Fields;

/** What a snapshot costs to keep, in GBP, from when it is taken until it is deleted (Snapshot::$price). */
final readonly class SnapshotPrice
{
    public string $currency;
    /** The storage rate: per GB-month of its size (a GB is 2^30 bytes, a month 730 hours). */
    public float $perGbMonth;
    /** A month of keeping it at its size; null while its size is not known (nothing is charged for it then). */
    public ?float $perMonth;

    /** @param array<string, mixed> $data the JSON object redu answered */
    public function __construct(array $data)
    {
        $f = new Fields($data);
        $this->currency = $f->str('currency');
        $this->perGbMonth = $f->float('per_gb_month');
        $this->perMonth = $f->optFloat('per_month');
    }
}
