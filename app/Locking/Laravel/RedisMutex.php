<?php

namespace App\Locking\Laravel;

use App\Locking\AbstractMutex;
use App\Locking\Lock;
use DateTimeImmutable;
use Illuminate\Redis\Connections\PhpRedisConnection;
use Psr\Clock\ClockInterface;

/**
 * Mutex adapter for Redis, built on Laravel's phpredis connection:
 * SET NX PX to acquire, owner-checked Lua scripts to refresh and release.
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
        private readonly PhpRedisConnection $redis,
        private readonly ClockInterface $clock,
        private readonly string $prefix = 'lock:',
    ) {}

    public function acquire(string $name, int $ttlSeconds): ?Lock
    {
        $this->assertValidArguments($name, $ttlSeconds);

        $owner = $this->newOwnerToken();

        $acquired = (bool) $this->redis->set($this->key($name), $owner, 'PX', $ttlSeconds * 1000, 'NX');

        return $acquired ? new RedisLock($this, $name, $owner, $ttlSeconds, $this->expiry($ttlSeconds)) : null;
    }

    /**
     * @internal used by {@see RedisLock}
     */
    public function refreshIfOwned(string $name, string $owner, int $ttlSeconds): ?DateTimeImmutable
    {
        $refreshed = (int) $this->redis->eval(self::REFRESH_SCRIPT, 1, $this->key($name), $owner, $ttlSeconds * 1000);

        return $refreshed === 1 ? $this->expiry($ttlSeconds) : null;
    }

    /**
     * @internal used by {@see RedisLock}
     */
    public function releaseIfOwned(string $name, string $owner): bool
    {
        return (int) $this->redis->eval(self::RELEASE_SCRIPT, 1, $this->key($name), $owner) === 1;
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
