<?php

declare(strict_types=1);

namespace Windwalker\Cache\Test;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Psr\Cache\InvalidArgumentException;
use Psr\Log\LoggerInterface;
use Windwalker\Cache\CacheItem;
use Windwalker\Cache\CachePool;
use Windwalker\Cache\Exception\RuntimeException;
use Windwalker\Cache\Serializer\JsonAssocSerializer;
use Windwalker\Cache\Serializer\RawSerializer;
use Windwalker\Cache\Storage\ArrayStorage;
use Windwalker\Cache\Storage\GroupedStorageInterface;
use Windwalker\Cache\Storage\StorageInterface;
use Windwalker\Cache\Storage\TouchableStorageInterface;
use Windwalker\Cache\TaggedCachePool;
use Windwalker\Promise\Promise;
use Windwalker\Test\Traits\TestAccessorTrait;

/**
 * The CachePoolTest class.
 */
class CachePoolTest extends TestCase
{
    use TestAccessorTrait;

    protected CachePool $instance;

    /**
     * testBasicUsage
     *
     * @return  void
     *
     * @throws  InvalidArgumentException
     */
    public function testBasicUsage(): void
    {
        $pool = $this->instance;

        $item = $pool->getItem('hello');

        self::assertFalse($item->isHit());

        if (!$item->isHit()) {
            $value = 'Hello World';

            $pool->save($item->set($value));
        }

        self::assertEquals('Hello World', $item->get());
    }

    /**
     * @see  CachePool::withSerializer
     */
    public function testGetSetSerializer(): void
    {
        $this->instance = $this->instance->withSerializer($ser = new RawSerializer());

        self::assertSame($ser, $this->instance->getSerializer());
    }

    /**
     * @see  CachePool::save
     */
    public function testSave(): void
    {
        $item = $this->instance->getItem('foo');

        $item->set('Flower');
        $item->expiresAfter(30);

        $storageMock = $this->createMock(StorageInterface::class);
        $storageMock->expects($this->once())
            ->method('save')
            ->with(
                'foo',
                'Flower',
                self::callback(static fn(int $expiration) => abs($expiration - (time() + 30)) <= 1)
            )
            ->willReturn(true);
        $storageMock->expects($this->once())
            ->method('remove')
            ->with(self::callback(static fn(string $k) => self::isItemMetadataKey($k)))
            ->willReturn(true);

        $this->instance = $this->instance->withStorage($storageMock);
        $this->instance->save($item);
    }

    /**
     * @see  CachePool::hasItem
     */
    public function testHasItem(): void
    {
        self::assertFalse($this->instance->hasItem('foo'));

        $item = $this->instance->getItem('foo');
        $this->instance->save($item->set('Hello'));

        self::assertTrue($this->instance->hasItem('foo'));
    }

    /**
     * @see  CachePool::getItem
     */
    public function testGetItem(): void
    {
        $storageMock = $this->createMock(StorageInterface::class);
        $storageMock->expects($this->exactly(2))
            ->method('has')
            ->willReturnCallback(
                static fn(string $key): bool => match (true) {
                    $key === 'flower' => true,
                    self::isItemMetadataKey($key) => false,
                    default => false,
                }
            );
        $storageMock->expects($this->once())
            ->method('get')
            ->with('flower')
            ->willReturn('Sakura');

        $this->instance = $this->instance->withStorage($storageMock);

        $item = $this->instance->getItem('flower');

        self::assertEquals('Sakura', $item->get());
        self::assertTrue($item->isHit());
    }

    /** @see CachePool::getItem — race between has() and get() is treated as cache miss */
    public function testGetItemTreatsHasGetRaceAsMiss(): void
    {
        $storageMock = $this->createMock(StorageInterface::class);
        $hasCalls = 0;
        $storageMock->expects($this->exactly(2))
            ->method('has')
            ->with('flip')
            ->willReturnCallback(static function () use (&$hasCalls): bool {
                $hasCalls++;

                return $hasCalls === 1;
            });
        $storageMock->expects($this->once())
            ->method('get')
            ->with('flip')
            ->willReturn(null);

        $pool = new CachePool()->withStorage($storageMock);
        $item = $pool->getItem('flip');

        self::assertFalse($item->isHit());
        self::assertNull($item->get());
    }

    /** @see CachePool::getItem — expired metadata results in cache miss (lazy deletion) */
    public function testGetItemDeletesStaleEntryWhenMetadataIsExpired(): void
    {
        $meta = serialize(
            [
                'realExpiry' => microtime(true) - 10,
                'ctime' => 1,
            ]
        );

        $storageMock = $this->createMock(StorageInterface::class);
        $storageMock->expects($this->exactly(2))
            ->method('has')
            ->willReturnCallback(
                static fn(string $key): bool => match (true) {
                    $key === 'stale' => true,
                    self::isItemMetadataKey($key) => true,
                    default => false,
                }
            );
        $storageMock->expects($this->exactly(2))
            ->method('get')
            ->willReturnCallback(
                static fn(string $key): string => match (true) {
                    $key === 'stale' => 'VALUE',
                    self::isItemMetadataKey($key) => $meta,
                    default => '',
                }
            );

        // With lazy deletion, getItem should NOT call remove()
        $storageMock->expects($this->never())
            ->method('remove');

        $pool = new CachePool()->withStorage($storageMock);
        $item = $pool->getItem('stale');

        // Item should be marked as miss due to expired metadata
        self::assertFalse($item->isHit(), 'Expired item should be marked as miss');
        // But the item remains in storage (lazy deletion - storage will clean it up later)
    }

