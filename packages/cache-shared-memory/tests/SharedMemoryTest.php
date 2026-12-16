<?php

declare(strict_types=1);

namespace Thesis\Cache;

use Testo\Assert;
use Testo\Expect;
use Testo\Lifecycle\AfterTest;
use Testo\Test;
use Thesis\Async\Group;
use Thesis\Async\TimedOut;
use Thesis\Cache\SharedMemory\Internal\Segment;
use Time\Duration;
use function Thesis\Async\async;
use function Thesis\Async\delay;
use function Thesis\Async\now;
use function Thesis\Async\timeout;
use function Thesis\Async\virtualTime;
use function Thesis\Cache\Local\Tests\thrown;
use function Thesis\exceptionally;
use function Thesis\Time\ms;
use function Thesis\Time\sec;
use function Thesis\Time\toNs;
use function Thesis\Time\us;

#[Test]
final class SharedMemoryTest extends CacheContract
{
    private ?SharedMemory $cache = null;

    private int $key = 0;

    protected function createCache(int $size = 1024 * 1024, ?Duration $lease = null): SharedMemory
    {
        $this->key = random_int(1, 0x07_FF_FF_FF);

        return $this->cache = SharedMemory::create($this->key, $size, lease: $lease);
    }

    protected function ttl(): Duration
    {
        return ms(25);
    }

    #[AfterTest]
    public function destroy(): void
    {
        $this->cache?->destroy();
        $this->cache = null;
    }

    public function writesAndInvalidationsCrossHandles(): void
    {
        $cache = $this->createCache();
        $other = SharedMemory::open($this->key);
        $cache->set('', "\x00\xFF");
        Assert::same($other->get(''), "\x00\xFF");
        $other->delete('');
        Assert::null($cache->get(''));
        $other->set('foo', '');
        Assert::same($cache->get('foo', 'missing'), '');
    }

    public function createIsExclusiveAndDestroyAllowsReuse(): void
    {
        $cache = $this->createCache();
        $cache->set('a', 'v');
        $error = thrown(fn() => SharedMemory::create($this->key, size: 1024 * 1024));
        Assert::instanceOf($error, SharedMemoryException::class);
        Assert::same($cache->get('a'), 'v');
        $other = SharedMemory::open($this->key);
        $this->destroy();
        Assert::instanceOf(thrown(fn() => SharedMemory::open($this->key)), SharedMemoryException::class);
        $this->cache = SharedMemory::create($this->key, size: 1024 * 1024);
        Assert::null($this->cache->get('a'));
        Assert::instanceOf(thrown(static fn() => $other->get('a')), SharedMemoryException::class);
    }

    public function aHandledWarningCannotTurnAStorageFailureIntoAWait(): void
    {
        $cache = $this->createCache();
        $this->destroy();
        $handler = static fn() => true;
        set_error_handler($handler);

        try {
            $error = thrown(static fn() => timeout(ms(50), static fn() => $cache->get('a')));
            Assert::instanceOf($error, SharedMemoryException::class);
            $restored = set_error_handler(null);
            restore_error_handler();
            Assert::same($restored, $handler);
        } finally {
            restore_error_handler();
        }
    }

    public function destroyRemovesTheRemainingSemaphoresAfterAFailure(): void
    {
        $cache = $this->createCache(size: 20 + 3 * 4 * 16_384);
        $base = $this->key * 16;
        $first = exceptionally(static fn() => sem_get($base, permissions: 0o600));
        $last = exceptionally(static fn() => sem_get($base + 2, permissions: 0o600));
        exceptionally(static fn() => sem_remove($first));
        $this->cache = null;

        Assert::instanceOf(thrown($cache->destroy(...)), SharedMemoryException::class);
        Assert::instanceOf(thrown(fn() => SharedMemory::open($this->key)), SharedMemoryException::class);
        $error = thrown(static fn() => exceptionally(static fn() => sem_remove($last)));
        Assert::instanceOf($error, \ErrorException::class);
    }

    public function theOwnerCanFinishAnInterruptedCreation(): void
    {
        $key = random_int(1, 0x07_FF_FF_FF);
        $size = 20 + 4 * 64;
        $memory = exceptionally(static fn() => shmop_open($key, 'n', 0o600, $size));

        try {
            Assert::instanceOf(thrown(static fn() => SharedMemory::open($key)), SharedMemoryException::class);
            $wrongSize = thrown(static fn() => SharedMemory::recover($key, $size + 1, slotSize: 64));
            Assert::instanceOf($wrongSize, SharedMemoryException::class);
            $cache = SharedMemory::recover($key, $size, slotSize: 64, lease: sec(2));
        } catch (\Throwable $error) {
            @shmop_delete($memory);

            throw $error;
        }

        $this->cache = $cache;
        $cache->set('a', 'ready');
        $published = thrown(static fn() => SharedMemory::recover($key, $size, slotSize: 64, lease: sec(2)));
        Assert::instanceOf($published, SharedMemoryException::class);
        Assert::same(SharedMemory::open($key)->get('a'), 'ready');
        Assert::same(Segment::open($key)->lease, toNs(sec(2)));
    }

