<?php

declare(strict_types=1);

namespace Redu\Sandbox\Internal;

/**
 * JSON helpers that keep an object and a list apart (json_decode with associative arrays turns {} into []).
 *
 * @internal
 */
final class Json
{
    /** Whether the bytes are one JSON value. */
    public static function valid(#[\SensitiveParameter] string $bytes): bool
    {
        if (trim($bytes) === '') {
            return false;
        }
        json_decode($bytes, false, 512, JSON_BIGINT_AS_STRING);
        return json_last_error() === JSON_ERROR_NONE;
    }

    /**
     * The bytes as a JSON object, as an array of its fields, or null when they are not one object.
     *
     * @return array<string, mixed>|null
     */
    public static function object(#[\SensitiveParameter] string $bytes): ?array
    {
        if (trim($bytes) === '') {
            return null;
        }
        $v = json_decode($bytes, false, 512, JSON_BIGINT_AS_STRING);
        if (json_last_error() !== JSON_ERROR_NONE || !$v instanceof \stdClass) {
            return null;
        }
        $a = json_decode($bytes, true, 512, JSON_BIGINT_AS_STRING);
        return \is_array($a) ? $a : null;
    }

    /**
     * Encodes a request body: an empty object stays {}. A body that cannot be encoded (a string that is not UTF-8)
     * throws a \JsonException made here, with no previous one: json_encode's own is made while the whole body (an env,
     * a stdin) is an argument of its frame and of this one, and an error tracker records frames' arguments.
     */
    public static function encode(#[\SensitiveParameter] mixed $value): string
    {
        try {
            return json_encode($value, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION | JSON_THROW_ON_ERROR);
        } catch (\JsonException $e) {
            throw new \JsonException($e->getMessage(), $e->getCode());
        }
    }

    /** Whether a decoded JSON value was an object with this field, a non-empty string. */
    public static function hasString(array $m, string $k): bool
    {
        return isset($m[$k]) && \is_string($m[$k]) && $m[$k] !== '';
    }

    /** Whether a decoded value is a JSON object's fields (a list is not one; an empty array is taken as one). */
    public static function isObject(mixed $v): bool
    {
        return \is_array($v) && ($v === [] || !array_is_list($v));
    }
}
