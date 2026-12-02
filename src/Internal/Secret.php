<?php

declare(strict_types=1);

namespace Redu\Sandbox\Internal;

/**
 * A value kept out of every dump: var_dump, print_r, var_export, json_encode, serialize and string casts of the
 * object that holds it show nothing of it. It is held inside a closure, which var_export prints empty and
 * serialize refuses; the classes that hold one give their own __debugInfo and __serialize.
 *
 * @internal
 */
final class Secret
{
    private readonly \Closure $value;

    public function __construct(#[\SensitiveParameter] string $value)
    {
        $this->value = static fn (): string => $value;
    }

    public function reveal(): string
    {
        return ($this->value)();
    }

    public function __toString(): string
    {
        return '[hidden]';
    }

    /** @return array<string, string> */
    public function __debugInfo(): array
    {
        return ['value' => '[hidden]'];
    }

    /** @return array<string, string> */
    public function __serialize(): array
    {
        throw new \LogicException('redu: a secret is not serialized');
    }
}
