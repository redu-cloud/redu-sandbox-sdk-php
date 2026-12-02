<?php

declare(strict_types=1);

namespace Redu\Sandbox;

use Redu\Sandbox\Internal\Fields;

/**
 * The answer of Sandboxes::extend(): the sandbox with its new $expiresAt, which is null after an extend with timeout_s 0
 * (no end).
 */
final readonly class ExtendedSandbox extends Sandbox
{
    /** When it would have ended before this extend; null: it had no end. */
    public ?string $previousExpiresAt;
    /** True when the account's longest life from its create cut the ask: it ends sooner than asked. */
    public bool $capped;
    /** False when it already lived longer than asked, or already had no end, so its end did not change. */
    public bool $extended;

    /** @param array<string, mixed> $data the JSON object redu answered */
    public function __construct(array $data)
    {
        parent::__construct($data);
        $f = new Fields($data);
        $this->previousExpiresAt = $f->optStr('previous_expires_at');
        $this->capped = $f->bool('capped');
        $this->extended = $f->bool('extended');
    }
}
