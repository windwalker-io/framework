<?php

declare(strict_types=1);

namespace Windwalker\Http\Response;

use Windwalker\Http\HeadersBag;
use Windwalker\Http\Output\OutputInterface;

class CallbackResponse extends Response
{
    /**
     * @var  callable
     */
    public protected(set) mixed $callback = null;

    public function __construct(
        ?callable $callback = null,
        int $status = 200,
        array|string|HeadersBag $headers = [],
    ) {
        $this->callback = $callback;

        parent::__construct(status: $status, headers: $headers);
    }

    public function respond(OutputInterface $output): void
    {
        if ($this->callback) {
            ($this->callback)($output);
        }
    }

    #[\NoDiscard]
    public function withCallback(callable $callback): static
    {
        $new = clone $this;
        $new->callback = $callback;

        return $new;
    }
}
