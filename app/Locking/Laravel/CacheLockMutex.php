<?php

namespace App\Locking\Laravel;

use App\Locking\AbstractMutex;
use App\Locking\Lock;
use Illuminate\Cache\DatabaseStore;
use Illuminate\Cache\Lock as LaravelLock;
use Illuminate\Cache\RedisStore;
use Illuminate\Contracts\Cache\Store;
use InvalidArgumentException;
use LogicException;

/**
 * Mutex adapter over Laravel's atomic cache locks (owner token, owner-checked release, refresh).
 *
 * Only durable, shared stores are accepted: the database driver (SQLite, MySQL, PostgreSQL) and
 * the redis driver. Anything else (array, file, memcached, dynamodb, failover...) is refused,
 * because a lock that lives in one process or one host does not stop a second scheduler.
 */
final class CacheLockMutex extends AbstractMutex
{
    private readonly DatabaseStore|RedisStore $store;

    /**
     * The clock is deliberately Carbon's, not the container's ClockInterface: Laravel's locks read
     * Carbon, and the refresh throttle in {@see CacheLock} is only safe on the same time source.
     *
     * @throws InvalidArgumentException when the store is not backed by the database or redis driver
     */
    public function __construct(Store $store, private readonly CarbonClock $clock = new CarbonClock)
    {
        if (! $store instanceof DatabaseStore && ! $store instanceof RedisStore) {
            throw new InvalidArgumentException('Lock store must use the database or redis cache driver; ['.$store::class.'] given.');
        }

        $this->store = $store;
    }

    public function acquire(string $name, int $ttlSeconds): ?Lock
    {
        $this->assertValidArguments($name, $ttlSeconds);

        $lock = $this->store->lock($name, $ttlSeconds, $this->newOwnerToken());

        if (! $lock instanceof LaravelLock) {
            throw new LogicException('Expected the cache store to return an '.LaravelLock::class.'; got ['.$lock::class.'].');
        }

        return CacheLock::acquire($lock, $name, $ttlSeconds, $this->clock);
    }
}