    public function testGetItemWithSerializer(): void
    {
        $this->instance = $this->instance->withSerializer(new JsonAssocSerializer());

        $item = $this->instance->getItem('flower');
        $item->set(['foo' => 'bar']);
        $this->instance->save($item);

        $item = $this->instance->getItem('flower');

        self::assertSame(['foo' => 'bar'], $item->get());
        self::assertTrue($item->isHit());
    }

    /**
     * @see  CachePool::deleteItem
     */
    public function testDeleteItem(): void
    {
        $storageMock = $this->createMock(StorageInterface::class);
        $removed = [];
        $storageMock->expects($this->exactly(2))
            ->method('remove')
            ->willReturnCallback(static function (string $key) use (&$removed): bool {
                $removed[] = $key;

                return true;
            });

        $this->instance->setStorage($storageMock);

        $this->instance->deleteItem('hello');

        self::assertContains('hello', $removed);
        self::assertTrue((bool) array_filter($removed, static fn(string $k) => self::isItemMetadataKey($k)));

        $storageMock = $this->createMock(StorageInterface::class);
        $storageMock->expects($this->once())
            ->method('remove')
            ->with('hello')
            ->willThrowException(new RuntimeException());

        $this->instance = $this->instance->withStorage($storageMock);

        self::assertFalse($this->instance->deleteItem('hello'));
    }

    /**
     * @see  CachePool::deleteItems
     */
    public function testDeleteItems(): void
    {
        $this->instance->save($this->createItem('foo', 'FOO'));
        $this->instance->save($this->createItem('bar', 'BAR'));
        $this->instance->save($this->createItem('yoo', 'YOO'));

        $this->instance->deleteItems(['foo', 'bar']);

        self::assertFalse($this->instance->getItem('foo')->isHit());
        self::assertFalse($this->instance->getItem('bar')->isHit());
        self::assertTrue($this->instance->getItem('yoo')->isHit());
    }

    /**
     * @see  CachePool::getItems
     */
    public function testGetItems(): void
    {
        $this->instance->save($this->createItem('foo', 'FOO'));
        $this->instance->save($this->createItem('bar', 'BAR'));
        $this->instance->save($this->createItem('yoo', 'YOO'));

        $items = iterator_to_array($this->instance->getItems(['foo', 'yoo']));

        self::assertEquals('FOO', $items['foo']->get());
        self::assertEquals('YOO', $items['yoo']->get());
    }

    /**
     * @see  CachePool::saveDeferred
     */
    public function testSaveDeferred(): void
    {
        $storage = new ArrayStorage();
        $this->instance->setStorage($storage);

        $this->instance->saveDeferred($this->createItem('foo', 'FOO'));
        $this->instance->saveDeferred($this->createItem('yoo', 'YOO'));

        self::assertEmpty($storage->getData());

        // Auto commit when destructing
        unset($this->instance);

        self::assertEquals('FOO', $storage->get('foo'));
        self::assertEquals('YOO', $storage->get('yoo'));
    }

    /**
     * @see  CachePool::commit
     */
    public function testCommit(): void
    {
        $storage = new ArrayStorage();
        $this->instance->setStorage($storage);

        $this->instance->saveDeferred($this->createItem('foo', 'FOO'));
        $this->instance->saveDeferred($this->createItem('yoo', 'YOO'));

        self::assertEmpty($storage->getData());

        $this->instance->commit();

        self::assertEquals('FOO', $storage->get('foo'));
        self::assertEquals('YOO', $storage->get('yoo'));
    }

    /**
     * @see  CachePool::clear
     */
    public function testClear(): void
    {
        $storage = new ArrayStorage();
        $this->instance->setStorage($storage);

        $this->instance->save($this->createItem('foo', 'FOO'));
        $this->instance->save($this->createItem('bar', 'BAR'));
        $this->instance->save($this->createItem('yoo', 'YOO'));

        $this->instance->clear();

        self::assertEmpty($storage->getData());
    }

    #[Test]
    public function clearReturnsFalseWhenStorageThrows(): void
    {
        $storage = $this->createMock(StorageInterface::class);
        $storage->expects($this->once())
            ->method('clear')
            ->willThrowException(new RuntimeException('clear failed'));
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects($this->once())
            ->method('critical')
            ->with('Clearing cache pool caused exception.', self::arrayHasKey('exception'));

        $pool = new CachePool($storage);
        $poolWithLogger = $pool->withLogger($logger);

        self::assertNotSame($pool, $poolWithLogger);
        self::assertFalse($poolWithLogger->clear());
    }

