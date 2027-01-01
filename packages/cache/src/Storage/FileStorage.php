<?php

declare(strict_types=1);

namespace Windwalker\Cache\Storage;

use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use RegexIterator;
use RuntimeException;
use Throwable;
use Windwalker\Utilities\Options\OptionAccessTrait;

/**
 * The FilesystemStorage class.
 */
class FileStorage implements StorageInterface, PrunableStorageInterface, GroupedStorageInterface
{
    use OptionAccessTrait;

    /**
     * @var  string
     */
    protected string $root;

    /**
     * @var  resource[]
     */
    protected array $lockedResources = [];

    /**
     * AbstractFormatterStorage constructor.
     *
     * @param  string  $root
     * @param  array   $options
     * @param  float   $pruneProbability
     */
    public function __construct(
        string $root,
        array $options = [],
        protected float $pruneProbability = 0.01,
        public protected(set) string $group = '',
    ) {
        $this->root = $root;

        $this->prepareOptions(
            [
                'lock' => true,
                'deny_access' => false,
                'extension' => '.data',
                'expiration_format' => '/////---------- Expired At: %d ----------/////',
            ],
            $options
        );

        $this->checkFilePath($root);
    }

    /**
     * @inheritDoc
     */
    public function get(string $key): mixed
    {
        $data = $this->read($key);

        if (!is_string($data)) {
            return $data;
        }

        return preg_replace(
            '#' . static::escapeRegex($this->getExpirationFormat()) . '#',
            '',
            (string) $data
        );
    }

    /**
     * @inheritDoc
     */
    public function has(string $key): bool
    {
        if (!$this->exists($key)) {
            return false;
        }

        if ($this->getExpirationFormat()) {
            $data = $this->read($key);

            preg_match(
                '#' . static::escapeRegex($this->getExpirationFormat()) . '#',
                $data,
                $matches
            );

            $expiration = $matches[1] ?? null;

            if (!static::isExpired((int) $expiration)) {
                return true;
            }

            $this->remove($key);

            return false;
        }

        return true;
    }

    /**
     * @inheritDoc
     */
    public function clear(): bool
    {
        $filePath = $this->getGroupRootPath();
        $this->checkFilePath($filePath);

        $iterator = new RegexIterator(
            new RecursiveIteratorIterator(
                new RecursiveDirectoryIterator($filePath)
            ),
            '/' . preg_quote($this->getOption('extension')) . '$/i'
        );

        $results = true;

        /* @var  RecursiveDirectoryIterator $file */
        foreach ($iterator as $file) {
            if ($file->isFile()) {
                $path = $file->getPathname();

                // The file may be removed by another process, which is not a failure.
                $results = (@unlink($path) || !file_exists($path)) && $results;
            }
        }

        return $results;
    }

    /**
     * @inheritDoc
     */
    public function remove(string $key): bool
    {
        $filePath = $this->fetchStreamUri($key);

        if (!is_file($filePath)) {
            return true;
        }

        return @unlink($filePath) || !is_file($filePath);
    }

    /**
     * @inheritDoc
     */
    public function save(string $key, mixed $value, int $expiration = 0): bool
    {
        if ($this->getOption('deny_access', false)) {
            $value = $this->getOption('deny_code') . $value;
        }

        $expirationFormat = $this->getExpirationFormat();

        $value = sprintf($expirationFormat, $expiration) . $value;

        $result = $this->write($key, $value);

        if ($result && $this->shouldPrune()) {
            $this->prune();
        }

        return $result;
    }

    public function prune(): int
    {
        $expirationFormat = $this->getExpirationFormat();

        if ($expirationFormat === '') {
            return 0;
        }

        $filePath = $this->getGroupRootPath();
        $this->checkFilePath($filePath);

        $iterator = new RegexIterator(
            new RecursiveIteratorIterator(
                new RecursiveDirectoryIterator($filePath)
            ),
            '/' . preg_quote($this->getOption('extension')) . '$/i'
        );

        $pruned = 0;

        /* @var  RecursiveDirectoryIterator $file */
        foreach ($iterator as $file) {
            if (!$file->isFile()) {
                continue;
            }

            $contents = @file_get_contents($file->getRealPath());

            if (!is_string($contents)) {
                continue;
            }

            $expiration = $this->extractExpirationFromString($contents);

            if ($expiration !== null && static::isExpired($expiration) && @unlink($file->getRealPath())) {
                $pruned++;
            }
        }

        return $pruned;
    }

    public function shouldPrune(): bool
    {
        return random_int(0, 100_000) / 100_000 < $this->pruneProbability;
    }

    /**
     * Check that the file path is a directory and writable.
     *
     * @param  string  $filePath  A file path.
     *
     * @return  bool  The method will always return true, if it returns.
     *
     * @throws  RuntimeException  if the file path is invalid.
     * @since   2.0
     */
    protected function checkFilePath(string $filePath): bool
    {
        if (!is_dir($filePath)) {
            try {
                if (!@mkdir($filePath, 0755, true) && !is_dir($filePath)) {
                    throw new \RuntimeException(sprintf('Directory "%s" was not created', $filePath));
                }
            } catch (Throwable $e) {
                throw new RuntimeException($e->getMessage(), $e->getCode(), $e);
            }
        }

        if (!is_writable($filePath)) {
            throw new RuntimeException(sprintf('The base cache path `%s` is not writable.', $filePath));
        }

        return true;
    }

