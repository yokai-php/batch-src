<?php

declare(strict_types=1);

namespace Yokai\Batch\Reporting;

use BackedEnum;
use DateTimeInterface;
use JsonSerializable;
use Stringable;
use Throwable;
use UnitEnum;
use Yokai\Batch\Warning;

/**
 * Build a short scalar representation of any value, to keep in a {@see Warning} instead of the value itself.
 *
 * - null, booleans, integers and floats are kept as is;
 * - strings are kept, truncated to {@see ScalarRepresentation::STRING_LENGTH} bytes;
 * - arrays and {@see JsonSerializable} objects are encoded in JSON, truncated to {@see ScalarRepresentation::JSON_LENGTH} bytes,
 *   the objects they contain being replaced by their representation (up to {@see ScalarRepresentation::MAX_DEPTH} levels);
 * - dates are formatted ({@see DateTimeInterface::ATOM}), backed enums are replaced by their value,
 *   other enums by their name ("Suit::Hearts");
 * - {@see Stringable} objects are cast to string, and truncated like strings;
 * - any other object, or a resource, is replaced by its type: its properties are never read.
 *
 * An object that throws while it is cast to string or serialized in JSON is replaced by its type.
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

    /**
     * Maximum depth of the arrays that are represented, deeper arrays are replaced by their type.
     */
    public const MAX_DEPTH = 512;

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
            return self::string($value);
        }

        if (\is_array($value) || $value instanceof JsonSerializable) {
            try {
                $normalized = self::normalize($value, 0);
            } catch (Throwable) {
                return \get_debug_type($value);
            }

            // With JSON_PARTIAL_OUTPUT_ON_ERROR, what cannot be encoded is replaced, the encoding does not fail
            $json = \json_encode(
                $normalized,
                \JSON_INVALID_UTF8_SUBSTITUTE | \JSON_PARTIAL_OUTPUT_ON_ERROR
                    | \JSON_UNESCAPED_UNICODE | \JSON_UNESCAPED_SLASHES,
            ) ?: \get_debug_type($value);

            return self::truncate($json, self::JSON_LENGTH);
        }

        if ($value instanceof DateTimeInterface) {
            return $value->format(DateTimeInterface::ATOM);
        }

        if ($value instanceof BackedEnum) {
            return \is_string($value->value) ? self::string($value->value) : $value->value;
        }

        if ($value instanceof UnitEnum) {
            return $value::class . '::' . $value->name;
        }

        if ($value instanceof Stringable) {
            try {
                return self::string((string)$value);
            } catch (Throwable) {
                return \get_debug_type($value);
            }
        }

        return \get_debug_type($value);
    }

    /**
     * Make a string valid UTF-8 (invalid bytes are replaced), and truncate it to a length in bytes,
     * without cutting a character in two.
     */
    public static function string(string $value, int $length = self::STRING_LENGTH): string
    {
        return self::truncate(self::utf8($value), $length);
    }

    /**
     * Replace the objects and resources of a value (at any depth), so that encoding it never reads an object.
     * Arrays are copied, never changed: an array that references itself is not altered.
     *
     * @throws Throwable When {@see JsonSerializable::jsonSerialize()} throws
     */
    private static function normalize(mixed $value, int $depth): mixed
    {
        if ($value instanceof JsonSerializable) {
            $value = $value->jsonSerialize();
        }

        if (\is_array($value)) {
            if ($depth >= self::MAX_DEPTH) {
                return \get_debug_type($value);
            }

            $normalized = [];
            foreach ($value as $key => $item) {
                $normalized[$key] = self::normalize($item, $depth + 1);
            }

            return $normalized;
        }

        if ($value instanceof JsonSerializable) {
            // jsonSerialize() returned another object to serialize
            return $depth >= self::MAX_DEPTH ? \get_debug_type($value) : self::normalize($value, $depth + 1);
        }

        // Scalars are encoded as they are, objects and resources are replaced by their representation
        return \is_scalar($value) || $value === null ? $value : self::of($value);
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