    public function recoveryReusesTheSemaphoresAndChecksThePartialHeader(): void
    {
        $size = 1024 * 1024;
        $this->createCache($size);
        $memory = exceptionally(fn() => shmop_open($this->key, 'w', 0, 0));
        // Reproduce a crash just before publication, with the rest of the header already written.
        shmop_write($memory, "\0", 0);
        $error = thrown(fn() => SharedMemory::recover($this->key, $size, slotSize: 8192));
        Assert::instanceOf($error, SharedMemoryException::class);
        Assert::instanceOf(thrown(fn() => SharedMemory::open($this->key)), SharedMemoryException::class);

        $recovered = SharedMemory::recover($this->key, $size);
        $recovered->set('a', 'recovered');
        Assert::same(SharedMemory::open($this->key)->get('a'), 'recovered');
    }

    public static function recoveryRefusesUnrelatedData(): void
    {
        $key = random_int(1, 0x07_FF_FF_FF);
        $size = 1024 * 1024 + 100;
        $memory = exceptionally(static fn() => shmop_open($key, 'n', 0o600, $size));

        try {
            shmop_write($memory, 'foreign', $size - 7);
            $error = thrown(static fn() => SharedMemory::recover($key, $size));
            Assert::instanceOf($error, SharedMemoryException::class);
            Assert::same(shmop_read($memory, $size - 7, 7), 'foreign');
        } finally {
            exceptionally(static fn() => shmop_delete($memory));
        }
    }

    public static function invalidParametersFailBeforeAllocating(): void
    {
        $key = random_int(1, 0x07_FF_FF_FF);
        Assert::instanceOf(thrown(static fn() => SharedMemory::open(0)), \ValueError::class);
        Assert::instanceOf(thrown(static fn() => SharedMemory::create($key, 10)), \ValueError::class);
        $error = thrown(static fn() => SharedMemory::create($key, 1000, slotSize: 0));
        Assert::instanceOf($error, \ValueError::class);
        $error = thrown(static fn() => SharedMemory::create($key, 1024 * 1024, lease: sec(0)));
        Assert::instanceOf($error, \ValueError::class);
        Assert::instanceOf(thrown(static fn() => SharedMemory::open($key)), SharedMemoryException::class);
    }

    public static function unrelatedSegmentCannotBeOpened(): void
    {
        $key = random_int(1, 0x07_FF_FF_FF);
        $memory = exceptionally(static fn() => shmop_open($key, 'n', 0o600, 1024));

        try {
            $error = thrown(static fn() => SharedMemory::open($key));
            Assert::instanceOf($error, SharedMemoryException::class);
        } finally {
            exceptionally(static fn() => shmop_delete($memory));
        }
    }

    public function oneBucketCanReuseSlotsWithoutMixingKeys(): void
    {
        $cache = $this->createCache(size: 65_600);

        foreach (['a', 'b', 'c', 'd'] as $key) {
            $cache->set($key, $key);
        }
        $cache->delete('a');
        $cache->set('d', 'new');
        $cache->set('e', 'e');
        Assert::same($cache->get('b'), 'b');
        Assert::same($cache->get('c'), 'c');
        Assert::same($cache->get('d'), 'new');
        Assert::same($cache->get('e'), 'e');
        $cache->set('f', 'f');
        Assert::null($cache->get('b'));
        Assert::same($cache->get('c'), 'c');
        Assert::same($cache->get('d'), 'new');
        Assert::same($cache->get('e'), 'e');
        Assert::same($cache->get('f'), 'f');
    }

    public function anExpiredSlotIsReusedBeforeAnOlderLiveEntry(): void
    {
        $cache = $this->createCache(size: 65_600);
        $cache->set('a', 'a');
        $cache->set('b', 'b', ms(1));
        $cache->set('c', 'c');
        $cache->set('d', 'd');
        delay(ms(5));
        $cache->set('e', 'e');
        Assert::same($cache->get('a'), 'a');
        Assert::null($cache->get('b'));
        Assert::same($cache->get('e'), 'e');
    }

    public function theLastSlotFitsExactlyAndCannotOverflow(): void
    {
        $key = random_int(1, 0x07_FF_FF_FF);
        $this->cache = SharedMemory::create($key, size: 20 + 4 * 64, slotSize: 64);
        $cache = SharedMemory::open($key);

        foreach (['a', 'b', 'c', 'd'] as $name) {
            $cache->set($name, str_repeat($name, 30));
        }

        $error = thrown(static fn() => $cache->set('d', str_repeat('x', 31)));
        Assert::instanceOf($error, SharedMemoryException::class);
        Assert::same($cache->get('d'), str_repeat('d', 30));
        Assert::same($cache->get('c'), str_repeat('c', 30));
        $cache->delete('d');
        $error = thrown(static fn() => $cache->getOrCompute('d', static fn() => str_repeat('x', 31)));
        Assert::instanceOf($error, SharedMemoryException::class);
        Assert::null($cache->get('d'));
        Assert::same(timeout(sec(1), static fn() => $cache->getOrCompute('d', static fn() => 'ok')), 'ok');
    }

