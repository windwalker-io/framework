<?php

declare(strict_types=1);

namespace Windwalker\Database;

/**
 * Explicit markers for the rows that a query affects.
 */
enum RowScope
{
    /**
     * Affect all rows. Pass it as conditions instead of an empty array, which affects nothing.
     */
    case ALL;
}
