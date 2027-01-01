<?php

declare(strict_types=1);

namespace Windwalker\Filter\Test;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Windwalker\Filter\Exception\ConversionException;

use function Windwalker\Filter\blank_to_null;
use function Windwalker\Filter\force_bool;
use function Windwalker\Filter\force_int;
use function Windwalker\Filter\force_numeric;
use function Windwalker\Filter\force_string;
use function Windwalker\Filter\ifnull;
use function Windwalker\Filter\safe_int;
use function Windwalker\Filter\to_int;
use function Windwalker\Filter\to_string;
use function Windwalker\Filter\try_bool;
use function Windwalker\Filter\try_int;
use function Windwalker\Filter\try_numeric;
use function Windwalker\Filter\try_safe_bool;
use function Windwalker\Filter\try_safe_float;
use function Windwalker\Filter\try_safe_int;
use function Windwalker\Filter\try_safe_numeric;

class ScalarFunctionsTest extends TestCase
{
    #[DataProvider('intProvider')]
    public function testInt(mixed $value, ?int $try, ?int $safe, int $force): void
    {
        self::assertSame($try, try_int($value));
        self::assertSame($safe, try_safe_int($value));
        self::assertSame($force, force_int($value));
    }

    public static function intProvider(): array
    {
        return [
            'int string' => [' 12 ', 12, 12, 12],
            'decimal zero' => ['12.0', 12, 12, 12],
            'fraction' => ['1.9', 1, null, 1],
            'hidden fraction' => ['1.00000000000000000001', 1, null, 1],
            'max int' => [(string) PHP_INT_MAX, PHP_INT_MAX, PHP_INT_MAX, PHP_INT_MAX],
            'overflow' => ['9223372036854775808', null, null, PHP_INT_MAX],
            'underflow rounded into range' => ['-9223372036854775809', PHP_INT_MIN, null, PHP_INT_MIN],
            'INF' => [INF, null, null, PHP_INT_MAX],
            'NAN' => [NAN, null, null, 0],
            'junk suffix' => ['12abc', null, null, 12],
            'junk' => ['abc', null, null, 0],
            'empty' => ['', null, null, 0],
            'null' => [null, null, null, 0],
            'array' => [[1], null, null, 0],
            'bool' => [true, 1, 1, 1],
        ];
    }

    public function testThrows(): void
    {
        $this->expectException(ConversionException::class);

        to_int('abc');
    }

    public function testSafeThrows(): void
    {
        $this->expectException(ConversionException::class);

        safe_int(1.5);
    }

    public function testNullable(): void
    {
        self::assertNull(to_int(null, nullable: true));
        self::assertNull(safe_int(null, nullable: true));
        self::assertNull(force_int(null, nullable: true));
        self::assertSame(0, force_int('abc', nullable: true));

        $this->expectException(ConversionException::class);

        to_int('', nullable: true);
    }

    public function testIfNull(): void
    {
        self::assertSame(1, ifnull(null, 1));
        self::assertSame(0, ifnull(0, 1));
        self::assertSame('', ifnull('', 'a'));
        self::assertFalse(ifnull(false, true));
    }

    public function testBlankToNull(): void
    {
        self::assertNull(blank_to_null(" \t\n"));
        self::assertSame('0', blank_to_null('0'));
        self::assertSame(' a ', blank_to_null(' a '));
        self::assertFalse(blank_to_null(false));
        self::assertSame([], blank_to_null([]));
    }

    public function testFloatAndNumeric(): void
    {
        self::assertSame(0.1, try_safe_float('0.10'));
        self::assertNull(try_safe_float('0.1000000000000000000001'));
        self::assertNull(try_safe_float('1e-999'));
        self::assertNull(try_safe_float(PHP_INT_MAX));
        self::assertSame(1.0e25, try_safe_numeric('1e25'));
        self::assertNull(try_safe_numeric('9223372036854775809'));
        self::assertNull(try_numeric('1e999'));
        self::assertSame(-1.5, force_numeric('-1.5px'));
    }

    public function testBool(): void
    {
        self::assertFalse(try_bool('off'));
        self::assertTrue(try_bool('2'));
        self::assertNull(try_safe_bool('2'));
        self::assertNull(try_bool(''));
        self::assertTrue(force_bool('abc'));
        self::assertFalse(force_bool(NAN));
    }

    public function testString(): void
    {
        self::assertSame('0.30000000000000004', to_string(0.1 + 0.2));
        self::assertSame('1', to_string(1.0));
        self::assertSame('0', to_string(false));
        self::assertSame('', force_string(['a']));
    }
}