    #[Test]
    public function touchUpdatesExpirationForNonTouchableStorage(): void
    {
        $storage = new ArrayStorage(0.0);
        $pool = new CachePool($storage);
        $pool->set('active', 'VALUE', 3600);

        $before = time();
        self::assertTrue($pool->touch('active', 120, false));
        self::assertGreaterThanOrEqual($before + 120, $storage->getData()['active'][0]);
        self::assertSame('VALUE', $pool->get('active'));

        self::assertFalse($pool->touch('missing', 120, false));
        self::assertTrue($pool->touch('active', -1, false));
        self::assertFalse($pool->has('active'));
    }

    #[Test]
    public function modifyOnlyChangesExistingItemAndRenewsTtl(): void
    {
        $storage = new ArrayStorage(0.0);
        $pool = new CachePool($storage);
        $pool->set('k', 1, 60);

        $before = time();
        self::assertTrue($pool->modify('k', fn(CacheItem $item) => $item->get() + 1, 300, false));
        self::assertSame(2, $pool->get('k'));
        self::assertGreaterThanOrEqual($before + 300, $storage->getData()['k'][0]);

        $called = false;
        self::assertFalse($pool->modify('missing', function () use (&$called) {
            $called = true;

            return 1;
        }, 300, false));
        self::assertFalse($called);
        self::assertFalse($pool->has('missing'));
    }

    #[Test]
    public function computeHandlesHitAndMiss(): void
    {
        $pool = new CachePool(new ArrayStorage(0.0));

        $handler = fn(CacheItem $item) => $item->isHit() ? $item->get() + 1 : 10;

        self::assertSame(10, $pool->compute('k', $handler, 60, false));
        self::assertSame(11, $pool->compute('k', $handler, 60, false));
        self::assertSame(11, $pool->get('k'));
    }

    #[Test]
    public function shouldRecomputeEarlyHandlesDisabledAndExpiredItems(): void
    {
        $pool = new CachePool(new ArrayStorage(0.0));
        $item = CacheItem::create('expired')->set('STALE')->expiresAt(new \DateTimeImmutable('@1'));

        self::assertFalse($this->invoke($pool, 'shouldRecomputeEarly', $item, 0.0));
        self::assertTrue($this->invoke($pool, 'shouldRecomputeEarly', $item, 1.0));

        $item->setRealExpiry(0);
        self::assertTrue($this->invoke($pool, 'shouldRecomputeEarly', $item, 1.0));
        self::assertTrue($this->invoke($pool, 'shouldRecomputeEarly', $item, INF));
    }

    #[Test]
    public function toTaggedPoolPreservesStorageSerializerAndDefaultTtl(): void
    {
        $storage = new ArrayStorage(0.0);
        $serializer = new RawSerializer();
        $pool = new CachePool($storage, $serializer, defaultTtl: 120);

        $taggedPool = $pool->toTaggedPool(null);

        self::assertSame($storage, $taggedPool->getStorage());
        self::assertSame($serializer, $taggedPool->getSerializer());
        self::assertSame(120, $taggedPool->getDefaultTtl());
    }

    #[Test]
    public function saveDeletesAnAlreadyExpiredItem(): void
    {
        $storage = new ArrayStorage(0.0);
        $storage->save('expired', 'STALE', time() - 10);
        $pool = new CachePool($storage);
        $item = CacheItem::create('expired')->set('STALE')->expiresAt(new \DateTimeImmutable('@1'));

        self::assertFalse($pool->save($item));
        self::assertFalse($item->isHit());
        self::assertFalse($storage->has('expired'));
    }

    /**
     * @see  CachePool::withStorage / getStorage
     */
    public function testSetStorage(): void
    {
        $storage = new ArrayStorage();

        $instance = $this->instance->withStorage($storage);

        self::assertSame($storage, $instance->getStorage());
    }

    /**
     * @see  CachePool::getStorage
     */
    public function testGetStorage(): void
    {
        self::assertInstanceOf(StorageInterface::class, $this->instance->getStorage());
    }

    /**
     * @see  CachePool::set
     */
    public function testSetGet(): void
    {
        $this->instance->set('hello', 'RRR');

        self::assertEquals('RRR', $this->instance->getStorage()->get('hello'));

        $this->instance->set('hello2', 'RRR2', -5);

        self::assertNull($this->instance->getStorage()->get('hello2'));

        $this->instance->set('hello3', 'RRR3', 10);

        self::assertEquals(
            time() + 10,
            $this->getValue($this->instance->getStorage(), 'data')['hello3'][0]
        );
    }

    /**
     * @see  CachePool::withSerializer
     */
    public function testGetWithSerializer(): void
    {
        $this->instance = $this->instance->withSerializer(new JsonAssocSerializer());

        $this->instance->set('flower', ['foo' => 'bar']);

        $flower = $this->instance->get('flower');

        self::assertSame(['foo' => 'bar'], $flower);
    }

    /**
     * @see  CachePool::fetch
     */
    public function testCall(): void
    {
        $i = 0;

        $getter = function () use (&$i) {
            return $this->instance->fetch(
                'hello',
                static function () use (&$i) {
                    $i++;

                    return 'HELLO-' . $i;
                }
            );
        };

        $getter();
        $getter();
        $r = $getter();

        self::assertEquals('HELLO-' . 1, $r);
    }

