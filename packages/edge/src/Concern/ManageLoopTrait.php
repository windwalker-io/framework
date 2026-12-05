<?php

declare(strict_types=1);

namespace Windwalker\Edge\Concern;

use Windwalker\Edge\EdgeLoop;

/**
 * Provides the Blade-style `$loop` variable for @foreach / @forelse.
 */
trait ManageLoopTrait
{
    /**
     * @var  EdgeLoop[]
     */
    protected array $loopsStack = [];

    public function addLoop(mixed $data): void
    {
        $this->loopsStack[] = EdgeLoop::create($data, $this->getLastLoop());
    }

    public function incrementLoopIndices(): void
    {
        $last = array_key_last($this->loopsStack);

        $this->loopsStack[$last] = $this->loopsStack[$last]->next();
    }

    public function popLoop(): void
    {
        array_pop($this->loopsStack);
    }

    public function getLastLoop(): ?EdgeLoop
    {
        return $this->loopsStack ? $this->loopsStack[array_key_last($this->loopsStack)] : null;
    }

    /**
     * @return  EdgeLoop[]
     */
    public function getLoopStack(): array
    {
        return $this->loopsStack;
    }
}