    public function aCancelledWaiterDoesNotInvalidateTheOwner(): void
    {
        $cache = $this->createCache();
        async(static function (Group $group) use ($cache) {
            $owner = $group->task(static fn() => $cache->getOrCompute('a', static function () {
                delay(ms(50));

                return 'first';
            }));
            delay(ms(1));
            $wait = static fn() => $cache->getOrCompute('a', static fn() => 'b');
            $error = thrown(static fn() => timeout(ms(5), $wait));
            Assert::instanceOf($error, TimedOut::class);
            Assert::same($owner->await(), 'first');
            Assert::same($cache->get('a'), 'first');
        });
    }

    public function oversizedWritePreservesThePreviousValue(): void
    {
        $cache = $this->createCache();
        $cache->set('a', 'old');
        $error = thrown(static fn() => $cache->set('a', str_repeat('x', 16_384)));
        Assert::instanceOf($error, SharedMemoryException::class);
        Assert::same($cache->get('a'), 'old');
        $cache->set('a', str_repeat('x', 16_384), sec(0));
        Assert::null($cache->get('a'));
    }

    public function loadAndTtlRunOutsideTheLock(): void
    {
        $cache = $this->createCache(size: 65_600);
        $other = SharedMemory::open($this->key);
        $value = $cache->getOrCompute('a', static function () use ($other) {
            Assert::null($other->get('a'));
            $other->set('b', 'different');

            return 'old';
        }, static function () use ($other) {
            $other->set('a', 'new');

            return null;
        });
        Assert::same($value, 'old');
        Assert::same($cache->get('a'), 'new');
        Assert::same($cache->get('b'), 'different');
    }

    public function takeOnAMissLeavesThePendingLoadAlone(): void
    {
        $cache = $this->createCache();
        $other = SharedMemory::open($this->key);
        $cache->getOrCompute('a', static function () use ($other) {
            Assert::same($other->take('a', 'missing'), 'missing');

            return 'loaded';
        });

        Assert::same($other->take('a'), 'loaded');
        Assert::null($cache->get('a'));
    }

    public function deletionDuringLoadPreventsStalePublication(): void
    {
        $cache = $this->createCache();
        $other = SharedMemory::open($this->key);
        $value = $cache->getOrCompute('a', static function () use ($other) {
            $other->delete('a');

            return 'old';
        });
        Assert::same($value, 'old');
        Assert::null($cache->get('a'));
    }

    public function aNewSegmentStoresTheDefaultLease(): void
    {
        $this->createCache();

        Assert::same(Segment::open($this->key)->lease, toNs(sec(30)));
    }

    public function expiredOwnerCannotOverwriteItsSuccessor(): void
    {
        $cache = $this->createCache(lease: ms(10));
        $other = SharedMemory::open($this->key);
        $cache->getOrCompute('a', static function () use ($other) {
            delay(ms(20));
            $other->getOrCompute('a', static fn() => 'new');

            return 'old';
        });
        Assert::same($cache->get('a'), 'new');
    }

    public function failedAndCancelledLoadsAllowImmediateRetry(): void
    {
        $cache = $this->createCache();
        $failure = new \RuntimeException();
        $error = thrown(static fn() => $cache->getOrCompute('a', static fn() => throw $failure));
        Assert::true($error === $failure);
        $error = thrown(static fn() => timeout(ms(5), static fn() => $cache->getOrCompute('a', static function () {
            delay(sec(10));

            return 'late';
        })));
        Assert::instanceOf($error, TimedOut::class);
        $value = timeout(sec(1), static fn() => $cache->getOrCompute('a', static fn() => 'retry'));
        Assert::same($value, 'retry');
    }

    public function concurrentFibersShareTheLoadWithCappedBackoff(): void
    {
        $cache = $this->createCache();
        $wait = virtualTime(static fn() => async(static function (Group $group) use ($cache) {
            $owner = $group->task(static fn() => $cache->getOrCompute('a', static function () {
                delay(ms(10));

                return 'done';
            }));
            delay(ms(1));
            $start = now();
            $value = $cache->getOrCompute('a', static fn() => Assert::fail('Duplicate load.'));
            Assert::same($value, $owner->await());

            return now()->sub($start);
        }));

        Assert::equals($wait, us(100 + 200 + 400 + 800 + 1600 + 3200 + 5000));
    }

    public function recursiveLoadFailsWithoutWaitingForItself(): void
    {
        $cache = $this->createCache();
        Expect::exception(\LogicException::class);
        $cache->getOrCompute('a', static fn() => $cache->getOrCompute('a', static fn() => 'nested'));
    }
}