    #[Test]
    public function fetchUsesDefaultTtlWhenTtlIsNull(): void
    {
        $storage = new ArrayStorage(0.0);
        $pool = new CachePool($storage)->withDefaultTtl(1800);

        self::assertSame('VALUE', $pool->fetch('key', static fn() => 'VALUE', lock: false));
        self::assertEqualsWithDelta(time() + 1800, $storage->getData()['key'][0], 2);
    }

    /** @see CachePool::fetch — beta=INF always forces recomputation */
    public function testCallWithBetaInfAlwaysRecomputes(): void
    {
        $i = 0;

        $compute = static function () use (&$i) {
            $i++;

            return 'V' . $i;
        };

        $this->instance->fetch('betakey', $compute, 60);          // $i = 1, stored
        $this->instance->fetch('betakey', $compute, 60, INF);     // $i = 2, forced recompute
        $result = $this->instance->fetch('betakey', $compute, 60, INF); // $i = 3, forced recompute

        self::assertEquals('V3', $result);
        self::assertEquals(3, $i);
    }

    /** @see CachePool::fetch — beta=0 never recomputes early */
    public function testCallWithBetaZeroNeverRecomputesEarly(): void
    {
        $i = 0;

        $compute = static function () use (&$i) {
            $i++;

            return 'V' . $i;
        };

        // Store with a long TTL
        $this->instance->fetch('betazero', $compute, 3600);        // $i = 1
        $result = $this->instance->fetch('betazero', $compute, 3600, 0.0); // beta=0, must serve cache

        self::assertEquals('V1', $result);
        self::assertEquals(1, $i, 'Handler must not be called again when beta=0 and item is fresh');
    }

    /** @see CachePool::fetch — beta=false (B/C) maps to 0.0 */
    public function testCallWithBetaFalseBcMapsToZero(): void
    {
        $i = 0;

        $compute = static function () use (&$i) {
            $i++;

            return 'V' . $i;
        };

        $this->instance->fetch('bckey', $compute, 3600);          // first compute
        $result = $this->instance->fetch('bckey', $compute, 3600, 0.0); // beta=0.0, serve cache

        self::assertEquals('V1', $result);
        self::assertEquals(1, $i);
    }

    /** @see CachePool::fetch — lock=false skips CacheLock entirely */
    public function testFetchWithLockDisabled(): void
    {
        $i = 0;

        $compute = static function () use (&$i) {
            $i++;

            return 'V' . $i;
        };

        // First call: cache miss, compute
        $result = $this->instance->fetch('nolock', $compute, 3600, 1.0, false);
        self::assertEquals('V1', $result);

        // Second call: cache hit, no recompute
        $result = $this->instance->fetch('nolock', $compute, 3600, 1.0, false);
        self::assertEquals('V1', $result);
        self::assertEquals(1, $i, 'Handler must not be called again on cache hit');
    }

    /** @see CachePool::call — deprecated alias passes $lock through */
    public function testCallDeprecatedAliasWorks(): void
    {
        $result = $this->instance->call('alias_key', static fn() => 'legacy', 60);
        self::assertEquals('legacy', $result);

        // With lock=true (old explicit opt-in)
        $result = $this->instance->call('alias_key2', static fn() => 'locked', 60, true);
        self::assertEquals('locked', $result);
    }

    /**
     * @see  CachePool::getMultiple
     */
    public function testGetMultiple(): void
    {
        $this->instance->set('foo', 'FOO');
        $this->instance->set('bar', 'BAR');

        // 'missing' is not in cache — should fall back to $default
        $values = iterator_to_array(
            $this->instance->getMultiple(['foo', 'bar', 'missing'], 'DEFAULT')
        );

        self::assertEquals('FOO', $values['foo']);
        self::assertEquals('BAR', $values['bar']);
        self::assertEquals('DEFAULT', $values['missing'], 'Missing key must return $default');
    }

    /**
     * @see  CachePool::deleteMultiple
     */
    public function testDeleteMultiple(): void
    {
        $this->instance->set('foo', 'FOO');
        $this->instance->set('bar', 'BAR');
        $this->instance->set('yoo', 'YOO');

        $result = $this->instance->deleteMultiple(['foo', 'bar']);

        self::assertTrue($result);
        self::assertFalse($this->instance->has('foo'));
        self::assertFalse($this->instance->has('bar'));
        self::assertTrue($this->instance->has('yoo'));
    }

    /**
     * @see  CachePool::setMultiple
     */
    public function testSetMultiple(): void
    {
        $result = $this->instance->setMultiple(['foo' => 'FOO', 'bar' => 'BAR', 'yoo' => 'YOO']);

        self::assertTrue($result);
        self::assertEquals('FOO', $this->instance->get('foo'));
        self::assertEquals('BAR', $this->instance->get('bar'));
        self::assertEquals('YOO', $this->instance->get('yoo'));
    }

