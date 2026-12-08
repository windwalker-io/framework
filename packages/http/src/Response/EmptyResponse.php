<?php

declare(strict_types=1);

namespace Windwalker\Http\Response;

use Windwalker\Http\HeadersBag;
use Windwalker\Stream\NullStream;

/**
 * The EmptyResponse class.
 *
 * Always return empty data and is only readable. THe headers will still send.
 *
 * @since  3.0
 */
class EmptyResponse extends Response
{
    /**
     * Constructor.
     *
     * @param  int    $status   The status code.
     * @param  array  $headers  The custom headers.
     */
    public function __construct(int $status = 204, array|string|HeadersBag $headers = [])
    {
        parent::__construct(new NullStream(), $status, $headers);
    }
}
