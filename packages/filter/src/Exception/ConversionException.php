<?php

declare(strict_types=1);

namespace Windwalker\Filter\Exception;

use UnexpectedValueException;

class ConversionException extends UnexpectedValueException
{
    public static function create(mixed $value, string $type): static
    {
        return new static(
            sprintf('Unable to convert value of type "%s" to %s.', get_debug_type($value), $type)
        );
    }
}
