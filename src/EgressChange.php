<?php

declare(strict_types=1);

namespace Redu\Sandbox;

use Redu\Sandbox\Internal\Fields;

/**
 * The answer of Sandboxes::changeEgress(): the sandbox's id, its egress rules now (as every read shows them from
 * then on), and how many of its open connections the new rules closed.
 */
final readonly class EgressChange
{
    public string $id;
    /** Its rules now. */
    public SandboxEgress $egress;
    /** How many of its open connections the new rules closed; null when the sandbox service did not say. */
    public ?int $connectionsClosed;

    /** @param array<string, mixed> $data the JSON object redu answered */
    public function __construct(array $data)
    {
        $f = new Fields($data);
        $this->id = $f->requiredStr('id');
        $egress = $f->optObject('egress') ?? throw new \UnexpectedValueException('field egress is not an object');
        $this->egress = new SandboxEgress($egress);
        $this->connectionsClosed = $f->optInt('connections_closed');
    }
}
