<?php

declare(strict_types=1);

namespace Windwalker\Utilities;

enum Atom
{
    case Default;
    case Main;
    case Root;
    case Empty;
    case Full;
    case None;

    case Null;
    case All;
    case NoAction;
    case Undefined;

    public static function fromSymbol(Symbol $symbol): self
    {
        return match ($symbol->getValue()) {
            '__DEFAULT__' => self::Default,
            '__MAIN__' => self::Main,
            '__ROOT__' => self::Root,
            '__EMPTY__' => self::Empty,
            '__FULL__' => self::Full,
            '__NONE__' => self::None,
            '__ALL__' => self::All,
            '__NOACTION__' => self::NoAction,
            default => self::Undefined,
        };
    }
}
