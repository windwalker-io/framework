<?php

declare(strict_types=1);

namespace Windwalker\Edge;

/**
 * The immutable `$loop` object of @foreach / @forelse.
 */
final readonly class EdgeLoop
{
    public function __construct(
        public int $iteration,
        public int $index,
        public ?int $remaining,
        public ?int $count,
        public bool $first,
        public ?bool $last,
        public bool $odd,
        public bool $even,
        public int $depth,
        public ?self $parent = null,
    ) {}

    public static function create(mixed $data, ?self $parent = null): static
    {
        $count = is_countable($data) ? count($data) : null;

        return new static(
            iteration: 0,
            index: -1,
            remaining: $count,
            count: $count,
            first: true,
            last: $count === null ? null : $count === 1,
            odd: false,
            even: true,
            depth: ($parent?->depth ?? 0) + 1,
            parent: $parent,
        );
    }

    public function next(): static
    {
        $iteration = $this->iteration + 1;

        return new static(
            iteration: $iteration,
            index: $iteration - 1,
            remaining: $this->count === null ? null : $this->count - $iteration,
            count: $this->count,
            first: $iteration === 1,
            last: $this->count === null ? null : $iteration === $this->count,
            odd: !$this->odd,
            even: !$this->even,
            depth: $this->depth,
            parent: $this->parent,
        );
    }
}
