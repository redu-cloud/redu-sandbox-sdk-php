<?php

declare(strict_types=1);

namespace Redu\Sandbox;

use Redu\Sandbox\Internal\Fields;

/**
 * What a lifecycle change did (LifecycleChanged::$changed): each part is null when the change left it as it was.
 *
 * A change that failed after part of it was applied says so in its ReduException's $details['applied'], in the same
 * shape as the JSON: ['idle_pause_s' => ['from' => ..., 'to' => ...], 'max_spend' => ['from' => ..., 'to' => ...]].
 */
final readonly class LifecycleChanges
{
    public ?IdlePauseChange $idlePauseS;
    public ?MaxSpendChange $maxSpend;
    public ?ExpiresAtChange $expiresAt;

    /** @param array<string, mixed> $data the JSON object redu answered */
    public function __construct(array $data)
    {
        $f = new Fields($data);
        $i = $f->optObject('idle_pause_s');
        $this->idlePauseS = $i === null ? null : new IdlePauseChange($i);
        $m = $f->optObject('max_spend');
        $this->maxSpend = $m === null ? null : new MaxSpendChange($m);
        $e = $f->optObject('expires_at');
        $this->expiresAt = $e === null ? null : new ExpiresAtChange($e);
    }
}
