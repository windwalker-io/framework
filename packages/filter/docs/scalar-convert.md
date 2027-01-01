> Draft: to be merged into the official docs.

## Scalar Convert Functions

A set of functions in the `Windwalker\Filter` namespace that convert a mixed value (request input, database value,
config) to a scalar type. The function name tells you how it treats a value it cannot convert cleanly, and every
function takes the value as its first argument, so they work well in callbacks and pipes.

Use them when a plain `(int)` cast would silently turn bad input into `0`.

### Usage

The target types are `int`, `float`, `numeric` (`int|float`), `bool` and `string`.

| Function     | Unable to convert              | Information would be lost |
|--------------|--------------------------------|---------------------------|
| `to_*`       | Throws `ConversionException`   | Converts                  |
| `try_*`      | Returns `null`                 | Converts                  |
| `force_*`    | Returns a fallback value       | Converts                  |
| `safe_*`     | Throws `ConversionException`   | Throws                    |
| `try_safe_*` | Returns `null`                 | Returns `null`            |

```php
use Windwalker\Filter\Exception\ConversionException;

use function Windwalker\Filter\force_int;
use function Windwalker\Filter\safe_int;
use function Windwalker\Filter\to_int;
use function Windwalker\Filter\try_int;
use function Windwalker\Filter\try_safe_int;

to_int('1.9');       // 1
try_safe_int('1.9'); // null
try_int('12abc');    // null
force_int('12abc');  // 12

try {
    safe_int('1.9');
} catch (ConversionException $e) {
    // Unable to convert value of type "string" to int.
}
```

With PHP 8.6 partial function application, they can be chained:

```php
use function Windwalker\Filter\force_int;

$page = $input |> force_int(?) |> clamp(?, 1, 100);
```

### Nullable

`to_*`, `force_*` and `safe_*` accept a `bool $nullable = false` argument. When it is `true`, a `null` input is
returned as `null`. Other values follow the normal rules, so an empty string is still not a number.

```php
to_int(null, nullable: true);     // null
force_int(null, nullable: true);  // null
force_int('abc', nullable: true); // 0
to_int('', nullable: true);       // Throws ConversionException
```

`try_*` and `try_safe_*` already return `null`, so they do not have this argument.

### Blank Values

HTML forms and query strings send empty fields as `''`, which `nullable` does not treat as `null`. Use
`blank_to_null()` first. It returns `null` for `null`, empty strings and whitespace only strings (including
`Stringable` objects), and returns any other value unchanged, such as `0`, `'0'`, `false` or `[]`.

```php
use function Windwalker\Filter\blank_to_null;
use function Windwalker\Filter\to_int;

to_int(blank_to_null(''), nullable: true); // null

// PHP 8.6+
$page = $input |> blank_to_null(...) |> to_int(?, nullable: true);
```

### Default Values

`ifnull($value, $default)` returns `$default` only when the value is `null`. Values like `0`, `''` or `false` are
kept. It is the function form of `??`, so it can be used in a pipe.

```php
use function Windwalker\Filter\blank_to_null;
use function Windwalker\Filter\ifnull;
use function Windwalker\Filter\try_int;

ifnull(try_int('abc'), 1); // 1
ifnull(0, 1);              // 0

// PHP 8.6+
$page = $input |> blank_to_null(...) |> try_int(?) |> ifnull(?, 1) |> clamp(?, 1, 100);
```

### Conversion Matrix

#### `to_*`, `try_*`, `safe_*` and `try_safe_*`

- A value is the result of the conversion.
- `✗` means unable to convert: `to_*` / `safe_*` throw, `try_*` / `try_safe_*` return `null`.
- `†` means the conversion loses information: only `to_*` / `try_*` return the value, the safe versions treat it
  as `✗`.

