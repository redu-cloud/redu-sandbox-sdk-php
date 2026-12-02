<?php

declare(strict_types=1);

namespace Redu\Sandbox;

use Redu\Sandbox\Internal\Fields;

/**
 * A change of a sandbox's end, as an extend makes it: never sooner, and, while the account has a longest life, at most
 * that long after it was created.
 */
final readonly class ExpiresAtChange
{
    /** When it would have ended before the change; null: it has no end, which a lifecycle change keeps. */
    public ?string $from;
    /** When it ends now; null: no end. */
    public ?string $to;
    /** True when the account's longest life from its create cut the ask. */
    public bool $capped;
    /** False when it already lived longer than asked, or has no end, so its end did not change. */
    public bool $extended;

    /** @param array<string, mixed> $data the JSON object redu answered */
    public function __construct(array $data)
    {
        $f = new Fields($data);
        $this->from = $f->optStr('from');
        $this->to = $f->optStr('to');
        $this->capped = $f->bool('capped');
        $this->extended = $f->bool('extended');
    }
}
