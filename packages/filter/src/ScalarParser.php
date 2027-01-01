<?php

declare(strict_types=1);

namespace Windwalker\Filter;

use Stringable;

/**
 * The parsing logic behind the scalar convert functions. All methods return NULL if unable to convert.
 *
 * @internal
 */
class ScalarParser
{
    // 2 ** 63 as float, the first value above PHP_INT_MAX.
    protected const float INT_LIMIT = 9223372036854775808.0;

    public static function int(mixed $value): ?int
    {
        $number = static::numeric($value);

        if (is_float($number)) {
            return static::isIntRange($number) ? (int) $number : null;
        }

        return $number;
    }

    public static function float(mixed $value): ?float
    {
        $number = static::numeric($value);

        return $number === null ? null : (float) $number;
    }

    public static function numeric(mixed $value): int|float|null
    {
        if (is_int($value) || is_float($value)) {
            return $value;
        }

        if (is_bool($value)) {
            return (int) $value;
        }

        if ($value instanceof Stringable) {
            $value = (string) $value;
        }

        if (!is_string($value) || !is_numeric($value)) {
            return null;
        }

        $number = $value + 0;

        // Reject overflow like "1e999"
        return is_int($number) || is_finite($number) ? $number : null;
    }

    public static function bool(mixed $value): ?bool
    {
        if (is_bool($value)) {
            return $value;
        }

        if ($value instanceof Stringable) {
            $value = (string) $value;
        }

        if (is_string($value) && ($keyword = static::boolKeyword($value)) !== null) {
            return $keyword;
        }

        $number = static::numeric($value);

        if ($number === null || (is_float($number) && is_nan($number))) {
            return null;
        }

        return (float) $number !== 0.0;
    }

    public static function string(mixed $value): ?string
    {
        if (is_string($value) || $value instanceof Stringable || is_int($value)) {
            return (string) $value;
        }

        if (is_float($value)) {
            // (string) cast follows `precision` ini and may drop digits, var_export() will not.
            $string = var_export($value, true);

            return str_ends_with($string, '.0') ? substr($string, 0, -2) : $string;
        }

        if (is_bool($value)) {
            return $value ? '1' : '0';
        }

        return null;
    }

    public static function safeInt(mixed $value): ?int
    {
        if (is_float($value)) {
            return static::isIntRange($value) && floor($value) === $value ? (int) $value : null;
        }

        $int = static::int($value);

        if ($int === null || is_int($value) || is_bool($value)) {
            return $int;
        }

        return static::isSameDecimal((string) $value, (string) $int) ? $int : null;
    }

    public static function safeFloat(mixed $value): ?float
    {
        if (is_float($value)) {
            return $value;
        }

        $number = static::safeNumeric($value);

        if (!is_int($number)) {
            return $number;
        }

        $float = (float) $number;

        return static::isIntRange($float) && (int) $float === $number ? $float : null;
    }

    public static function safeNumeric(mixed $value): int|float|null
    {
        $number = static::numeric($value);

        if ($number === null || is_int($value) || is_float($value) || is_bool($value)) {
            return $number;
        }

        return static::isSameDecimal((string) $value, (string) static::string($number)) ? $number : null;
    }

    public static function safeBool(mixed $value): ?bool
    {
        if (is_bool($value)) {
            return $value;
        }

        if (is_int($value) || is_float($value)) {
            return match ((float) $value) {
                1.0 => true,
                0.0 => false,
                default => null,
            };
        }

        if (is_string($value) || $value instanceof Stringable) {
            return static::boolKeyword((string) $value);
        }

        return null;
    }

    public static function forceNumeric(mixed $value): int|float
    {
        $number = static::numeric($value);

        if ($number !== null) {
            return $number;
        }

        if (
            (is_string($value) || $value instanceof Stringable)
            && preg_match('/^\s*[+-]?(?:\d+(?:\.\d*)?|\.\d+)(?:[eE][+-]?\d+)?/', (string) $value, $matches)
        ) {
            return $matches[0] + 0;
        }

        return 0;
    }

    /**
     * Out of range values will be limited to PHP_INT_MIN / PHP_INT_MAX, and NAN will be 0.
     */
    public static function forceInt(mixed $value): int
    {
        $number = static::forceNumeric($value);

        if (is_int($number)) {
            return $number;
        }

        if (is_nan($number)) {
            return 0;
        }

        if (static::isIntRange($number)) {
            return (int) $number;
        }

        return $number > 0 ? PHP_INT_MAX : PHP_INT_MIN;
    }

    protected static function boolKeyword(string $value): ?bool
    {
        return match (strtolower(trim($value))) {
            '1', 'true', 'yes', 'on' => true,
            '0', 'false', 'no', 'off' => false,
            default => null,
        };
    }

    protected static function isIntRange(float $value): bool
    {
        // NAN and INF will be FALSE
        return $value >= PHP_INT_MIN && $value < static::INT_LIMIT;
    }

    protected static function isSameDecimal(string $a, string $b): bool
    {
        return static::normalizeDecimal($a) === static::normalizeDecimal($b);
    }

    /**
     * Normalize a numeric string so that "+01.50" and "1.5e0" are comparable without float precision loss.
     */
    protected static function normalizeDecimal(string $value): string
    {
        preg_match('/^([+-]?)(\d*)(?:\.(\d*))?(?:[eE]([+-]?\d+))?$/', trim($value), $matches);

        $fraction = $matches[3] ?? '';
        $digits = ltrim(($matches[2] ?? '') . $fraction, '0');
        $significant = rtrim($digits, '0');

        if ($significant === '') {
            return '0';
        }

        $exponent = (int) ($matches[4] ?? 0) - strlen($fraction) + strlen($digits) - strlen($significant);
        $sign = ($matches[1] ?? '') === '-' ? '-' : '';

        return $sign . $significant . 'e' . $exponent;
    }
}