| Input                   | `int`         | `float`                 | `numeric`               | `bool`    | `string`                |
|-------------------------|---------------|-------------------------|-------------------------|-----------|-------------------------|
| `null`                  | ✗             | ✗                       | ✗                       | ✗         | ✗                       |
| `true`                  | `1`           | `1.0`                   | `1`                     | `true`    | `'1'`                   |
| `false`                 | `0`           | `0.0`                   | `0`                     | `false`   | `'0'`                   |
| `0`                     | `0`           | `0.0`                   | `0`                     | `false`   | `'0'`                   |
| `1`                     | `1`           | `1.0`                   | `1`                     | `true`    | `'1'`                   |
| `2`                     | `2`           | `2.0`                   | `2`                     | `true` †  | `'2'`                   |
| `PHP_INT_MAX`           | `PHP_INT_MAX` | `9.2233720368548E+18` † | `PHP_INT_MAX`           | `true` †  | `'9223372036854775807'` |
| `1.0`                   | `1`           | `1.0`                   | `1.0`                   | `true`    | `'1'`                   |
| `1.9`                   | `1` †         | `1.9`                   | `1.9`                   | `true` †  | `'1.9'`                 |
| `0.1 + 0.2`             | `0` †         | `0.30000000000000004`   | `0.30000000000000004`   | `true` †  | `'0.30000000000000004'` |
| `1e25`                  | ✗             | `1.0E+25`               | `1.0E+25`               | `true` †  | `'1.0E+25'`             |
| `NAN`                   | ✗             | `NAN`                   | `NAN`                   | ✗         | `'NAN'`                 |
| `INF`                   | ✗             | `INF`                   | `INF`                   | `true` †  | `'INF'`                 |
| `''`                    | ✗             | ✗                       | ✗                       | ✗         | `''`                    |
| `'0'`                   | `0`           | `0.0`                   | `0`                     | `false`   | `'0'`                   |
| `'1'`                   | `1`           | `1.0`                   | `1`                     | `true`    | `'1'`                   |
| `'2'`                   | `2`           | `2.0`                   | `2`                     | `true` †  | `'2'`                   |
| `' 12 '`                | `12`          | `12.0`                  | `12`                    | `true` †  | `' 12 '`                |
| `'1.0'`                 | `1`           | `1.0`                   | `1.0`                   | `true` †  | `'1.0'`                 |
| `'1.9'`                 | `1` †         | `1.9`                   | `1.9`                   | `true` †  | `'1.9'`                 |
| `'1e3'`                 | `1000`        | `1000.0`                | `1000.0`                | `true` †  | `'1e3'`                 |
| `'9223372036854775808'` | ✗             | `9.2233720368548E+18` † | `9.2233720368548E+18` † | `true` †  | `'9223372036854775808'` |
| `'1e999'`               | ✗             | ✗                       | ✗                       | ✗         | `'1e999'`               |
| `'1e-999'`              | `0` †         | `0.0` †                 | `0.0` †                 | `false` † | `'1e-999'`              |
| `'12abc'`               | ✗             | ✗                       | ✗                       | ✗         | `'12abc'`               |
| `'abc'`                 | ✗             | ✗                       | ✗                       | ✗         | `'abc'`                 |
| `'true'`                | ✗             | ✗                       | ✗                       | `true`    | `'true'`                |
| `'off'`                 | ✗             | ✗                       | ✗                       | `false`   | `'off'`                 |
| `[]`                    | ✗             | ✗                       | ✗                       | ✗         | ✗                       |
| `[1]`                   | ✗             | ✗                       | ✗                       | ✗         | ✗                       |
| `new stdClass()`        | ✗             | ✗                       | ✗                       | ✗         | ✗                       |
| `Stringable` of `'12'`  | `12`          | `12.0`                  | `12`                    | `true` †  | `'12'`                  |

#### `force_*`

`force_*` returns the same result as `to_*` when `to_*` succeeds. This table only lists the inputs where at least
one `to_*` function does not. `-` means the value is covered by the table above.

| Input                   | `force_int`   | `force_float` | `force_numeric` | `force_bool` | `force_string` |
|-------------------------|---------------|---------------|-----------------|--------------|----------------|
| `null`                  | `0`           | `0.0`         | `0`             | `false`      | `''`           |
| `1e25`                  | `PHP_INT_MAX` | -             | -               | -            | -              |
| `NAN`                   | `0`           | -             | -               | `false`      | -              |
| `INF`                   | `PHP_INT_MAX` | -             | -               | -            | -              |
| `''`                    | `0`           | `0.0`         | `0`             | `false`      | -              |
| `'9223372036854775808'` | `PHP_INT_MAX` | -             | -               | -            | -              |
| `'1e999'`               | `PHP_INT_MAX` | `INF`         | `INF`           | `true`       | -              |
| `'12abc'`               | `12`          | `12.0`        | `12`            | `true`       | -              |
| `'abc'`                 | `0`           | `0.0`         | `0`             | `true`       | -              |
| `'true'` / `'off'`      | `0`           | `0.0`         | `0`             | -            | -              |
| `[]`                    | `0`           | `0.0`         | `0`             | `false`      | `''`           |
| `[1]`                   | `0`           | `0.0`         | `0`             | `true`       | `''`           |
| `new stdClass()`        | `0`           | `0.0`         | `0`             | `true`       | `''`           |

### Behaviors to Know

- **Numbers**: Strings must be numeric as defined by `is_numeric()`. Only `force_int`, `force_float` and
  `force_numeric` read the leading number of a string like `'12abc'`.
- **Integer range**: `force_int` limits out of range values to `PHP_INT_MIN` / `PHP_INT_MAX`.
- **Near the lower limit**: A string slightly below `PHP_INT_MIN`, such as `'-9223372036854775809'`, is rounded to
  `PHP_INT_MIN` by `to_int` / `try_int`. Use `safe_int` to reject it.
- **Booleans**: The accepted keywords are `1`, `true`, `yes`, `on` and `0`, `false`, `no`, `off`, case-insensitive
  and trimmed. `to_bool` also treats any non-zero number as `true`. `safe_bool` only accepts booleans, these
  keywords, and the numbers `0` / `1`.
- **Float strings**: Strings keep the full precision of a float, unlike a `(string)` cast which may return `'0.3'`
  for `0.1 + 0.2`.
- **Safe strings**: `safe_string` and `try_safe_string` behave the same as `to_string` and `try_string`.
- **Float input**: `safe_*` checks the value it receives. Precision already lost when the float was created cannot
  be detected.
