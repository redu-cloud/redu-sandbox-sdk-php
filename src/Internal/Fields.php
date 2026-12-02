<?php

declare(strict_types=1);

namespace Redu\Sandbox\Internal;

/**
 * Reads the fields of a decoded JSON object, leniently about a missing field and strictly about a wrong type:
 * a field of the wrong type throws \UnexpectedValueException, which the client turns into unexpected_answer.
 * Numbers that can carry a fraction (durations, money) are read as floats whether redu sent 12 or 12.5.
 *
 * @internal
 */
final class Fields
{
    /** @param array<string, mixed> $m */
    public function __construct(#[\SensitiveParameter] private readonly array $m)
    {
    }

    private function bad(string $k, string $want): \UnexpectedValueException
    {
        return new \UnexpectedValueException("field $k is not $want");
    }

    /** A string, "" when missing or null. */
    public function str(string $k): string
    {
        return $this->optStr($k) ?? '';
    }

    public function optStr(string $k): ?string
    {
        $v = $this->m[$k] ?? null;
        if ($v === null || \is_string($v)) {
            return $v;
        }
        throw $this->bad($k, 'a string');
    }

    /** A string that has to be there and not be empty. */
    public function requiredStr(string $k): string
    {
        $v = $this->optStr($k);
        if ($v === null || $v === '') {
            throw $this->bad($k, 'a non-empty string');
        }
        return $v;
    }

    public function int(string $k): int
    {
        return $this->optInt($k) ?? 0;
    }

    public function optInt(string $k): ?int
    {
        $v = $this->m[$k] ?? null;
        if ($v === null || \is_int($v)) {
            return $v;
        }
        if (\is_float($v) && floor($v) === $v && abs($v) < 9.0e15) {
            return (int) $v;
        }
        throw $this->bad($k, 'a whole number');
    }

    public function optFloat(string $k): ?float
    {
        $v = $this->m[$k] ?? null;
        if ($v === null) {
            return null;
        }
        if (\is_int($v) || \is_float($v)) {
            return (float) $v;
        }
        throw $this->bad($k, 'a number');
    }

    public function float(string $k): float
    {
        return $this->optFloat($k) ?? 0.0;
    }

    /** A boolean, false when missing or null. */
    public function bool(string $k): bool
    {
        return $this->optBool($k) ?? false;
    }

    /** A boolean, or null when missing or null: an answer that says nothing is not read as false. */
    public function optBool(string $k): ?bool
    {
        $v = $this->m[$k] ?? null;
        if ($v === null || \is_bool($v)) {
            return $v;
        }
        throw $this->bad($k, 'a boolean');
    }

    /**
     * A nested object, or null when missing or null.
     *
     * @return array<string, mixed>|null
     */
    public function optObject(string $k): ?array
    {
        $v = $this->m[$k] ?? null;
        if ($v === null) {
            return null;
        }
        if (Json::isObject($v)) {
            return $v;
        }
        throw $this->bad($k, 'an object');
    }

    /**
     * A list, or null when missing or null.
     *
     * @return list<mixed>|null
     */
    public function optList(string $k): ?array
    {
        $v = $this->m[$k] ?? null;
        if ($v === null) {
            return null;
        }
        if (!\is_array($v) || !array_is_list($v)) {
            throw $this->bad($k, 'a list');
        }
        return $v;
    }

    /**
     * A list of strings, or null when missing or null.
     *
     * @return list<string>|null
     */
    public function optStrings(string $k): ?array
    {
        $v = $this->optList($k);
        foreach ($v ?? [] as $item) {
            if (!\is_string($item)) {
                throw $this->bad($k, 'a list of strings');
            }
        }
        return $v;
    }

    /**
     * A list of objects, [] when missing or null.
     *
     * @return list<array<string, mixed>>
     */
    public function objects(string $k): array
    {
        $v = $this->m[$k] ?? null;
        if ($v === null) {
            return [];
        }
        if (!\is_array($v) || !array_is_list($v)) {
            throw $this->bad($k, 'a list');
        }
        foreach ($v as $item) {
            if (!Json::isObject($item)) {
                throw $this->bad($k, 'a list of objects');
            }
        }
        return $v;
    }
}
