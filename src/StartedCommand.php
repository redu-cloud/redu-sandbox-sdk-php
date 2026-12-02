<?php

declare(strict_types=1);

namespace Redu\Sandbox;

/**
 * A command started in the background, with the Idempotency-Key it started under and how many requests it took.
 */
final readonly class StartedCommand extends Command
{
    /**
     * @param array<string, mixed> $data the command's JSON object
     */
    public function __construct(array $data, public string $idempotencyKey, public int $attempts)
    {
        parent::__construct($data);
    }
}
