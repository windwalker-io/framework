<?php

declare(strict_types=1);

namespace Windwalker\Http;

use ArrayIterator;
use Countable;
use InvalidArgumentException;
use IteratorAggregate;
use Traversable;
use Windwalker\Http\Helper\HeaderHelper;

/**
 * A standalone, mutable, case-insensitive HTTP headers container using PSR-7 header semantics.
 *
 * @implements IteratorAggregate<string, string[]>
 */
class HeadersBag implements IteratorAggregate, Countable
{
    /**
     * Header values keyed by the original (normalized) name.
     *
     * @var  array<string, string[]>
     */
    protected array $headers = [];

    /**
     * Lower-cased name => original name.
     *
     * @var  array<string, string>
     */
    protected array $headerNames = [];

    /**
     * @param  array<string, string|string[]>|string  $headers  A name => value map or a raw header block.
     */
    public function __construct(array|string $headers = [])
    {
        if (is_string($headers)) {
            $this->doParse($headers);

            return;
        }

        foreach ($headers as $name => $value) {
            // A list item like "Accept: */*" is a raw header line
            if (is_int($name) && is_string($value)) {
                $this->doParse($value);

                continue;
            }

            $this->doSet((string) $name, $value, false);
        }
    }

    /**
     * The bag is immutable, so a given bag is returned as is.
     *
     * @param  array<string, string|string[]>|string|HeadersBag  $headers
     */
    public static function wrap(array|string|self $headers = []): self
    {
        return $headers instanceof self ? $headers : new self($headers);
    }

    /**
     * Parse a raw header block (e.g. "Content-Type: text/html\r\nX-Foo: bar") or a list of
     * header lines and append them to a new instance. Repeated names are merged, names keep
     * the given case, HTTP status lines and blank lines are skipped, and obs-fold continuation
     * lines are joined to the previous header.
     *
     * @param  string|string[]  $raw
     *
     * @return  static
     */
    #[\NoDiscard]
    public function withParsed(string|array $raw): static
    {
        $new = clone $this;
        $new->doParse($raw);

        return $new;
    }

    protected function doParse(string|array $raw): void
    {
        $lines = is_string($raw) ? preg_split('/\r\n|\n|\r/', $raw) : $raw;

        $current = null;
        $parsed = [];

        foreach ($lines as $line) {
            $line = (string) $line;

            if (trim($line) === '' || preg_match('#^HTTP/\d#i', $line)) {
                continue;
            }

            if ($current !== null && ($line[0] === ' ' || $line[0] === "\t")) {
                $parsed[$current][1] .= ' ' . trim($line);

                continue;
            }

            if (!str_contains($line, ':')) {
                throw new InvalidArgumentException('Invalid header line: ' . $line);
            }

            [$name, $value] = explode(':', $line, 2);

            $parsed[] = [trim($name), trim($value)];
            $current = array_key_last($parsed);
        }

        foreach ($parsed as [$name, $value]) {
            if ($this->has($name)) {
                $this->doAdd($name, $value);
            } else {
                $this->doSet($name, $value, false);
            }
        }
    }

    /**
     * @return  array<string, string[]>
     */
    public function all(): array
    {
        return $this->headers;
    }

    public function has(string $name): bool
    {
        return isset($this->headerNames[strtolower($name)]);
    }

    /**
     * @return  string[]
     */
    public function get(string $name): array
    {
        $original = $this->headerNames[strtolower($name)] ?? null;

        return $original === null ? [] : $this->headers[$original];
    }

    public function getLine(string $name): string
    {
        return implode(',', $this->get($name));
    }

    public function getFirst(string $name, ?string $default = null): ?string
    {
        return $this->get($name)[0] ?? $default;
    }

    /**
     * Return an instance with the header replaced by given value(s).
     *
     * @param  string           $name
     * @param  string|string[]  $value
     * @param  bool             $normalizeName  Normalize the name case, otherwise keep it as given.
     *
     * @return  static
     */
    #[\NoDiscard]
    public function withHeader(string $name, mixed $value, bool $normalizeName = true): static
    {
        $new = clone $this;
        $new->doSet($name, $value, $normalizeName);

        return $new;
    }

    /**
     * Return an instance with value(s) appended to the header, creating it if not exists.
     *
     * @param  string           $name
     * @param  string|string[]  $value
     *
     * @return  static
     */
    #[\NoDiscard]
    public function withAddedHeader(string $name, mixed $value): static
    {
        $new = clone $this;
        $new->doAdd($name, $value);

        return $new;
    }

    #[\NoDiscard]
    public function withoutHeader(string $name): static
    {
        $new = clone $this;
        $new->doRemove($name);

        return $new;
    }

    // PSR-7 style aliases

    public function hasHeader(string $name): bool
    {
        return $this->has($name);
    }

    /**
     * @return  string[]
     */
    public function getHeader(string $name): array
    {
        return $this->get($name);
    }

    public function getHeaderLine(string $name): string
    {
        return $this->getLine($name);
    }

    /**
     * @return  array<string, string[]>
     */
    public function getHeaders(): array
    {
        return $this->all();
    }

    public function getIterator(): Traversable
    {
        return new ArrayIterator($this->headers);
    }

    public function count(): int
    {
        return count($this->headers);
    }

    protected function doSet(string $name, mixed $value, bool $normalizeName = true): void
    {
        $value = $this->prepare($name, $value);

        $this->doRemove($name);

        if ($normalizeName) {
            $name = HeaderHelper::normalizeHeaderName($name);
        }

        $this->headerNames[strtolower($name)] = $name;
        $this->headers[$name] = $value;
    }

    protected function doAdd(string $name, mixed $value): void
    {
        $value = $this->prepare($name, $value);

        $original = $this->headerNames[strtolower($name)] ?? null;

        if ($original === null) {
            $this->doSet($name, $value);

            return;
        }

        $this->headers[$original] = array_merge($this->headers[$original], $value);
    }

    protected function doRemove(string $name): void
    {
        $normalized = strtolower($name);

        if (isset($this->headerNames[$normalized])) {
            unset($this->headers[$this->headerNames[$normalized]], $this->headerNames[$normalized]);
        }
    }

    /**
     * @param  string           $name
     * @param  string|string[]  $value
     *
     * @return  string[]
     */
    protected function prepare(string $name, mixed $value): array
    {
        $value = HeaderHelper::allToArray($value);

        if (!HeaderHelper::arrayOnlyContainsString($value)) {
            throw new InvalidArgumentException('Header values should only contain string.');
        }

        if (!HeaderHelper::isValidName($name)) {
            throw new InvalidArgumentException('Invalid header name: ' . $name);
        }

        return array_values($value);
    }
}
