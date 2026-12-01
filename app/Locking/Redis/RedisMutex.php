<?php

namespace App\Locking\Redis;

use App\Locking\AbstractMutex;
use App\Locking\Lock;
use DateTimeImmutable;
use Psr\Clock\ClockInterface;
use Redis;

/**
 * Lock store backed by Redis: SET NX PX to acquire, owner-checked Lua scripts to refresh and release.
 *
 * Expiry runs on Redis server time; the clock is only used to report expiresAt().
 * Correct only if Redis does not evict or lose the keys: maxmemory-policy noeviction,
 * a database not shared with the cache, persistence enabled.
 */
final class RedisMutex extends AbstractMutex
{
    private const REFRESH_SCRIPT = <<<'LUA'
        if redis.call('get', KEYS[1]) == ARGV[1] then
            return redis.call('pexpire', KEYS[1], ARGV[2])
        end
        return 0
        LUA;

    private const RELEASE_SCRIPT = <<<'LUA'
        if redis.call('get', KEYS[1]) == ARGV[1] then
            return redis.call('del', KEYS[1])
        end
        return 0
        LUA;

    public function __construct(
        private readonly Redis $redis,
        private readonly ClockInterface $clock,
        private readonly string $prefix = 'lock:',
    ) {}

    public function acquire(string $name, int $ttlSeconds): ?Lock
    {
        $this->assertValidArguments($name, $ttlSeconds);

        $owner = $this->newOwnerToken();
        $acquired = $this->redis->set($this->key($name), $owner, ['nx', 'px' => $ttlSeconds * 1000]);

        if ($acquired !== true) {
            return null;
        }

        return new RedisLock($this, $name, $owner, $ttlSeconds, $this->expiry($ttlSeconds));
    }

    /**
     * @internal used by {@see RedisLock}
     */
    public function refreshIfOwned(string $name, string $owner, int $ttlSeconds): ?DateTimeImmutable
    {
        $refreshed = $this->redis->eval(self::REFRESH_SCRIPT, [$this->key($name), $owner, $ttlSeconds * 1000], 1);

        return $refreshed === 1 ? $this->expiry($ttlSeconds) : null;
    }

    /**
     * @internal used by {@see RedisLock}
     */
    public function releaseIfOwned(string $name, string $owner): bool
    {
        return $this->redis->eval(self::RELEASE_SCRIPT, [$this->key($name), $owner], 1) === 1;
    }

    private function key(string $name): string
    {
        return $this->prefix.$name;
    }

    private function expiry(int $ttlSeconds): DateTimeImmutable
    {
        return $this->clock->now()->modify("+{$ttlSeconds} seconds");
    }
}