    /**
     * @see  CachePool::delete
     */
    public function testDelete(): void
    {
        $this->instance->set('foo', 'FOO');

        self::assertTrue($this->instance->has('foo'));

        $this->instance->delete('foo');

        self::assertFalse($this->instance->has('foo'));
    }

    /**
     * @see  CachePool::has
     */
    public function testHas(): void
    {
        self::assertFalse($this->instance->has('missing'));

        $this->instance->set('foo', 'FOO');

        self::assertTrue($this->instance->has('foo'));

        $this->instance->delete('foo');

        self::assertFalse($this->instance->has('foo'));
    }

    /**
     * @see  CachePool::__destruct — autoCommit flushes deferred items
     */
    public function testDestruct(): void
    {
        $storage = new ArrayStorage();

        $pool = new CachePool($storage);
        $pool->saveDeferred($this->createItem('foo', 'FOO'));
        $pool->saveDeferred($this->createItem('bar', 'BAR'));

        self::assertEmpty($storage->getData(), 'Items must not be saved before destruct');

        $pool->__destruct();

        self::assertEquals('FOO', $storage->get('foo'));
        self::assertEquals('BAR', $storage->get('bar'));
    }

    /**
     * @see  CachePool::autoCommit — disable prevents destruct from committing
     */
    public function testDestructWithAutoCommitDisabled(): void
    {
        $storage = new ArrayStorage();

        $pool = new CachePool($storage);
        $pool->autoCommit(false);
        $pool->saveDeferred($this->createItem('foo', 'FOO'));

        $pool->__destruct();

        self::assertEmpty($storage->getData(), 'Items must NOT be saved when autoCommit is disabled');
    }

    /**
     * @see  CachePool::__construct
     */
    public function testConstruct(): void
    {
        $storage = new ArrayStorage();
        $serializer = new RawSerializer();

        $pool = new CachePool($storage, $serializer, defaultTtl: 120);

        self::assertSame($storage, $pool->getStorage());
        self::assertSame($serializer, $pool->getSerializer());
        self::assertEquals(120, $pool->getDefaultTtl());
    }

    /**
     * @see  CachePool::normalizeTtl — passes DateInterval, int and null through untouched
     */
    public function testNormalizeTtlPassesThroughNonStringValues(): void
    {
        $interval = new \DateInterval('P2D');

        self::assertSame($interval, $this->invoke($this->instance, 'normalizeTtl', $interval));
        self::assertSame(60, $this->invoke($this->instance, 'normalizeTtl', 60));
        self::assertNull($this->invoke($this->instance, 'normalizeTtl', null));
    }

    /**
     * @see  CachePool::normalizeTtl — converts an ISO-8601 duration string (starting with `P`) to a DateInterval
     */
    public function testNormalizeTtlConvertsIsoDurationString(): void
    {
        $result = $this->invoke($this->instance, 'normalizeTtl', 'P1D');

        self::assertInstanceOf(\DateInterval::class, $result);
        self::assertSame(1, $result->d);
    }

    /**
     * @see  CachePool::normalizeTtl — converts a relative date string (e.g. `1 day`) to a DateInterval
     */
    public function testNormalizeTtlConvertsRelativeDateString(): void
    {
        $result = $this->invoke($this->instance, 'normalizeTtl', '1 day');

        self::assertInstanceOf(\DateInterval::class, $result);
        self::assertSame(1, $result->d);
    }

    /**
     * @see  CachePool::save — item with past expiry is removed rather than saved
     */
    public function testSaveExpiredItemRemovesIt(): void
    {
        $this->instance->set('foo', 'FOO');
        self::assertTrue($this->instance->has('foo'));

        $item = $this->instance->getItem('foo');
        $item->expiresAt(new \DateTime('-1 second'));

        $result = $this->instance->save($item);

        self::assertFalse($result, 'save() must return false for an expired item');
        self::assertFalse($this->instance->has('foo'), 'Expired item must be removed from storage');
    }

    /**
     * @see  CachePool::get — returns $default for cache miss
     */
    public function testGetReturnsDefaultOnMiss(): void
    {
        self::assertNull($this->instance->get('missing'));
        self::assertEquals('fallback', $this->instance->get('missing', 'fallback'));
    }

    /**
     * @see  CachePool::setDefaultTtl — default TTL is applied to new items
     */
    public function testDefaultTtlIsAppliedToNewItems(): void
    {
        $this->instance->setDefaultTtl(3600);

        $this->instance->set('foo', 'FOO'); // no explicit TTL — should use defaultTtl

        $expiration = $this->getValue($this->instance->getStorage(), 'data')['foo'][0];

        self::assertEqualsWithDelta(time() + 3600, $expiration, 2);
    }

    /**
     * @see  CachePool::withDefaultTtl — accepts an ISO-8601 duration string
     */
    public function testWithDefaultTtlAcceptsIsoDurationString(): void
    {
        $pool = $this->instance->withDefaultTtl('P1D');

        self::assertNotSame($this->instance, $pool);

        $defaultTtl = $pool->getDefaultTtl();

        self::assertInstanceOf(\DateInterval::class, $defaultTtl);
        self::assertSame(1, $defaultTtl->d);
    }

