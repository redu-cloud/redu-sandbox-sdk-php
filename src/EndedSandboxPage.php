<?php

declare(strict_types=1);

namespace Redu\Sandbox;

/** One page of ended sandboxes, newest end first (Sandboxes::listEnded()). */
final readonly class EndedSandboxPage
{
    /**
     * @param list<EndedSandbox> $sandboxes
     * @param string|null $nextCursor what listEnded(cursor: ...) takes for the next page; null on the last page
     */
    public function __construct(
        public array $sandboxes,
        public ?string $nextCursor,
    ) {
    }
}
