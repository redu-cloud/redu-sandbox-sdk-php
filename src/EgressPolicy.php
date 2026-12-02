<?php

declare(strict_types=1);

namespace Redu\Sandbox;

/**
 * What a sandbox may connect out to (TCP), given at its create (Sandboxes::create(egress: ...)): its $rules, tried
 * in order with the first match deciding, and $defaultAction for a connection no rule matches. A create without one
 * allows everything.
 *
 *     new Redu\Sandbox\EgressPolicy(Redu\Sandbox\EgressRule::DENY, [Redu\Sandbox\EgressRule::allow(hosts: ['pypi.org'], ports: [443])])
 */
final readonly class EgressPolicy
{
    /**
     * @param string $defaultAction EgressRule::ALLOW or EgressRule::DENY
     * @param list<EgressRule> $rules made with EgressRule::allow() and EgressRule::deny()
     */
    public function __construct(
        public string $defaultAction,
        public array $rules = [],
    ) {
        if ($defaultAction !== EgressRule::ALLOW && $defaultAction !== EgressRule::DENY) {
            throw new \InvalidArgumentException(sprintf('redu: an egress policy\'s default action is "allow" or "deny", got "%s"', $defaultAction));
        }
        if (!array_is_list($rules)) {
            throw new \InvalidArgumentException('redu: an egress policy\'s rules are a list of EgressRule');
        }
        foreach ($rules as $r) {
            if (!$r instanceof EgressRule) {
                throw new \InvalidArgumentException('redu: an egress policy\'s rules are a list of EgressRule');
            }
        }
    }

    /** Everything allowed: what a sandbox created without egress rules gets. */
    public static function allowAll(): self
    {
        return new self(EgressRule::ALLOW);
    }

    /**
     * The policy as POST /v1/sandboxes takes it ("egress").
     *
     * @return array{default_action: string, rules: list<array<string, mixed>>}
     */
    public function toArray(): array
    {
        return ['default_action' => $this->defaultAction, 'rules' => array_map(static fn (EgressRule $r): array => $r->toArray(), $this->rules)];
    }
}