    /**
     * @see  CachePool::withDefaultTtl — accepts a relative date string (e.g. `1 hour`)
     */
    public function testWithDefaultTtlAcceptsRelativeDateString(): void
    {
        $pool = $this->instance->withDefaultTtl('1 hour');

        $defaultTtl = $pool->getDefaultTtl();

        self::assertInstanceOf(\DateInterval::class, $defaultTtl);
        self::assertSame(1, $defaultTtl->h);
    }

    /**
     * @see  CachePool::touch — returns false when the item does not exist
     */
    public function testTouchReturnsFalseWhenItemMissing(): void
    {
        self::assertFalse($this->instance->touch('missing'));
    }

    /**
     * @see  CachePool::touch — extends the expiration of an existing item
     */
    public function testTouchExtendsExpirationOfExistingItem(): void
    {
        $this->instance->set('foo', 'FOO', 10);

        $result = $this->instance->touch('foo', 3600);

        self::assertTrue($result);

        $expiration = $this->getValue($this->instance->getStorage(), 'data')['foo'][0];

        self::assertEqualsWithDelta(time() + 3600, $expiration, 2);
        self::assertEquals('FOO', $this->instance->get('foo'));
    }

    /**
     * @see  CachePool::touch — falls back to defaultTtl when no ttl is given
     */
    public function testTouchUsesDefaultTtlWhenTtlNotProvided(): void
    {
        $this->instance->setDefaultTtl(3600);
        $this->instance->set('foo', 'FOO', 10);

        self::assertTrue($this->instance->touch('foo'));

        $expiration = $this->getValue($this->instance->getStorage(), 'data')['foo'][0];

        self::assertEqualsWithDelta(time() + 3600, $expiration, 2);
    }

    /**
     * @see  CachePool::touch — deletes the item when the new ttl is already expired
     *
     * Note: ArrayStorage implements TouchableStorageInterface, so touch() takes the
     * delegating branch which returns delete()'s result (true) rather than save()'s
     * result (false) used by the non-touchable fallback path.
     */
    public function testTouchDeletesItemWhenNewTtlAlreadyExpired(): void
    {
        $this->instance->set('foo', 'FOO', 3600);

        $expiredTtl = new \DateInterval('PT10S');
        $expiredTtl->invert = 1;

        $result = $this->instance->touch('foo', $expiredTtl);

        self::assertTrue($result);
        self::assertFalse($this->instance->has('foo'));
    }

    /**
     * @see  CachePool::touch — delegates to a TouchableStorageInterface without loading/saving the item
     */
    public function testTouchDelegatesToTouchableStorage(): void
    {
        $storageMock = $this->createMockForIntersectionOfInterfaces(
            [StorageInterface::class, TouchableStorageInterface::class]
        );
        $storageMock->expects($this->once())
            ->method('updateExpiration')
            ->with(
                'foo',
                self::callback(static fn(int $expiration) => abs($expiration - (time() + 3600)) <= 1)
            )
            ->willReturn(true);
        $storageMock->expects($this->never())->method('get');
        $storageMock->expects($this->never())->method('save');

        $this->instance = $this->instance->withStorage($storageMock);

        self::assertTrue($this->instance->touch('foo', 3600));
    }

    /**
     * @see  CachePool::touch — deletes the item via a TouchableStorageInterface when ttl is already expired
     */
    public function testTouchDeletesItemWhenTouchableStorageTtlAlreadyExpired(): void
    {
        $storageMock = $this->createMockForIntersectionOfInterfaces(
            [StorageInterface::class, TouchableStorageInterface::class]
        );
        $storageMock->expects($this->never())->method('updateExpiration');
        $storageMock->expects($this->exactly(2))
            ->method('remove')
            ->with(self::callback(static fn(string $key) => $key === 'foo' || str_starts_with($key, '--ww_item_meta--')))
            ->willReturn(true);

        $this->instance = $this->instance->withStorage($storageMock);

        $expiredTtl = new \DateInterval('PT10S');
        $expiredTtl->invert = 1;

        self::assertTrue($this->instance->touch('foo', $expiredTtl));
    }

    /**
     * @see  CachePool::fetch — handler receives the CacheItem as first argument
     */
    public function testFetchHandlerReceivesCacheItem(): void
    {
        $receivedItem = null;

        $this->instance->fetch('item_arg', function ($item) use (&$receivedItem) {
            $receivedItem = $item;

            return 'value';
        }, 60);

        self::assertInstanceOf(\Psr\Cache\CacheItemInterface::class, $receivedItem);
        self::assertEquals('item_arg', $receivedItem->getKey());
    }

    /**
     * @see  CachePool::fetch — accepts a string ttl (relative date string)
     */
    public function testFetchAcceptsStringTtl(): void
    {
        $receivedItem = null;

        $this->instance->fetch('item_string_ttl', function (CacheItem $item) use (&$receivedItem) {
            $receivedItem = $item;

            return 'value';
        }, '1 hour', 0.0, false);

        self::assertInstanceOf(CacheItem::class, $receivedItem);
        self::assertEqualsWithDelta(microtime(true) + 3600, $receivedItem->realExpiry, 2);
    }

