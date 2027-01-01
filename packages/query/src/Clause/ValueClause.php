<?php

declare(strict_types=1);

namespace Windwalker\Query\Clause;

use BcMath\Number;
use Windwalker\Query\Query;
use Windwalker\Utilities\TypeCast;
use Windwalker\Utilities\Wrapper\RawWrapper;

use function Windwalker\unwrap_enum;

/**
 * The ValueClause class.
 *
 * @internal
 */
class ValueClause implements ClauseInterface
{
    public static ?\Closure $idHandler = null;

    /**
     * @var  string|mixed|Query
     */
    protected mixed $value;

    /**
     * @var  string|null
     */
    public protected(set) ?string $prefix = 'wqp__';

    public int $id {
        get => $this->id ??= $this->getId();
    }

    /**
     * AsClause constructor.
     *
     * @param  string|Query|RawWrapper  $value
     */
    public function __construct(mixed $value)
    {
        // $this->id = ++static::$serial;
        $value = unwrap_enum($value);

        // Keep the numeric string if int or float will lose the precision.
        if ($value instanceof Number) {
            $value = TypeCast::toNumberOrString($value->value);
        }

        $this->value = $value;
    }

    public function __toString(): string
    {
        $value = $this->value;

        if ($value instanceof RawWrapper) {
            return (string) $value();
        }

        if ($value instanceof Query) {
            return '(' . $value . ')';
        }

        return $this->getPlaceholder();
    }

    public function getPlaceholder(): string
    {
        return $this->prefix ? ':' . $this->prefix . $this->id : '?';
    }

    /**
     * Method to get property Column
     *
     * @return  mixed
     *
     * @since  __DEPLOY_VERSION__
     */
    public function &getValue(): mixed
    {
        return $this->value;
    }

    /**
     * Method to set property column
     *
     * @param  mixed  $value
     *
     * @return  static  Return self to support chaining.
     *
     * @codeCoverageIgnore
     */
    public function value(mixed $value): static
    {
        $this->value = $value;

        return $this;
    }

    /**
     * @codeCoverageIgnore
     */
    public function setPrefix(?string $prefix): static
    {
        $this->prefix = $prefix;

        return $this;
    }

    protected function getId(): int
    {
        if (static::$idHandler) {
            return (static::$idHandler)();
        }

        return spl_object_id($this);
    }
}
