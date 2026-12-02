<?php

declare(strict_types=1);

namespace Redu\Sandbox;

use Redu\Sandbox\Internal\Fields;

/**
 * One command's end, with the Idempotency-Key it ran under and how many requests it took. $stdout and $stderr
 * are cut at 64 KiB each.
 */
final readonly class ExecResult
{
    /** Null when the command was ended by a signal. */
    public ?int $exitCode;
    public ?int $signal;
    public string $stdout;
    public string $stderr;
    public bool $stdoutTruncated;
    public bool $stderrTruncated;
    /** In milliseconds; it can carry a fraction (the API passes the engine's figure through). */
    public ?float $durationMs;
    /** True when the command resumed the sandbox from suspend before it ran. */
    public bool $resumed;

    /** @param array<string, mixed> $data the JSON object redu answered */
    public function __construct(array $data, public string $idempotencyKey, public int $attempts)
    {
        $f = new Fields($data);
        $this->exitCode = $f->optInt('exit_code');
        $this->signal = $f->optInt('signal');
        $this->stdout = $f->str('stdout');
        $this->stderr = $f->str('stderr');
        $this->stdoutTruncated = $f->bool('stdout_truncated');
        $this->stderrTruncated = $f->bool('stderr_truncated');
        $this->durationMs = $f->optFloat('duration_ms');
        $this->resumed = $f->bool('resumed');
    }
}
