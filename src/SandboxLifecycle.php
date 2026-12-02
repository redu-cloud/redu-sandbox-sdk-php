<?php

declare(strict_types=1);

namespace Redu\Sandbox;

use Redu\Sandbox\Internal\Fields;

/**
 * What puts a sandbox to sleep and what ends it, in one place (GET /v1/sandboxes/{id}/lifecycle): its idle pause, its
 * end, and its spend against its cap. Money is in GBP, as floats.
 */
readonly class SandboxLifecycle
{
    public string $id;
    public string $status;
    /** Seconds without activity before it is paused by itself; 0 never pauses it; null when none was set. */
    public ?int $idlePauseS;
    /** Whether Sandboxes::setLifecycle() can change its idle pause on this platform now. */
    public bool $idlePauseChangeable;
    public ?string $createdAt;
    /** When it is deleted by itself, unless it is extended; null: no end. */
    public ?string $expiresAt;
    /** The latest it can live, as Sandbox::$maxExpiresAt reads it; null: no latest end. */
    public ?string $maxExpiresAt;
    /** What it has cost so far. */
    public float $spend;
    /** Its own spend cap, or null when it has none. */
    public ?float $maxSpend;
    /** When the usage $spend comes from was read, or null before the first read. */
    public ?string $spendUpdatedAt;
    /** The monthly sandbox cap of the API key that made it, and what that key has spent this month; null without one. */
    public ?KeySpendCap $keySpendCap;

    /** @param array<string, mixed> $data the JSON object redu answered */
    public function __construct(array $data)
    {
        $f = new Fields($data);
        $this->id = $f->requiredStr('id');
        $this->status = $f->str('status');
        $this->idlePauseS = $f->optInt('idle_pause_s');
        $this->idlePauseChangeable = $f->bool('idle_pause_changeable');
        $this->createdAt = $f->optStr('created_at');
        $this->expiresAt = $f->optStr('expires_at');
        $this->maxExpiresAt = $f->optStr('max_expires_at');
        $this->spend = $f->float('spend');
        $this->maxSpend = $f->optFloat('max_spend');
        $this->spendUpdatedAt = $f->optStr('spend_updated_at');
        $cap = $f->optObject('key_spend_cap');
        $this->keySpendCap = $cap === null ? null : new KeySpendCap($cap);
    }
}
