<?php

declare(strict_types=1);

namespace Redu\Sandbox;

use Redu\Sandbox\Internal\Fields;

/**
 * A sandbox's egress rules, as every read of it answers them (Sandbox::$egress). A sandbox created without rules
 * reads $defaultAction "allow", no rules and a null $updatedAt: everything is allowed. A fork keeps its original's.
 */
final readonly class SandboxEgress
{
    /** EgressRule::ALLOW or EgressRule::DENY: what happens to a connection no rule matches. */
    public string $defaultAction;
    /** @var list<EgressRule> tried in order, the first match deciding */
    public array $rules;
    /** When the rules were set, or null when it never had any. */
    public ?string $updatedAt;

    /** @param array<string, mixed> $data the JSON object redu answered */
    public function __construct(array $data)
    {
        $f = new Fields($data);
        $this->defaultAction = $f->str('default_action');
        $this->rules = array_map(static fn (array $r): EgressRule => EgressRule::fromJson($r), $f->objects('rules'));
        $this->updatedAt = $f->optStr('updated_at');
    }

    /** Whether it allows everything: no rule, and a default that allows. */
    public function allowsAll(): bool
    {
        return $this->defaultAction === EgressRule::ALLOW && $this->rules === [];
    }

    /** The same rules as an EgressPolicy, for the create of another sandbox. */
    public function toPolicy(): EgressPolicy
    {
        return new EgressPolicy($this->defaultAction, $this->rules);
    }
}
