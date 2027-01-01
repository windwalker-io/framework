<?php

declare(strict_types=1);

namespace Windwalker\Cache\Storage;

use Memcached;
use RuntimeException;

/**
 * The MemcachedStorage class.
 */
class MemcachedStorage implements StorageInterface, MultiGetStorageInterface
{
    /**
     * @var  Memcached
     */
    protected ?Memcached $driver;

    /**
     * MemcachedStorage constructor.
     *
     * @param  ?Memcached  $driver
     */
    public function __construct(?Memcached $driver = null)
    {
        if (!extension_loaded('memcached') || !class_exists('Memcached')) {
            throw new RuntimeException('Memcached not supported.');
        }

        $this->driver = $driver;
    }

    /**
     * @inheritDoc
     */
    public function get(string $key): mixed
    {
        $this->connect();

        $value = $this->driver->get($key);
        $code = $this->driver->getResultCode();

        if ($code === Memcached::RES_SUCCESS) {
            return $value;
        }

        return null;
    }

    /**
     * @inheritDoc
     */
    public function has(string $key): bool
    {
        $this->connect();

        $this->driver->get($key);

        return $this->driver->getResultCode() !== Memcached::RES_NOTFOUND;
    }

    /**
     * @inheritDoc
     */
    public function clear(): bool
    {
        $this->connect();

        $this->driver->flush();

        return $this->driver->getResultCode() === Memcached::RES_SUCCESS;
    }

    /**
     * @inheritDoc
     */
    public function remove(string $key): bool
    {
        $this->connect();

        $this->driver->delete($key);

        // Removing a missing key is not a failure.
        return in_array(
            $this->driver->getResultCode(),
            [Memcached::RES_SUCCESS, Memcached::RES_NOTFOUND],
            true
        );
    }

    /**
     * @inheritDoc
     */
    public function save(string $key, mixed $value, int $expiration = 0): bool
    {
        $this->connect();

        $ttl = $expiration - time();

        // Sometimes when Memcached running in container, the server clock may drift.
        // If the expiration is more than 30 days in the future, Memcached treats it as a Unix timestamp
        // instead of a relative TTL. To avoid this, we convert it to a relative TTL if it's within 30 days.
        if ($expiration > 60 * 60 * 24 * 30 && $ttl <= 60 * 60 * 24 * 30) {
            $expiration = $ttl;
        }

        $this->driver->set($key, $value, $expiration);

        return $this->driver->getResultCode() === Memcached::RES_SUCCESS;
    }

    /**
     * @inheritDoc
     *
     * Uses Memcached::getMulti for a single round-trip.
     */
    public function getMultiple(array $keys): array
    {
        if ($keys === []) {
            return [];
        }

        $this->connect();

        $values = $this->driver->getMulti($keys);

        if (!is_array($values)) {
            return [];
        }

        // getMulti returns only found keys; absent keys are not in the array.
        return $values;
    }

    /**
     * connect
     *
     * @return  static
     */
    protected function connect(): static
    {
        // We want to only create the driver once.
        if ($this->driver) {
            return $this;
        }

        $this->driver = new Memcached();
        $this->driver->addServer('localhost', 11211);

        $this->driver->setOption(Memcached::OPT_COMPRESSION, false);
        $this->driver->setOption(Memcached::OPT_LIBKETAMA_COMPATIBLE, true);

        return $this;
    }
}
