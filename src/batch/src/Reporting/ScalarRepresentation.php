<?php

declare(strict_types=1);

namespace Yokai\Batch\Reporting;

use JsonSerializable;
use Stringable;
use Yokai\Batch\Warning;

/**
 * Build a short scalar representation of any value, to keep in a {@see Warning} instead of the value itself.
 *
 * - null, booleans, integers and floats are kept as is;
 * - strings are kept, truncated to {@see ScalarRepresentation::STRING_LENGTH} bytes;
 * - arrays and {@see JsonSerializable} objects are encoded in JSON, truncated to {@see ScalarRepresentation::JSON_LENGTH} bytes;
 * - {@see Stringable} objects are cast to string, and truncated like strings;
 * - any other object, or a resource, is replaced by its type: its properties are never read.
 *
 * Strings are made valid UTF-8 (invalid bytes are replaced), and are never truncated in the middle of a character.
 */
final class ScalarRepresentation
{
    /**
     * Maximum length, in bytes, of the representation of a string, or of a {@see Stringable} object.
     */
    public const STRING_LENGTH = 256;

    /**
     * Maximum length, in bytes, of the representation of an array, or of a {@see JsonSerializable} object.
     */
    public const JSON_LENGTH = 1024;

    private const ELLIPSIS = '…';

    /**
     * Build the scalar representation of a value.
     */
    public static function of(mixed $value): string|int|float|bool|null
    {
        if ($value === null || \is_bool($value) || \is_int($value) || \is_float($value)) {
            return $value;
        }

        if (\is_string($value)) {
            return self::truncate(self::utf8($value), self::STRING_LENGTH);
        }

        if (\is_array($value) || $value instanceof JsonSerializable) {
            // With JSON_PARTIAL_OUTPUT_ON_ERROR, what cannot be encoded is replaced, the encoding does not fail
            $json = \json_encode(
                \is_array($value) ? self::withoutObjects($value) : $value,
                \JSON_INVALID_UTF8_SUBSTITUTE | \JSON_PARTIAL_OUTPUT_ON_ERROR
                    | \JSON_UNESCAPED_UNICODE | \JSON_UNESCAPED_SLASHES,
            ) ?: \get_debug_type($value);

            return self::truncate($json, self::JSON_LENGTH);
        }

        if ($value instanceof Stringable) {
            return self::truncate(self::utf8((string)$value), self::STRING_LENGTH);
        }

        return \get_debug_type($value);
    }

    /**
     * Replace the objects and resources of an array (at any depth), so that encoding it never reads an object.
     *
     * @param array<mixed> $values
     *
     * @return array<mixed>
     */
    private static function withoutObjects(array $values): array
    {
        foreach ($values as $key => $value) {
            if (\is_array($value)) {
                $values[$key] = self::withoutObjects($value);
            } elseif (!\is_scalar($value) && $value !== null && !$value instanceof JsonSerializable) {
                $values[$key] = self::of($value);
            }
        }

        return $values;
    }

    private static function utf8(string $value): string
    {
        if (\preg_match('//u', $value) === 1) {
            return $value;
        }

        /** @var string $value json_encode cannot fail on a string with JSON_INVALID_UTF8_SUBSTITUTE */
        $value = \json_decode((string)\json_encode($value, \JSON_INVALID_UTF8_SUBSTITUTE));

        return $value;
    }

    private static function truncate(string $value, int $length): string
    {
        if (\strlen($value) <= $length) {
            return $value;
        }

        $end = $length - \strlen(self::ELLIPSIS);
        // Do not cut a character in two: move back to its first byte
        while ($end > 0 && (\ord($value[$end]) & 0xC0) === 0x80) {
            $end--;
        }

        return \substr($value, 0, $end) . self::ELLIPSIS;
    }
}