    /**
     * write
     *
     * @param  string  $key
     * @param  string  $value
     *
     * @return  bool
     */
    protected function write(string $key, string $value): bool
    {
        $filename = $this->fetchStreamUri($key);

        if ($this->isLocked($key)) {
            $fp = $this->lockedResources[$filename];

            return (bool) fwrite($fp, $value);
        }

        return (bool) file_put_contents(
            $filename,
            $value,
            $this->shouldLock() ? LOCK_EX : 0
        );
    }

    /**
     * read
     *
     * @param  string  $key
     *
     * @return  string
     */
    protected function read(string $key): mixed
    {
        if ($this->isLocked($key)) {
            $filename = $this->fetchStreamUri($key);

            $fp = $this->lockedResources[$filename];

            return stream_get_contents($fp);
        }

        $filename = $this->fetchStreamUri($key);

        $resource = @fopen($filename, 'rb');

        if (!$resource) {
            throw new RuntimeException(
                sprintf(
                    'Unable to fetch cache entry for %s. Cannot open the resource.',
                    $filename
                )
            );
        }

        // If locking is enabled get a shared lock for reading on the resource.
        if ($this->shouldLock() && !flock($resource, LOCK_SH)) {
            throw new RuntimeException(
                sprintf(
                    'Unable to fetch cache entry for %s. Cannot obtain a lock.',
                    $filename
                )
            );
        }

        $data = stream_get_contents($resource);

        // If locking is enabled release the lock on the resource.
        if ($this->shouldLock() && !flock($resource, LOCK_UN)) {
            throw new RuntimeException(
                sprintf(
                    'Unable to fetch cache entry for %s. Cannot release the lock.',
                    $filename
                )
            );
        }

        fclose($resource);

        return $data;
    }

    /**
     * exists
     *
     * @param  string  $key
     *
     * @return  bool
     */
    protected function exists(string $key): bool
    {
        return is_file($this->fetchStreamUri($key));
    }

    /**
     * Get the full stream URI for the cache entry.
     *
     * @param  string  $key  The storage entry identifier.
     *
     * @return  string  The full stream URI for the cache entry.
     *
     * @throws  RuntimeException  if the cache path is invalid.
     * @since   2.0
     */
    public function fetchStreamUri(string $key): string
    {
        $filePath = $this->getGroupRootPath();

        $this->checkFilePath($filePath);

        if ($this->getOption('deny_access', false)) {
            $this->options['extension'] = '.php';
        }

        return sprintf(
            '%s/%s' . $this->getOption('extension'),
            $filePath,
            self::hashFilename($key)
        );
    }

    protected function getGroupRootPath(): string
    {
        if ($this->group === '') {
            return $this->getRoot();
        }

        return $this->getRoot() . '/' . $this->getGroupDirectoryName();
    }

    protected function getGroupDirectoryName(): string
    {
        return $this->group;
    }

    /**
     * hashFilename
     *
     * @param  string  $key
     *
     * @return  string
     */
    public static function hashFilename(string $key): string
    {
        return '~' . hash('sha1', $key);
    }

    /**
     * getRoot
     *
     * @return  string
     */
    public function getRoot(): string
    {
        return $this->root;
    }

    /**
     * isExpired
     *
     * @param  int       $expiration
     * @param  int|null  $time
     *
     * @return  bool
     */
    public static function isExpired(int $expiration, ?int $time = null): bool
    {
        $time ??= time();

        return $expiration !== 0 && $expiration <= $time;
    }

    public static function escapeRegex(string $regex): string
    {
        $regex = preg_quote($regex, '#');

        return str_replace('%d', '(\d+)', $regex);
    }

    protected function extractExpirationFromString(string $data): ?int
    {
        $expirationFormat = $this->getExpirationFormat();

        if ($expirationFormat === '') {
            return null;
        }

        preg_match(
            '#' . static::escapeRegex($expirationFormat) . '#',
            $data,
            $matches
        );

        if (!isset($matches[1])) {
            return null;
        }

        return (int) $matches[1];
    }

    /**
     * @return  mixed
     */
    protected function getExpirationFormat(): string
    {
        return (string) $this->getOption('expiration_format');
    }

    public function lock(string $key, ?bool &$isNew = null): bool
    {
        if (!$this->shouldLock()) {
            $isNew = false;

            return true;
        }

        if ($this->isLocked($key)) {
            $isNew = false;

            return true;
        }

        $filePath = $this->fetchStreamUri($key);

        $isNew = !file_exists($filePath);

        $this->lockedResources[$filePath] = fopen($filePath, 'cb+');

        return flock($this->lockedResources[$filePath], LOCK_EX);
    }

    public function release(string $key): bool
    {
        if (!$this->shouldLock()) {
            return true;
        }

        if (!$this->isLocked($key)) {
            return true;
        }

        $filePath = $this->fetchStreamUri($key);

        $fp = $this->lockedResources[$filePath];

        unset($this->lockedResources[$filePath]);

        $result = flock($fp, LOCK_UN);

        fclose($fp);

        return $result;
    }

    public function isLocked(string $key): bool
    {
        $filePath = $this->fetchStreamUri($key);

        return isset($this->lockedResources[$filePath]);
    }

    /**
     * Get the prune probability (0.0 to 1.0)
     */
    public function getPruneProbability(): float
    {
        return $this->pruneProbability;
    }

    /**
     * Set the prune probability (0.0 to 1.0)
     *
     * @param   float   $probability
     * @return  static  Return self to support chaining.
     */
    public function setPruneProbability(float $probability): static
    {
        $this->pruneProbability = max(0.0, min(1.0, $probability));

        return $this;
    }

    #[\NoDiscard]
    public function withGroup(string $group): static
    {
        $new = clone $this;
        $new->group = $group;

        return $new;
    }

    public function shouldLock(): bool
    {
        return (bool) $this->getOption('lock', false);
    }
}
