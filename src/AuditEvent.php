<?php

declare(strict_types=1);

namespace Redu\Sandbox;

use Redu\Sandbox\Internal\AuditJson;

/**
 * One event of a sandbox's audit log, as redu answered it: a record exactly as the sandbox service wrote it, or a
 * record withheld in its place ($withheld set), with its chain fields. Nothing of a record is renamed or left out:
 * $record is the whole record, and $text its own JSON text, which the chain hashes (AuditChain).
 */
final readonly class AuditEvent
{
    /** Its place in the log: 1, 2, 3 without gaps. */
    public int $seq;
    /**
     * What happened: exec.request, exec.result, exec.kill, file.write, file.read, egress.connect, egress.close,
     * egress.error, egress.refused, rule.deny, rule.match, proc.exec, proc.exit, sandbox.claim, vm.paused, vm.resumed,
     * vm.suspended, vm.snapshot, vm.destroyed and others.
     */
    public ?string $kind;
    /** "api", "net", "rule", "engine" or "guest". */
    public ?string $source;
    /**
     * "host": written by the host from what it saw (an exec.result's exit code, durations and output are what the
     * agent inside the sandbox answered); "guest": reported from inside the sandbox, which a program with root there
     * can stop or forge.
     */
    public ?string $trust;
    /** The h of the record before (64 zeros for seq 1). */
    public ?string $prev;
    /** Its own h. */
    public ?string $h;
    /** The host's wall clock, in nanoseconds. */
    public ?int $tNs;
    /** The host's monotonic clock, in nanoseconds. */
    public ?int $monoNs;
    public ?string $sandboxId;
    /** What the record says, as PHP values (never a command's env, its output or a file's content). */
    public mixed $data;
    /** A withheld record's time (ISO 8601). */
    public ?string $at;
    /** Why the record is withheld ("platform_detail", "too_large" or "not_json"), or null for a whole record. */
    public ?string $withheld;
    /** A withheld record's size, in bytes. */
    public ?int $bytes;
    /** Its own JSON text, exactly as redu answered it. */
    public string $text;
    /** @var array<string, mixed> the whole record (or the withheld record's fields), as PHP values */
    public array $record;

    /**
     * @param string $text the event's JSON text
     * @param array{t: string, from: int, to: int, v: mixed}|null $node the text, read (null: read it here)
     *
     * @throws \UnexpectedValueException when the text is not a JSON object
     */
    public function __construct(#[\SensitiveParameter] string $text, ?array $node = null)
    {
        $node ??= AuditJson::parse($text);
        $d = AuditJson::native($node);
        if ($node['t'] !== 'object' || !\is_array($d)) {
            throw new \UnexpectedValueException('an audit event is a JSON object');
        }
        $str = static fn (mixed $v): ?string => \is_string($v) ? $v : null;
        $int = static fn (mixed $v): ?int => \is_int($v) ? $v : null;
        $this->seq = $int($d['seq'] ?? null) ?? 0;
        $this->kind = $str($d['kind'] ?? null);
        $this->source = $str($d['source'] ?? null);
        $this->trust = $str($d['trust'] ?? null);
        $this->prev = $str($d['prev'] ?? null);
        $this->h = $str($d['h'] ?? null);
        $this->tNs = $int($d['t_ns'] ?? null);
        $this->monoNs = $int($d['mono_ns'] ?? null);
        $this->sandboxId = $str($d['sandbox_id'] ?? null);
        $this->data = $d['data'] ?? null;
        $this->at = $str($d['at'] ?? null);
        $this->withheld = $str($d['withheld'] ?? null);
        $this->bytes = $int($d['bytes'] ?? null);
        $this->text = $text;
        $this->record = $d;
    }

    public function isWithheld(): bool
    {
        return $this->withheld !== null;
    }

    /** What var_dump() and print_r() show: no record's text or data, which can hold command lines. */
    public function __debugInfo(): array
    {
        return ['seq' => $this->seq, 'kind' => $this->kind, 'source' => $this->source, 'trust' => $this->trust,
            'prev' => $this->prev, 'h' => $this->h, 'withheld' => $this->withheld];
    }
}
