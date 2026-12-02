<?php

declare(strict_types=1);

namespace Redu\Sandbox;

use Redu\Sandbox\Internal\Fields;

/** A change of a sandbox's idle pause, in seconds: $from is null when it had none. */
final readonly class IdlePauseChange
{
    public ?int $from;
    public int $to;

    /** @param array<string, mixed> $data the JSON object redu answered */
    public function __construct(array $data)
    {
        $f = new Fields($data);
        $this->from = $f->optInt('from');
        $this->to = $f->int('to');
    }
}
