<?php

declare(strict_types=1);

namespace Redu\Sandbox;

use Redu\Sandbox\Internal\Secret;

/**
 * The credentials of a private image's registry, for one template build (Sandboxes::buildTemplate(registryAuth: ...)):
 *
 *     new Redu\Sandbox\RegistryAuth('my-user', getenv('REGISTRY_TOKEN'))
 *
 * redu uses them for that one build and keeps them nowhere. The password never shows in a dump of this object
 * (var_dump, print_r, var_export, json_encode), and serialize() refuses it.
 */
final readonly class RegistryAuth
{
    public string $username;
    private Secret $password;

    /**
     * @param string $username 1 to 4096 characters
     * @param string $password a password, or an access token where the registry takes one: 1 to 4096 characters
     */
    public function __construct(string $username, #[\SensitiveParameter] string $password)
    {
        if ($username === '' || $password === '') {
            throw new \InvalidArgumentException('redu: registry credentials need a username and a password');
        }
        $this->username = $username;
        $this->password = new Secret($password);
    }

    /**
     * The credentials as a build takes them: give an array or a RegistryAuth. A refusal never repeats the password.
     *
     * @param RegistryAuth|array<string, mixed> $auth
     */
    public static function of(#[\SensitiveParameter] self|array $auth): self
    {
        if ($auth instanceof self) {
            return $auth;
        }
        $u = $auth['username'] ?? null;
        $p = $auth['password'] ?? null;
        if (!\is_string($u) || !\is_string($p) || array_diff(array_keys($auth), ['username', 'password']) !== []) {
            throw new \InvalidArgumentException('redu: registryAuth is a RegistryAuth, or [\'username\' => ..., \'password\' => ...], both strings');
        }
        return new self($u, $p);
    }

    public function password(): string
    {
        return $this->password->reveal();
    }

    /**
     * @internal the body's registry_auth
     *
     * @return array{username: string, password: string}
     */
    public function toArray(): array
    {
        return ['username' => $this->username, 'password' => $this->password->reveal()];
    }

    /** @return array<string, string> */
    public function __debugInfo(): array
    {
        return ['username' => $this->username, 'password' => '[hidden]'];
    }

    /** @return array<string, mixed> */
    public function __serialize(): array
    {
        throw new \LogicException('redu: registry credentials are not serialized');
    }
}
