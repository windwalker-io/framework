<?php

declare(strict_types=1);

namespace Windwalker\Utilities;

/**
 * The Symbol class.
 *
 * @method  static  self  default()
 * @method  static  self  main()
 * @method  static  self  root()
 * @method  static  self  empty()
 * @method  static  self  full()
 * @method  static  self  none()
 * @method  static  self  all()
 * @method  static  self  noAction()
 */
class Symbol
{
    public const Atom DEFAULT = Atom::Default;
    public const Atom MAIN = Atom::Main;
    public const Atom ROOT = Atom::Root;
    public const Atom EMPTY = Atom::Empty;
    public const Atom FULL = Atom::Full;
    public const Atom NONE = Atom::None;
    public const Atom NULL = Atom::Null;
    public const Atom ALL = Atom::All;
    public const Atom NO_ACTION = Atom::NoAction;
    public const Atom UNDEFINED = Atom::Undefined;

    protected static array $instances = [];

    /**
     * Symbol constructor.
     *
     * @param  string  $value
     *
     * @deprecated  Use `Symbol::XXX` const instead.
     */
    public function __construct(protected readonly string $value) {}

    /**
     * @deprecated  Use `Symbol::XXX` const instead.
     */
    private static function wrapValue(string $value): string
    {
        return '__' . strtoupper($value) . '__';
    }

    /**
     * @deprecated  Use `Symbol::XXX` const instead.
     */
    public static function create(string $value): static
    {
        return static::$instances[$value] ??= new static($value);
    }

    /**
     * @deprecated  Use `Symbol::XXX === Symbol::YYY` const instead.
     */
    public function is(mixed $value): bool
    {
        return $this->equals($value);
    }

    /**
     * @deprecated  Use `Symbol::XXX === Symbol::YYY` const instead.
     */
    public function equals(mixed $value): bool
    {
        if ($value instanceof static) {
            $value = $value->getValue();
        }

        return $this->value === $value;
    }

    /**
     * @deprecated  Use `Symbol::XXX === Symbol::YYY` const instead.
     */
    public static function same(self $symbol1, self $symbol2): bool
    {
        return $symbol1 === $symbol2;
    }

    /**
     * @return  string
     *
     * @codeCoverageIgnore
     *
     * @deprecated  Use `Symbol::XXX` const instead.
     */
    public function getValue(): string
    {
        return $this->value;
    }

    public static function __callStatic(string $name, array $args): static
    {
        return static::create(static::wrapValue($name));
    }
}
