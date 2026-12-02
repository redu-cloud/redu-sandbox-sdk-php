<?php

declare(strict_types=1);

namespace Redu\Sandbox;

/**
 * A break in an audit log's hash chain (AuditChain), at the first record where it does not hold: $seq is that
 * record's, and $reason says what failed. Not an answer of redu's, so not a ReduException.
 */
final class AuditChainException extends \RuntimeException
{
    /** Its seq does not follow the record before. */
    public const SEQ = 'seq';
    /** Its prev is not the h of the record before: a record before it was changed or removed. */
    public const PREV = 'prev';
    /** Its h is not the SHA-256 of its text: it was changed. */
    public const HASH = 'hash';
    /** Its text is not a record, or a withheld record carries no h to go on from. */
    public const UNREADABLE = 'unreadable';

    public function __construct(
        public readonly int $seq,
        public readonly string $reason,
        string $message,
    ) {
        parent::__construct($message);
    }
}
