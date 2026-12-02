<?php

declare(strict_types=1);

namespace Redu\Sandbox;

use Redu\Sandbox\Internal\Fields;

/**
 * GET /v1/sandboxes/limits: the account's sandbox limits, what counts against them now, and what is left; how long its
 * sandboxes may live, and its free sandbox. $maxLifetimeS, $noEnd and $freeSandbox are null from an API without them.
 */
final readonly class SandboxLimits
{
    public SandboxCounts $limits;
    public SandboxCounts $used;
    /** $limits less $used, never below 0. */
    public SandboxCounts $available;
    /**
     * The counted sandboxes by status ("starting" is a sandbox being made, then "running", "paused", "suspended"; a
     * status redu adds later shows here too).
     *
     * @var array<string, int>
     */
    public array $byStatus;
    /** The most snapshots the account can hold, and how many it holds. */
    public int $snapshotLimit;
    public int $snapshotsUsed;
    /** What counts against the limits, in redu's words. */
    public string $counted;
    /** How to have them raised, in redu's words. */
    public string $raise;
    /**
     * The largest timeout_s above 0 the account may give a create, a fork, an extend or a lifecycle change, in seconds:
     * 2592000 (30 days) for an account with no card, up to 31536000 (365 days). While $noEnd is false it is also the
     * longest a sandbox lives after its create, extends included.
     */
    public ?int $maxLifetimeS;
    /**
     * True when the account may ask for a sandbox with no end (timeout_s 0 at a create or an extend): the platform offers
     * it and the account has a card. It does not say that the account's billing lets a create through.
     */
    public ?bool $noEnd;
    /** The account's free sandbox this calendar month; also null when redu could not read it. */
    public ?FreeSandbox $freeSandbox;

    /** @param array<string, mixed> $data the JSON object redu answered */
    public function __construct(array $data)
    {
        $f = new Fields($data);
        $need = static fn (string $k): array => $f->optObject($k) ?? throw new \UnexpectedValueException("field $k is not an object");
        $this->limits = new SandboxCounts($need('limits'));
        $this->used = new SandboxCounts($need('used'));
        $this->available = new SandboxCounts($f->optObject('available') ?? []);
        $by = [];
        foreach ($f->optObject('by_status') ?? [] as $k => $v) {
            if (!\is_int($v)) {
                throw new \UnexpectedValueException('field by_status is not a list of counts');
            }
            $by[(string) $k] = $v;
        }
        $this->byStatus = $by;
        $s = new Fields($f->optObject('snapshots') ?? []);
        $this->snapshotLimit = $s->int('limit');
        $this->snapshotsUsed = $s->int('used');
        $this->counted = $f->str('counted');
        $this->raise = $f->str('raise');
        $this->maxLifetimeS = $f->optInt('max_lifetime_s');
        $this->noEnd = $f->optBool('no_end');
        $free = $f->optObject('free_sandbox');
        $this->freeSandbox = $free === null ? null : new FreeSandbox($free);
    }
}
