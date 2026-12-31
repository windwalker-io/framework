<?php

declare(strict_types=1);

namespace Windwalker\ORM\Test\Entity;

use Windwalker\ORM\Attributes\Column;
use Windwalker\ORM\Attributes\Table;

/**
 * Comment entity without any primary keys.
 */
#[Table('comments')]
class StubKeylessComment
{
    #[Column('id')]
    public ?int $id = null;

    #[Column('target_id')]
    public int $targetId = 0;

    #[Column('user_id')]
    public int $userId = 0;
}
