<?php

declare(strict_types=1);

namespace Redu\Sandbox;

use Redu\Sandbox\Internal\AuditJson;

/**
 * A check of a sandbox's audit log's hash chain, exactly as redu describes it (GET /v1/capabilities, sandboxes
 * audit_log): seq counts 1, 2, 3 without gaps; prev is the h of the record before, 64 zeros for seq 1; and h is the
 * SHA-256, in lowercase hex, of the record without its h, written as Python's json.dumps(record, sort_keys=True,
 * separators=(",", ":")) writes it (keys sorted at every level, no white space, ASCII only with \uXXXX escapes in
 * lowercase hex, floats as Python writes them), as UTF-8.
 *
 *     $chain = new AuditChain();
 *     foreach ($client->sandboxes->auditEvents($id) as $event) {
 *         $chain->add($event); // AuditChainException where the chain breaks
 *     }
 *     echo $chain->checked(), ' records checked, ', $chain->withheld(), " withheld\n";
 *
 * A withheld record's own text is not answered, so its h cannot be checked; the order across it can (its seq, prev
 * and h). Read from since 0 to check from the first record, or start from the seq and h of the last record checked
 * before. A page read with $kind leaves the records of other kinds out: check each record's own h with verifyEach().
 * The chain has no key or signature: it shows a record changed or removed in the middle, not a log cut at its end or
 * replaced as a whole.
 */
final class AuditChain
{
    /** The prev of the log's first record. */
    public const GENESIS = '0000000000000000000000000000000000000000000000000000000000000000';

    private int $checked = 0;
    private int $withheld = 0;

    /**
     * @param int $seq the record the check goes on from (0, with GENESIS: the log's first record comes next)
     * @param string $h that record's h
     */
    public function __construct(private int $seq = 0, private string $h = self::GENESIS)
    {
        if ($seq < 0) {
            throw new \InvalidArgumentException('redu: seq cannot be negative');
        }
        if (preg_match('/^[0-9a-f]{64}$/D', $h) !== 1) {
            throw new \InvalidArgumentException('redu: h is 64 lowercase hex characters');
        }
    }

    /** The seq of the last record checked. */
    public function seq(): int
    {
        return $this->seq;
    }

    /** The h of the last record checked. */
    public function h(): string
    {
        return $this->h;
    }

    /** How many records' own h were checked. */
    public function checked(): int
    {
        return $this->checked;
    }

    /** How many withheld records the order was checked across. */
    public function withheld(): int
    {
        return $this->withheld;
    }

    /**
     * The next event of the log, in order. Throws AuditChainException at a break, and then nothing changes.
     */
    public function add(AuditEvent $event): self
    {
        $s = $event->seq;
        if ($s !== $this->seq + 1) {
            throw new AuditChainException($s, AuditChainException::SEQ, "Record $s does not follow record {$this->seq}.");
        }
        if ($event->prev !== $this->h) {
            throw new AuditChainException($s, AuditChainException::PREV, "Record $s's prev is not the h of record {$this->seq}: a record before it was changed or removed.");
        }
        if ($event->isWithheld()) {
            if (preg_match('/^[0-9a-f]{64}$/D', (string) $event->h) !== 1) {
                throw new AuditChainException($s, AuditChainException::UNREADABLE, "Withheld record $s carries no h to go on from.");
            }
            $this->withheld++;
        } else {
            self::check($event);
            $this->checked++;
        }
        $this->seq = $s;
        $this->h = (string) $event->h;
        return $this;
    }

    /**
     * The chain of $events (in order, from the record after $seq, whose h is $h): the AuditChain at their end, or
     * AuditChainException at the first break.
     *
     * @param iterable<AuditEvent> $events
     */
    public static function verify(iterable $events, int $seq = 0, string $h = self::GENESIS): self
    {
        $chain = new self($seq, $h);
        foreach ($events as $e) {
            $chain->add($e);
        }
        return $chain;
    }

    /**
     * Each record's own h only, not the order: for a page read with $kind, which leaves the other kinds out. Withheld
     * records are passed over. Returns how many records were checked, or throws AuditChainException (HASH or
     * UNREADABLE).
     *
     * @param iterable<AuditEvent> $events
     */
    public static function verifyEach(iterable $events): int
    {
        $n = 0;
        foreach ($events as $e) {
            if (!$e->isWithheld()) {
                self::check($e);
                $n++;
            }
        }
        return $n;
    }

    /** One whole record's own h: throws AuditChainException (HASH, or UNREADABLE when its text is not a record). */
    public static function check(AuditEvent $event): void
    {
        try {
            $got = self::digest($event->text);
        } catch (\UnexpectedValueException $e) {
            throw new AuditChainException($event->seq, AuditChainException::UNREADABLE, "Record {$event->seq} cannot be read: {$e->getMessage()}.");
        }
        if ($got !== $event->h) {
            throw new AuditChainException($event->seq, AuditChainException::HASH, "Record {$event->seq}'s h is not the SHA-256 of its text: it was changed.");
        }
    }

    /**
     * The h a record's JSON text gives: the SHA-256, in lowercase hex, of canonical().
     *
     * @throws \UnexpectedValueException when the text is not a JSON object
     */
    public static function digest(#[\SensitiveParameter] string $text): string
    {
        return hash('sha256', self::canonical($text));
    }

    /**
     * What the h of a record's JSON text covers: the record without its h, as Python's json.dumps(record,
     * sort_keys=True, separators=(",", ":")) writes it.
     *
     * @throws \UnexpectedValueException when the text is not a JSON object
     */
    public static function canonical(#[\SensitiveParameter] string $text): string
    {
        $node = AuditJson::parse($text);
        if ($node['t'] !== 'object') {
            throw new \UnexpectedValueException('not a JSON text: a record is a JSON object');
        }
        return AuditJson::canonical($node, 'h');
    }
}