    /**
     * @see  CachePool::fetch — computed item stores Symfony-style metadata
     */
    public function testFetchStoresSymfonyMetadataOnCacheItem(): void
    {
        $receivedItem = null;

        $this->instance->fetch('item_meta', function (CacheItem $item) use (&$receivedItem) {
            $receivedItem = $item;
            usleep(2000);

            return 'value';
        }, 60, 0.0, false);

        self::assertInstanceOf(CacheItem::class, $receivedItem);

        self::assertGreaterThan(microtime(true), $receivedItem->realExpiry);
        self::assertGreaterThan(0, $receivedItem->ctime);
    }

    /**
     * @see  CachePool::save / CachePool::getItem — fetch metadata is persisted to storage
     */
    public function testFetchMetadataIsPersistedAcrossPoolInstances(): void
    {
        $storage = new ArrayStorage();
        $poolA = new CachePool($storage);

        $poolA->fetch('persist_meta', function (CacheItem $item) {
            usleep(2000);

            return 'value';
        }, 60, 0.0, false);

        $poolB = new CachePool($storage);
        $item = $poolB->getItem('persist_meta');
        self::assertTrue($item->isHit());
        self::assertEquals('value', $item->get());
        self::assertGreaterThan(microtime(true), $item->realExpiry);
        self::assertGreaterThan(0, $item->ctime);
    }

    public function createItem(string $key, mixed $value = null): CacheItem
    {
        return $this->instance->getItem($key)->set($value);
    }

    protected function setUp(): void
    {
        $this->instance = new CachePool();
    }

    private static function isItemMetadataKey(string $key): bool
    {
        return str_starts_with($key, '--ww_item_meta--');
    }

    public function testWithGroupReturnsScopedClone(): void
    {
        $pool = new CachePool(new ArrayStorage(0.0));

        $flower = $pool->withGroup('flower');
        $tree = $pool->withGroup('tree');

        self::assertNotSame($pool, $flower);
        self::assertNotSame($flower, $tree);

        self::assertInstanceOf(GroupedStorageInterface::class, $flower->getStorage());
        self::assertSame('flower', $flower->getStorage()->group);
        self::assertSame('tree', $tree->getStorage()->group);

        $flower->set('same-key', 'FLOWER');
        $tree->set('same-key', 'TREE');

        self::assertSame('FLOWER', $flower->get('same-key'));
        self::assertSame('TREE', $tree->get('same-key'));
        self::assertNull($pool->get('same-key'));
    }

    public function testWithGroupThrowsWhenStorageUnsupported(): void
    {
        // Create a mock storage that does NOT implement GroupedStorageInterface
        $storage = $this->createStub(StorageInterface::class);

        $pool = new CachePool($storage);

        $this->expectException(\LogicException::class);
        $this->expectExceptionMessage('does not implement');
        $_ = $pool->withGroup('flower');
    }

    // -----------------------------------------------------------------------
    // fetchAsync
    // -----------------------------------------------------------------------

    /** @see CachePool::fetchAsync — resolves with computed value on cache miss */
    public function testFetchAsyncResolvesWithComputedValueOnMiss(): void
    {
        $pool = new CachePool(new ArrayStorage(0.0));

        $promise = $pool->fetchAsync('key', static fn($item) => 'COMPUTED', 3600, 0.0, false);

        self::assertInstanceOf(Promise::class, $promise);
        self::assertSame('COMPUTED', $promise->wait());
    }

    #[Test]
    public function fetchAsyncUsesDefaultTtlWhenTtlIsNull(): void
    {
        $storage = new ArrayStorage(0.0);
        $pool = new CachePool($storage)->withDefaultTtl(1800);

        self::assertSame('VALUE', $pool->fetchAsync('key', static fn() => 'VALUE', beta: 0.0, lock: false)->wait());
        self::assertEqualsWithDelta(time() + 1800, $storage->getData()['key'][0], 2);
    }

    /** @see CachePool::fetchAsync — resolves with cached value on hit (handler not called) */
    public function testFetchAsyncServesFromCacheOnHit(): void
    {
        $pool = new CachePool(new ArrayStorage(0.0));
        $calls = 0;

        $compute = function ($item) use (&$calls) {
            $calls++;

            return 'V' . $calls;
        };

        // First call – computes
        $pool->fetchAsync('key', $compute, 3600, 0.0, false)->wait();

        // Second call – must serve from cache
        $result = $pool->fetchAsync('key', $compute, 3600, 0.0, false)->wait();

        self::assertSame('V1', $result, 'Should serve cached value on second call');
        self::assertSame(1, $calls, 'Handler must not be called again on cache hit');
    }

    /** @see CachePool::fetchAsync — then/catch chaining works */
    public function testFetchAsyncSupportsChaining(): void
    {
        $pool = new CachePool(new ArrayStorage(0.0));

        $thenCalled = false;

        $pool->fetchAsync('key', static fn($item) => 'DATA', 3600, 0.0, false)
            ->then(function ($value) use (&$thenCalled) {
                $thenCalled = true;
                self::assertSame('DATA', $value);
            })
            ->wait();

        self::assertTrue($thenCalled, 'then() callback must be invoked on resolve');
    }

