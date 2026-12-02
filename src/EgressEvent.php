<?php

declare(strict_types=1);

namespace Redu\Sandbox;

use Redu\Sandbox\Internal\Fields;

/**
 * One entry of a sandbox's connection log (GET /v1/sandboxes/{id}/egress/log). Every event has $type, $seq (the
 * log's own counter: reading on from it starts after this event) and $at; the other fields belong to one type each
 * and are null on the others:
 *
 *  - CONNECT: $host (the name a TLS or HTTP connection carried, when the sandbox's name lookup knows it),
 *    $claimedHost (a name it carried that the lookup did not know: never matched by a rule), $address,
 *    $requestedAddress (the address asked for, when the name sent it elsewhere), $port, $protocol ("tls", "http",
 *    "tcp");
 *  - DENIED: $connectSeq (the $seq of its connect) and $rule: the number of the rule that denied it (1 for the
 *    first), or "default" when no rule matched and the default action denied it;
 *  - CLOSED: $connectSeq, $bytesOut, $bytesIn, $durationMs;
 *  - FAILED: $connectSeq (the destination did not answer);
 *  - REFUSED: $reason (TOO_MANY_OPEN, TOO_FAST or LOCAL_ADDRESS: refused before any rule) and $counts, with $address
 *    and $port when known.
 *
 * The names were written by a program in the sandbox: show them, never trust them.
 */
final readonly class EgressEvent
{
    /** The values of $type. */
    public const CONNECT = 'connect';
    public const DENIED = 'denied';
    public const CLOSED = 'closed';
    public const FAILED = 'failed';
    public const REFUSED = 'refused';
    /** The values of $reason. */
    public const TOO_MANY_OPEN = 'too_many_open';
    public const TOO_FAST = 'too_fast';
    public const LOCAL_ADDRESS = 'local_address';

    public string $type;
    public int $seq;
    /** ISO 8601 with milliseconds, or null. */
    public ?string $at;
    public ?string $host;
    public ?string $claimedHost;
    public ?string $address;
    public ?string $requestedAddress;
    public ?int $port;
    public ?string $protocol;
    public ?int $connectSeq;
    /** The denying rule's number (from 1), or "default". */
    public int|string|null $rule;
    public ?int $bytesOut;
    public ?int $bytesIn;
    /** Can carry a fraction. */
    public ?float $durationMs;
    public ?string $reason;
    /** @var array<string, int>|null how many connections were refused for each reason */
    public ?array $counts;

    /** @param array<string, mixed> $data the JSON object redu answered */
    public function __construct(array $data)
    {
        $f = new Fields($data);
        $this->type = $f->str('type');
        $this->seq = $f->int('seq');
        $this->at = $f->optStr('at');
        $this->host = $f->optStr('host');
        $this->claimedHost = $f->optStr('claimed_host');
        $this->address = $f->optStr('address');
        $this->requestedAddress = $f->optStr('requested_address');
        $this->port = $f->optInt('port');
        $this->protocol = $f->optStr('protocol');
        $this->connectSeq = $f->optInt('connect_seq');
        $rule = $data['rule'] ?? null;
        if ($rule !== null && !\is_int($rule) && $rule !== 'default') {
            throw new \UnexpectedValueException('field rule is not a rule\'s number or "default"');
        }
        $this->rule = $rule;
        $this->bytesOut = $f->optInt('bytes_out');
        $this->bytesIn = $f->optInt('bytes_in');
        $this->durationMs = $f->optFloat('duration_ms');
        $this->reason = $f->optStr('reason');
        $this->counts = $f->optObject('counts');
    }
}
