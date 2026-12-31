<?php

declare(strict_types=1);

namespace Windwalker\ORM\Test\Entity;

use Windwalker\ORM\Attributes\Column;
use Windwalker\ORM\Attributes\Table;
use Windwalker\ORM\Attributes\UUIDBin;
use Windwalker\ORM\EntityInterface;
use Windwalker\ORM\EntityTrait;

/**
 * The StubUuidBinMap class.
 */
#[Table('uuid_bin_maps', 'uuid_map')]
class StubUuidBinMap implements EntityInterface
{
    use EntityTrait;

    #[Column('owner')]
    #[UUIDBin]
    protected mixed $owner = null;
}
