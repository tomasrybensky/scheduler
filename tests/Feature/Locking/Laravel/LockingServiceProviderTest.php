<?php

use App\Locking\Laravel\CacheLockMutex;
use App\Locking\Mutex;
use Illuminate\Cache\RedisStore;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Redis;
use Psr\Clock\ClockInterface;
use Tests\Support\FakeClock;

it('resolves the cache lock mutex on the locks store by default', function () {
    expect(config('locking.store'))->toBe('locks')
        ->and(app(Mutex::class))->toBeInstanceOf(CacheLockMutex::class);
});

it('resolves the cache lock mutex on the redis lock store when configured', function () {
    config(['locking.store' => 'locks_redis']);

    expect(app(Mutex::class))->toBeInstanceOf(CacheLockMutex::class);
});

it('refuses to boot with a lock store that is not database or redis backed', function () {
    config(['locking.store' => 'array']);

    expect(fn () => app(Mutex::class))
        ->toThrow(InvalidArgumentException::class, 'Unsupported lock store [array]: Lock store must use the database or redis cache driver');
});

it('refuses to boot with an undefined lock store', function () {
    config(['locking.store' => 'missing']);

    expect(fn () => app(Mutex::class))->toThrow(InvalidArgumentException::class);
});

it('measures the refresh throttle on Carbon time even when another clock is bound', function () {
    Carbon::setTestNow(Carbon::createFromTimestamp(1_800_000_000));
    app()->instance(ClockInterface::class, new FakeClock);
    $lock = app(Mutex::class)->acquire('reports', 10);
    Carbon::setTestNow(Carbon::createFromTimestamp(1_800_000_002));

    $lock->refresh();

    expect(DB::table('cache_locks')->where('key', 'lock:reports')->value('expiration'))->toBe(1_800_000_012);
});

/**
 * Skips the test when no Redis server is reachable, like the Redis cases of the Mutex contract suite.
 */
function skipWithoutRedis(): void
{
    try {
        Redis::connection('locks')->client()->ping();
    } catch (Throwable) {
        test()->markTestSkipped('Redis is not available.');
    }
}

it('takes redis locks from the dedicated locks connection', function () {
    skipWithoutRedis();
    $store = Cache::store('locks_redis')->getStore();

    expect($store)->toBeInstanceOf(RedisStore::class)
        ->and($store->connection()->getName())->toBe('locks')
        ->and($store->lockConnection()->getName())->toBe('locks');
});

it('keeps the locks connection on its own Redis database when REDIS_URL is set', function () {
    skipWithoutRedis();
    putenv('REDIS_URL=redis://127.0.0.1:6379/0');
    $_ENV['REDIS_URL'] = $_SERVER['REDIS_URL'] = 'redis://127.0.0.1:6379/0';

    try {
        $this->refreshApplication();

        $selectedDatabase = Redis::connection('locks')->client()->getDbNum();
    } finally {
        putenv('REDIS_URL');
        unset($_ENV['REDIS_URL'], $_SERVER['REDIS_URL']);
    }

    expect($selectedDatabase)->toBe(15);
});
