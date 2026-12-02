<?php

declare(strict_types=1);

namespace Redu\Sandbox;

use Redu\Sandbox\Internal\Fields;

/** The answer of Sandboxes::setLifecycle(): the lifecycle after the change, and what the change did. */
final readonly class LifecycleChanged extends SandboxLifecycle
{
    /** What the change did, each part only when it changed it. */
    public LifecycleChanges $changed;
    /**
     * True when the change was made but the read of the sandbox just after it failed, so this view is redu's own record:
     * getLifecycle() reads the live one.
     */
    public bool $asRecorded;

    /** @param array<string, mixed> $data the JSON object redu answered */
    public function __construct(array $data)
    {
        parent::__construct($data);
        $f = new Fields($data);
        $this->changed = new LifecycleChanges($f->optObject('changed') ?? []);
        $this->asRecorded = $f->bool('as_recorded');
    }
}
