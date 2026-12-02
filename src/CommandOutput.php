<?php

declare(strict_types=1);

namespace Redu\Sandbox;

use Redu\Sandbox\Internal\Fields;

/**
 * One read of a background command: its state, and its output past the offsets asked for. Ask again from
 * $stdoutNext and $stderrNext; $stdoutMore says more is ready at once; $stdoutLost counts bytes dropped before
 * the offset asked for (the sandbox keeps the last 1 MiB of each stream).
 */
final readonly class CommandOutput
{
    public Command $command;
    /** Text from the offsets (a UTF-8 character is never cut between two answers). */
    public string $stdout;
    public string $stderr;
    public int $stdoutOffset;
    public int $stdoutNext;
    public int $stdoutLost;
    public bool $stdoutMore;
    public int $stderrOffset;
    public int $stderrNext;
    public int $stderrLost;
    public bool $stderrMore;

    /** @param array<string, mixed> $data the JSON object redu answered */
    public function __construct(array $data)
    {
        $f = new Fields($data);
        $command = $f->optObject('command');
        if ($command === null) {
            throw new \UnexpectedValueException('field command is missing');
        }
        $this->command = new Command($command);
        $this->stdout = $f->str('stdout');
        $this->stderr = $f->str('stderr');
        $this->stdoutOffset = $f->int('stdout_offset');
        $this->stdoutNext = $f->int('stdout_next');
        $this->stdoutLost = $f->int('stdout_lost');
        $this->stdoutMore = $f->bool('stdout_more');
        $this->stderrOffset = $f->int('stderr_offset');
        $this->stderrNext = $f->int('stderr_next');
        $this->stderrLost = $f->int('stderr_lost');
        $this->stderrMore = $f->bool('stderr_more');
    }
}
