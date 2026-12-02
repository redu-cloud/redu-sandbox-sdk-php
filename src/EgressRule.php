<?php

declare(strict_types=1);

namespace Redu\Sandbox;

use Redu\Sandbox\Internal\Fields;

/**
 * One egress rule of a sandbox: its action for the connections it matches, by $hosts or by $cidrs (not both), with
 * $ports or without, or by $ports alone. Made with allow() or deny():
 *
 *     Redu\Sandbox\EgressRule::allow(hosts: ['pypi.org', '*.pythonhosted.org'], ports: [443])
 *     Redu\Sandbox\EgressRule::deny(cidrs: ['192.0.2.0/24'])
 *
 * The client checks only the types. What a name, a network or a port may be, and the limits (32 rules, 256 names
 * and 128 networks in all, 32 ports a rule), are redu's to check: 400 validation_error, with the field's path in
 * $details. redu answers the rules normalized: names lowercased, networks canonical, "443-443" as 443.
 */
final readonly class EgressRule
{
    /** The two actions, of a rule and of a policy's default. */
    public const ALLOW = 'allow';
    public const DENY = 'deny';

    /**
     * @param string $action ALLOW or DENY
     * @param list<string>|null $hosts exact names ("pypi.org"), or "*.example.com" for every name under it (not
     *                                 example.com itself), matched against the name a TLS or HTTP connection carries
     * @param list<string>|null $cidrs IPv4 networks ("198.51.100.0/24"; a bare address is one host)
     * @param list<int|string>|null $ports TCP ports: 443, or a range "8000-8999"
     */
    private function __construct(
        public string $action,
        public ?array $hosts,
        public ?array $cidrs,
        public ?array $ports,
    ) {
    }

    /**
     * A rule that allows the connections it matches.
     *
     * @param list<string>|null $hosts
     * @param list<string>|null $cidrs
     * @param list<int|string>|null $ports
     */
    public static function allow(?array $hosts = null, ?array $cidrs = null, ?array $ports = null): self
    {
        return self::checked(self::ALLOW, $hosts, $cidrs, $ports);
    }

    /**
     * A rule that denies the connections it matches.
     *
     * @param list<string>|null $hosts
     * @param list<string>|null $cidrs
     * @param list<int|string>|null $ports
     */
    public static function deny(?array $hosts = null, ?array $cidrs = null, ?array $ports = null): self
    {
        return self::checked(self::DENY, $hosts, $cidrs, $ports);
    }

    /**
     * A rule as redu answers it in a sandbox's egress: its types checked (a wrong one is unexpected_answer), its
     * values as redu sent them.
     *
     * @internal
     *
     * @param array<string, mixed> $data
     */
    public static function fromJson(array $data): self
    {
        $f = new Fields($data);
        $ports = $f->optList('ports');
        foreach ($ports ?? [] as $p) {
            if (!\is_int($p) && !\is_string($p)) {
                throw new \UnexpectedValueException('field ports is not a list of ports');
            }
        }
        return new self($f->str('action'), $f->optStrings('hosts'), $f->optStrings('cidrs'), $ports);
    }

    /**
     * The rule as POST /v1/sandboxes takes it: only the fields given.
     *
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        $out = ['action' => $this->action];
        if ($this->hosts !== null) {
            $out['hosts'] = $this->hosts;
        }
        if ($this->cidrs !== null) {
            $out['cidrs'] = $this->cidrs;
        }
        if ($this->ports !== null) {
            $out['ports'] = $this->ports;
        }
        return $out;
    }

    /**
     * @param list<string>|null $hosts
     * @param list<string>|null $cidrs
     * @param list<int|string>|null $ports
     */
    private static function checked(string $action, ?array $hosts, ?array $cidrs, ?array $ports): self
    {
        foreach (['hosts' => $hosts, 'cidrs' => $cidrs] as $what => $list) {
            if ($list === null) {
                continue;
            }
            if (!array_is_list($list)) {
                throw new \InvalidArgumentException("redu: an egress rule's $what is a list of strings");
            }
            foreach ($list as $v) {
                if (!\is_string($v)) {
                    throw new \InvalidArgumentException("redu: an egress rule's $what is a list of strings");
                }
            }
        }
        if ($ports !== null) {
            if (!array_is_list($ports)) {
                throw new \InvalidArgumentException('redu: an egress rule\'s ports is a list of ports (443) or ranges ("8000-8999")');
            }
            foreach ($ports as $p) {
                if (!\is_int($p) && !\is_string($p)) {
                    throw new \InvalidArgumentException('redu: an egress rule\'s ports is a list of ports (443) or ranges ("8000-8999")');
                }
            }
        }
        return new self($action, $hosts, $cidrs, $ports);
    }
}
