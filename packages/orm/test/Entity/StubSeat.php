<?php

declare(strict_types=1);

namespace Windwalker\ORM\Test\Entity;

use Ramsey\Uuid\UuidInterface;
use Windwalker\ORM\Attributes\Cast;
use Windwalker\ORM\Attributes\Column;
use Windwalker\ORM\Attributes\PK;
use Windwalker\ORM\Attributes\Table;
use Windwalker\ORM\Attributes\UUIDBin;
use Windwalker\ORM\Cast\UuidBinCast;

/**
 * The StubSeat class, used by the sync() and updateOne() tests of EntityMapperTest for a composite key
 * with a binary UUID and a number that can be 0, and for a required binary UUID beside the key.
 * Can be removed with these tests.
 */
#[Table('seats')]
class StubSeat
{
    #[Column('room_id'), PK, UUIDBin]
    public UuidInterface|string|null $roomId = null;

    #[Column('number'), PK]
    public int $number = 0;

    #[Column('area')]
    public ?string $area = null;

    #[Column('guest')]
    public ?string $guest = null;

    #[Column('ticket'), UUIDBin, Cast(UuidBinCast::class)]
    public UuidInterface $ticket;
}