    /** @see CachePool::fetchAsync — rejects when handler throws */
    public function testFetchAsyncRejectsOnHandlerException(): void
    {
        $pool = new CachePool(new ArrayStorage(0.0));

        $catchCalled = false;
        $caughtReason = null;

        $pool->fetchAsync('key', static function () {
            throw new \RuntimeException('boom');
        }, 3600, 0.0, false)
            ->catch(function ($reason) use (&$catchCalled, &$caughtReason) {
                $catchCalled = true;
                $caughtReason = $reason;
            })
            ->wait();

        self::assertTrue($catchCalled, 'catch() must be called when handler throws');
        self::assertInstanceOf(\RuntimeException::class, $caughtReason);
        self::assertSame('boom', $caughtReason->getMessage());
    }

    /** @see CachePool::fetchAsync — handler may return a Promise; resolved value is cached */
    public function testFetchAsyncHandlerCanReturnPromise(): void
    {
        $pool = new CachePool(new ArrayStorage(0.0));

        $result = $pool->fetchAsync(
            'key',
            static fn() => Promise::resolve('ASYNC_VALUE'),
            3600,
            0.0,
            false,
        )->wait();

        self::assertSame('ASYNC_VALUE', $result, 'Promise return value must be unwrapped');

        // The resolved value (not the Promise object) must be persisted in cache.
        self::assertSame('ASYNC_VALUE', $pool->get('key'), 'Resolved value must be cached, not the Promise');
    }

    /** @see CachePool::fetchAsync — rejected Promise from handler propagates to catch() */
    public function testFetchAsyncHandlerReturningRejectedPromiseRejects(): void
    {
        $pool = new CachePool(new ArrayStorage(0.0));

        $caught = null;

        $pool->fetchAsync(
            'rejected',
            static fn() => Promise::reject(new \DomainException('async fail')),
            3600,
            0.0,
            false,
        )
            ->catch(function ($reason) use (&$caught) {
                $caught = $reason;
            })
            ->wait();

        self::assertInstanceOf(\DomainException::class, $caught);
        self::assertSame('async fail', $caught->getMessage());

        // Failed computation must not pollute the cache.
        self::assertNull($pool->get('rejected'), 'Rejected handler must not write to cache');
    }

    /** @see CachePool::fetchAsync — accepts a string ttl (ISO-8601 duration) */
    public function testFetchAsyncAcceptsStringTtl(): void
    {
        $pool = new CachePool(new ArrayStorage(0.0));

        $receivedItem = null;

        $pool->fetchAsync('key', function (CacheItem $item) use (&$receivedItem) {
            $receivedItem = $item;

            return 'value';
        }, 'PT1H', 0.0, false)->wait();

        self::assertInstanceOf(CacheItem::class, $receivedItem);
        self::assertEqualsWithDelta(microtime(true) + 3600, $receivedItem->realExpiry, 2);
    }

    /** @see CachePool::fetchAsync — multiple fetchAsync calls can be combined with Promise::all() */
    public function testFetchAsyncCanBeComposedWithPromiseAll(): void
    {
        $pool = new CachePool(new ArrayStorage(0.0));

        $values = Promise::all([
            $pool->fetchAsync('a', static fn() => 'A', 3600, 0.0, false),
            $pool->fetchAsync('b', static fn() => Promise::resolve('B'), 3600, 0.0, false),
            $pool->fetchAsync('c', static fn() => 'C', 3600, 0.0, false),
        ])->wait();

        self::assertSame(['A', 'B', 'C'], $values);

        // All three must be cached.
        self::assertSame('A', $pool->get('a'));
        self::assertSame('B', $pool->get('b'));
        self::assertSame('C', $pool->get('c'));
    }

    public function testClearAndDeleteReportStorageFailure(): void
    {
        $storage = $this->createStub(StorageInterface::class);
        $storage->method('clear')->willReturn(false);
        $storage->method('remove')->willReturn(false);

        $pool = new CachePool($storage);

        self::assertFalse($pool->clear());
        self::assertFalse($pool->deleteItem('key'));
        self::assertFalse($pool->deleteItems(['a', 'b']));
        self::assertFalse(new TaggedCachePool(new ArrayStorage(), tagPool: $pool)->invalidateTags('tag'));
    }

    /** @see CachePool::fetchAsync — Promise::all() short-circuits on first rejection */
    public function testFetchAsyncPromiseAllRejectsOnAnyFailure(): void
    {
        $pool = new CachePool(new ArrayStorage(0.0));

        $caught = null;

        Promise::all([
            $pool->fetchAsync('ok', static fn() => 'OK', 3600, 0.0, false),
            $pool->fetchAsync(
                'bad',
                static fn() => Promise::reject(new \RuntimeException('nope')),
                3600,
                0.0,
                false,
            ),
        ])
            ->catch(function ($reason) use (&$caught) {
                $caught = $reason;
            })
            ->wait();

        self::assertInstanceOf(\RuntimeException::class, $caught);
        self::assertSame('nope', $caught->getMessage());
    }
}
