<?php

declare(strict_types=1);

namespace Windwalker\Http;

use Windwalker\Utilities\Symbol;
use Windwalker\Utilities\Wrapper\WrapperInterface;

/**
 * Wrap JSON to defer its parsing, preventing DoS attacks caused by early decoding.
 *
 * @see https://paragonie.com/blog/2016/04/securely-implementing-de-serialization-in-php
 * @see https://lukasmartinelli.ch/web/2014/11/17/php-dos-attack-revisited.html
 * @see https://cve.now/GHSA-2XQ2-PP89-X7FR
 * @see https://bugs.php.net/bug.php?id=70644
 */
class SafeJson implements WrapperInterface
{
    protected mixed $decoded = null;

    public function __construct(
        public readonly string $json,
        protected bool $assoc = false,
        protected int $depth = 512,
        protected int $flags = JSON_THROW_ON_ERROR,
    ) {
        $this->decoded = Symbol::empty();
    }

    /**
     * @codeCoverageIgnore
     */
    public function __invoke(mixed $src = null): mixed
    {
        return $this->get();
    }

    /**
     * @return  mixed
     */
    public function get(): mixed
    {
        if ($this->decoded === Symbol::empty()) {
            $this->decoded = json_decode($this->json, $this->assoc, $this->depth, $this->flags);
        }

        return $this->decoded;
    }
}
