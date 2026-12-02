<?php

declare(strict_types=1);

namespace Redu\Sandbox;

use Redu\Sandbox\Internal\Secret;

/**
 * One secret bound to hosts, for a create (Sandboxes::create(secrets: ...)) or Sandboxes::setSecrets():
 *
 *     new Redu\Sandbox\SecretInput('OPENAI_API_KEY', getenv('OPENAI_API_KEY'), ['api.openai.com'])
 *
 * The sandbox sees a placeholder in that env variable, and the platform puts the real value into requests to those
 * hosts only, so code in the sandbox never reads it. A value is never shown back: it lives in the sandbox's own memory,
 * and to keep the sandbox through the platform's maintenance (an update or a planned restart) it is written into the
 * sandbox's saved state on the server it runs on, readable by the platform only, and removed when the sandbox is brought
 * back. The value never shows in a dump of this object (var_dump, print_r, var_export, json_encode), serialize() refuses
 * it, and no error of this client repeats it.
 *
 * The client checks only the types. What a name, a value and a host may be is redu's to check: 400 validation_error,
 * with the field's path (never the value) in $details.
 */
final readonly class SecretInput
{
    /** The env variable it is placed in: capitals, digits and _, not starting with a digit, at most 64. */
    public string $name;
    /** @var list<string> 1 to 16 host names it may be sent to, such as api.openai.com: no wildcards, no addresses */
    public array $hosts;
    private Secret $value;

    /**
     * @param string $value 1 to 8192 printable ASCII characters
     * @param list<string> $hosts
     */
    public function __construct(string $name, #[\SensitiveParameter] string $value, array $hosts)
    {
        if (!array_is_list($hosts) || array_filter($hosts, static fn (mixed $h): bool => !\is_string($h)) !== []) {
            throw new \InvalidArgumentException("redu: secret $name's hosts are a list of host names (strings)");
        }
        $this->name = $name;
        $this->hosts = $hosts;
        $this->value = new Secret($value);
    }

    /**
     * A secret as a body takes it, from a SecretInput or ['name' => ..., 'value' => ..., 'hosts' => [...]]. A refusal
     * names the secret by its place and name, never its value.
     *
     * @param SecretInput|array<string, mixed>|mixed $s
     */
    public static function of(#[\SensitiveParameter] mixed $s, int $i): self
    {
        if ($s instanceof self) {
            return $s;
        }
        $name = \is_array($s) && \is_string($s['name'] ?? null) ? $s['name'] : null;
        $what = $name === null ? "secrets[$i]" : "secrets[$i] ($name)";
        $hosts = \is_array($s) ? ($s['hosts'] ?? null) : null;
        if (!\is_array($s) || $name === null || !\is_string($s['value'] ?? null) || !\is_array($hosts) || !array_is_list($hosts)
            || array_filter($hosts, static fn (mixed $h): bool => !\is_string($h)) !== []
            || array_diff(array_keys($s), ['name', 'value', 'hosts']) !== []) {
            throw new \InvalidArgumentException("redu: $what is a SecretInput, or ['name' => ..., 'value' => ..., 'hosts' => [...]]: name and value strings, hosts a list of host names");
        }
        return new self($name, $s['value'], $hosts);
    }

    /**
     * @internal one of the body's secrets
     *
     * @return array{name: string, value: string, hosts: list<string>}
     */
    public function toArray(): array
    {
        return ['name' => $this->name, 'value' => $this->value->reveal(), 'hosts' => $this->hosts];
    }

    /** @return array<string, mixed> */
    public function __debugInfo(): array
    {
        return ['name' => $this->name, 'value' => '[hidden]', 'hosts' => $this->hosts];
    }

    /** @return array<string, mixed> */
    public function __serialize(): array
    {
        throw new \LogicException('redu: a secret is not serialized');
    }
}
