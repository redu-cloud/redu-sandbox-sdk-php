<?php

declare(strict_types=1);

namespace Redu\Sandbox;

use Redu\Sandbox\Internal\Fields;

/** One read of a sandbox's connection log (Sandboxes::egressLog()). Read on from $nextSince while $more is true. */
final readonly class EgressLogPage
{
    /** @var list<EgressEvent> oldest first */
    public array $events;
    /** Where the next read starts: give it as $since. */
    public int $nextSince;
    /** True when more of the log may follow $nextSince. */
    public bool $more;

    /** @param array<string, mixed> $data the JSON object redu answered */
    public function __construct(array $data)
    {
        $f = new Fields($data);
        $this->events = array_map(static fn (array $e): EgressEvent => new EgressEvent($e), $f->objects('events'));
        $this->nextSince = $f->int('next_since');
        $this->more = $f->bool('more');
    }
}
