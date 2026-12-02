<?php

declare(strict_types=1);

namespace Redu\Sandbox;

/**
 * The answer of Sandboxes::waitForCommand(): the command once it has ended, and all of its output read while
 * following it. $stdoutLost and $stderrLost count bytes dropped before they were read.
 */
final readonly class CommandEnd
{
    public function __construct(
        public Command $command,
        public string $stdout,
        public string $stderr,
        public int $stdoutLost,
        public int $stderrLost,
    ) {
    }
}
