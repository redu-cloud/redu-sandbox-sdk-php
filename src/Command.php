<?php

declare(strict_types=1);

namespace Redu\Sandbox;

use Redu\Sandbox\Internal\Fields;

/** A background command, as /v1/sandboxes/{id}/commands answers it. */
readonly class Command
{
    public const RUNNING = 'running';
    /** It ended: $exitCode, or $signal when a signal ended it. */
    public const EXITED = 'exited';
    /** Its connection to the sandbox ended without an exit ($error says how). */
    public const LOST = 'lost';

    public string $id;
    /** Command::RUNNING, Command::EXITED or Command::LOST. */
    public string $status;
    /** Its command line, as it runs. */
    public string $cmdline;
    /** Its process id in the sandbox, once known. */
    public ?int $pid;
    public ?int $exitCode;
    public ?int $signal;
    public ?string $error;
    /** ISO 8601 times. */
    public ?string $startedAt;
    public ?string $endedAt;
    /** In milliseconds; it can carry a fraction. */
    public ?float $durationMs;
    /** How many bytes it has written so far (the sandbox keeps the last 1 MiB of each stream). */
    public int $stdoutBytes;
    public int $stderrBytes;

    /** @param array<string, mixed> $data the JSON object redu answered */
    public function __construct(array $data)
    {
        $f = new Fields($data);
        $this->id = $f->requiredStr('id');
        $this->status = $f->requiredStr('status');
        $this->cmdline = $f->str('cmdline');
        $this->pid = $f->optInt('pid');
        $this->exitCode = $f->optInt('exit_code');
        $this->signal = $f->optInt('signal');
        $this->error = $f->optStr('error');
        $this->startedAt = $f->optStr('started_at');
        $this->endedAt = $f->optStr('ended_at');
        $this->durationMs = $f->optFloat('duration_ms');
        $this->stdoutBytes = $f->int('stdout_bytes');
        $this->stderrBytes = $f->int('stderr_bytes');
    }

    public function isRunning(): bool
    {
        return $this->status === self::RUNNING;
    }
}
