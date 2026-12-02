<?php

declare(strict_types=1);

namespace Redu\Sandbox\Http;

/**
 * No HTTP answer came back: the connection failed, or the request timeout cut it. The Client turns it into a
 * ReduException with the code network_error and keeps it as the previous exception.
 */
final class NetworkException extends \RuntimeException
{
    public function __construct(string $message, public readonly bool $timedOut = false, ?\Throwable $previous = null)
    {
        parent::__construct($message, 0, $previous);
    }
}
