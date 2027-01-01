<?php

declare(strict_types=1);

namespace Windwalker\Filter;

use Stringable;
use Windwalker\Filter\Exception\ConversionException;

/*
 * Scalar convert functions:
 *
 * - to_*       : Throws if the format is unable to convert.
 * - try_*      : Returns NULL if the format is unable to convert.
 * - force_*    : Always returns a value, no matter how much information is lost.
 * - safe_*     : Throws if unable to convert without losing information.
 * - try_safe_* : Returns NULL if unable to convert without losing information.
 *
 * Set `$nullable` of to_*, force_* and safe_* to TRUE to keep a NULL input as NULL.
 */

if (!function_exists('Windwalker\Filter\to_int')) {
    /**
     * Returns `$default` if the value is NULL, which is the pipeable version of `??`.
     *
     * @template T
     * @template D
     *
     * @param  T|null  $value
     * @param  D       $default
     *
     * @return  T|D
     */
    function ifnull(mixed $value, mixed $default): mixed
    {
        return $value ?? $default;
    }

    /**
     * Convert NULL, empty or whitespace only strings to NULL, other values are returned as is.
     */
    function blank_to_null(mixed $value): mixed
    {
        if ((is_string($value) || $value instanceof Stringable) && trim((string) $value) === '') {
            return null;
        }

        return $value;
    }

    /**
     * @return  ($nullable is true ? int|null : int)
     */
    function to_int(mixed $value, bool $nullable = false): ?int
    {
        if ($nullable && $value === null) {
            return null;
        }

        return ScalarParser::int($value) ?? throw ConversionException::create($value, 'int');
    }

    function try_int(mixed $value): ?int
    {
        return ScalarParser::int($value);
    }

    /**
     * @return  ($nullable is true ? int|null : int)
     */
    function force_int(mixed $value, bool $nullable = false): ?int
    {
        if ($nullable && $value === null) {
            return null;
        }

        return ScalarParser::int($value) ?? ScalarParser::forceInt($value);
    }

    /**
     * @return  ($nullable is true ? int|null : int)
     */
    function safe_int(mixed $value, bool $nullable = false): ?int
    {
        if ($nullable && $value === null) {
            return null;
        }

        return ScalarParser::safeInt($value) ?? throw ConversionException::create($value, 'int');
    }

    function try_safe_int(mixed $value): ?int
    {
        return ScalarParser::safeInt($value);
    }

    /**
     * @return  ($nullable is true ? float|null : float)
     */
    function to_float(mixed $value, bool $nullable = false): ?float
    {
        if ($nullable && $value === null) {
            return null;
        }

        return ScalarParser::float($value) ?? throw ConversionException::create($value, 'float');
    }

    function try_float(mixed $value): ?float
    {
        return ScalarParser::float($value);
    }

    /**
     * @return  ($nullable is true ? float|null : float)
     */
    function force_float(mixed $value, bool $nullable = false): ?float
    {
        if ($nullable && $value === null) {
            return null;
        }

        return ScalarParser::float($value) ?? (float) ScalarParser::forceNumeric($value);
    }

    /**
     * @return  ($nullable is true ? float|null : float)
     */
    function safe_float(mixed $value, bool $nullable = false): ?float
    {
        if ($nullable && $value === null) {
            return null;
        }

        return ScalarParser::safeFloat($value) ?? throw ConversionException::create($value, 'float');
    }

    function try_safe_float(mixed $value): ?float
    {
        return ScalarParser::safeFloat($value);
    }

    /**
     * @return  ($nullable is true ? int|float|null : int|float)
     */
    function to_numeric(mixed $value, bool $nullable = false): int|float|null
    {
        if ($nullable && $value === null) {
            return null;
        }

        return ScalarParser::numeric($value) ?? throw ConversionException::create($value, 'numeric');
    }

    function try_numeric(mixed $value): int|float|null
    {
        return ScalarParser::numeric($value);
    }

    /**
     * @return  ($nullable is true ? int|float|null : int|float)
     */
    function force_numeric(mixed $value, bool $nullable = false): int|float|null
    {
        if ($nullable && $value === null) {
            return null;
        }

        return ScalarParser::forceNumeric($value);
    }

    /**
     * @return  ($nullable is true ? int|float|null : int|float)
     */
    function safe_numeric(mixed $value, bool $nullable = false): int|float|null
    {
        if ($nullable && $value === null) {
            return null;
        }

        return ScalarParser::safeNumeric($value) ?? throw ConversionException::create($value, 'numeric');
    }

    function try_safe_numeric(mixed $value): int|float|null
    {
        return ScalarParser::safeNumeric($value);
    }

    /**
     * @return  ($nullable is true ? bool|null : bool)
     */
    function to_bool(mixed $value, bool $nullable = false): ?bool
    {
        if ($nullable && $value === null) {
            return null;
        }

        return ScalarParser::bool($value) ?? throw ConversionException::create($value, 'bool');
    }

    function try_bool(mixed $value): ?bool
    {
        return ScalarParser::bool($value);
    }

    /**
     * @return  ($nullable is true ? bool|null : bool)
     */
    function force_bool(mixed $value, bool $nullable = false): ?bool
    {
        if ($nullable && $value === null) {
            return null;
        }

        // Casting NAN to bool emits warning since PHP 8.5
        return ScalarParser::bool($value) ?? (is_float($value) ? false : (bool) $value);
    }

    /**
     * @return  ($nullable is true ? bool|null : bool)
     */
    function safe_bool(mixed $value, bool $nullable = false): ?bool
    {
        if ($nullable && $value === null) {
            return null;
        }

        return ScalarParser::safeBool($value) ?? throw ConversionException::create($value, 'bool');
    }

    function try_safe_bool(mixed $value): ?bool
    {
        return ScalarParser::safeBool($value);
    }

    /**
     * @return  ($nullable is true ? string|null : string)
     */
    function to_string(mixed $value, bool $nullable = false): ?string
    {
        if ($nullable && $value === null) {
            return null;
        }

        return ScalarParser::string($value) ?? throw ConversionException::create($value, 'string');
    }

    function try_string(mixed $value): ?string
    {
        return ScalarParser::string($value);
    }

    /**
     * @return  ($nullable is true ? string|null : string)
     */
    function force_string(mixed $value, bool $nullable = false): ?string
    {
        if ($nullable && $value === null) {
            return null;
        }

        return ScalarParser::string($value) ?? '';
    }

    // Converting to string never loses precision, so the safe versions behave the same as to_/try_.

    /**
     * @return  ($nullable is true ? string|null : string)
     */
    function safe_string(mixed $value, bool $nullable = false): ?string
    {
        return to_string($value, $nullable);
    }

    function try_safe_string(mixed $value): ?string
    {
        return try_string($value);
    }
}
