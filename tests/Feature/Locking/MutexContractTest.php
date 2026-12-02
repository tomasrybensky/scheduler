<?php

use App\Locking\Exceptions\LockLost;
use App\Locking\Exceptions\LockNotAcquired;
use App\Locking\Laravel\DatabaseMutex;
use App\Locking\Laravel\RedisMutex;
use App\Locking\Mutex;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Redis;
use Tests\Support\FakeClock;
use Tests\Support\InMemoryMutex;

/**
 * One contract, every store. Each dataset entry returns:
 *  - mutex:   the store under test
 *  - expire:  makes the named lock expire (each store expires in its own way)
 *  - advance: lets the given number of seconds pass for the store
 */
dataset('mutexes', [
    'in-memory' => function (): array {
        $clock = new FakeClock;

        return [
            'mutex' => new InMemoryMutex($clock),
            'expire' => fn (string $name) => $clock->advance(3600),
            'advance' => fn (int $seconds) => $clock->advance($seconds),
        ];
    },
    'database' => function (): array {
        $clock = new FakeClock;

        return [
            'mutex' => new DatabaseMutex(DB::connection(), $clock, pruneLottery: [0, 1]),
            'expire' => fn (string $name) => $clock->advance(3600),
            'advance' => fn (int $seconds) => $clock->advance($seconds),
        ];
    },
    'mysql' => function (): array {
        $clock = new FakeClock;

        return [
            'mutex' => new DatabaseMutex(mysqlForLockTests(), $clock, pruneLottery: [0, 1]),
            'expire' => fn (string $name) => $clock->advance(3600),
            'advance' => fn (int $seconds) => $clock->advance($seconds),
        ];
    },
    'redis' => function (): array {
        $redis = redisForLockTests();

        return [
            'mutex' => new RedisMutex(Redis::connection('locks'), new FakeClock),
            'expire' => function (string $name) use ($redis): void {
                $redis->pexpire('lock:'.$name, 1);
                usleep(5_000);
            },
            'advance' => function (int $seconds) use ($redis): void {
                $prefix = (string) $redis->getOption(\Redis::OPT_PREFIX);

                foreach ($redis->keys('lock:*') as $key) {
                    $key = substr($key, strlen($prefix));
                    $redis->pexpire($key, max(1, $redis->pttl($key) - $seconds * 1000));
                }

                usleep(5_000);
            },
        ];
    },
]);

it('acquires a free lock and returns a handle with a 32-char hex owner', function (array $store) {
    /** @var Mutex $mutex */
    $mutex = $store['mutex'];

    $lock = $mutex->acquire('reports', 60);

    expect($lock)->not->toBeNull()
        ->and($lock->name())->toBe('reports')
        ->and($lock->owner())->toMatch('/^[0-9a-f]{32}$/');
})->with('mutexes');

it('returns null while another owner holds the lock', function (array $store) {
    $store['mutex']->acquire('reports', 60);

    $second = $store['mutex']->acquire('reports', 60);

    expect($second)->toBeNull();
})->with('mutexes');

it('gives every acquire a different owner token', function (array $store) {
    $first = $store['mutex']->acquire('reports', 60);
    $first->release();

    $second = $store['mutex']->acquire('reports', 60);

    expect($second->owner())->not->toBe($first->owner());
})->with('mutexes');

it('lets a new owner take over an expired lock', function (array $store) {
    $store['mutex']->acquire('reports', 60);
    ($store['expire'])('reports');

    $takeover = $store['mutex']->acquire('reports', 60);

    expect($takeover)->not->toBeNull();
})->with('mutexes');

it('does not let the previous owner release a taken-over lock', function (array $store) {
    $previous = $store['mutex']->acquire('reports', 60);
    ($store['expire'])('reports');
    $store['mutex']->acquire('reports', 60);

    $released = $previous->release();

    expect($released)->toBeFalse()
        ->and($store['mutex']->acquire('reports', 60))->toBeNull();
})->with('mutexes');

it('throws LockLost when the previous owner refreshes a taken-over lock', function (array $store) {
    $previous = $store['mutex']->acquire('reports', 60);
    ($store['expire'])('reports');
    $store['mutex']->acquire('reports', 60);

    expect(fn () => $previous->refresh())->toThrow(LockLost::class);
})->with('mutexes');

it('throws LockLost when refreshing an expired lock nobody took over', function (array $store) {
    $lock = $store['mutex']->acquire('reports', 60);
    ($store['expire'])('reports');

    expect(fn () => $lock->refresh())->toThrow(LockLost::class);
})->with('mutexes');

it('returns false when releasing an expired lock', function (array $store) {
    $lock = $store['mutex']->acquire('reports', 60);
    ($store['expire'])('reports');

    expect($lock->release())->toBeFalse();
})->with('mutexes');

it('extends the lease on refresh so a later acquire still fails', function (array $store) {
    $lock = $store['mutex']->acquire('reports', 10);
    ($store['advance'])(8);

    $lock->refresh(10);
    ($store['advance'])(8);

    expect($store['mutex']->acquire('reports', 10))->toBeNull();
})->with('mutexes');

it('keeps the lock when a refresh does not move the expiry', function (array $store) {
    $lock = $store['mutex']->acquire('reports', 60);

    $lock->refresh(60);
    $lock->refresh(60);

    expect($store['mutex']->acquire('reports', 60))->toBeNull();
})->with('mutexes');

it('releases the lock after synchronized even when the callback throws', function (array $store) {
    $run = fn () => $store['mutex']->synchronized('reports', 60, function (): never {
        throw new RuntimeException('boom');
    });

    expect($run)->toThrow(RuntimeException::class, 'boom')
        ->and($store['mutex']->acquire('reports', 60))->not->toBeNull();
})->with('mutexes');

it('returns the callback result from synchronized', function (array $store) {
    $result = $store['mutex']->synchronized('reports', 60, fn () => 'done');

    expect($result)->toBe('done');
})->with('mutexes');

it('throws LockNotAcquired from synchronized when the lock is held', function (array $store) {
    $store['mutex']->acquire('reports', 60);

    expect(fn () => $store['mutex']->synchronized('reports', 60, fn () => 'done'))
        ->toThrow(LockNotAcquired::class);
})->with('mutexes');

it('rejects a name longer than 191 characters', function (array $store) {
    expect(fn () => $store['mutex']->acquire(str_repeat('a', 192), 60))
        ->toThrow(InvalidArgumentException::class);
})->with('mutexes');

it('rejects a TTL below one second', function (array $store) {
    expect(fn () => $store['mutex']->acquire('reports', 0))
        ->toThrow(InvalidArgumentException::class);
})->with('mutexes');

/**
 * The phpredis client for the "locks" connection, on an emptied test database.
 * Skips the test when Redis isn't reachable.
 */
function redisForLockTests(): \Redis
{
    try {
        $redis = Redis::connection('locks')->client();
        $redis->ping();
    } catch (Throwable) {
        test()->markTestSkipped('Redis is not available.');
    }

    if ($redis->getDbNum() !== 15) {
        test()->markTestSkipped('The locks connection is not on Redis database 15; refusing to flush it.');
    }

    $redis->flushDB();

    return $redis;
}

/**
 * Opt-in MySQL run of the contract: set LOCK_TEST_MYSQL_DATABASE (and optionally LOCK_TEST_MYSQL_HOST,
 * _PORT, _USER, _PASSWORD). Uses a TEMPORARY table, so nothing persists in that database. The schema
 * mirrors the create_mutex_locks_table migration with MySQL's default Laravel collation.
 */
function mysqlForLockTests(): ConnectionInterface
{
    $database = getenv('LOCK_TEST_MYSQL_DATABASE');

    if ($database === false || $database === '') {
        test()->markTestSkipped('Set LOCK_TEST_MYSQL_DATABASE to run the contract against MySQL.');
    }

    config(['database.connections.lock_test_mysql' => [
        'driver' => 'mysql',
        'host' => getenv('LOCK_TEST_MYSQL_HOST') ?: '127.0.0.1',
        'port' => getenv('LOCK_TEST_MYSQL_PORT') ?: '3306',
        'database' => $database,
        'username' => getenv('LOCK_TEST_MYSQL_USER') ?: 'root',
        'password' => getenv('LOCK_TEST_MYSQL_PASSWORD') ?: '',
        'charset' => 'utf8mb4',
        'collation' => 'utf8mb4_unicode_ci',
    ]]);

    $connection = DB::connection('lock_test_mysql');
    $connection->statement('DROP TEMPORARY TABLE IF EXISTS mutex_locks');
    $connection->statement('CREATE TEMPORARY TABLE mutex_locks (
        name VARCHAR(191) NOT NULL PRIMARY KEY,
        owner VARCHAR(64) NOT NULL,
        expires_at BIGINT UNSIGNED NOT NULL,
        INDEX mutex_locks_expires_at_index (expires_at)
    ) DEFAULT CHARSET utf8mb4 COLLATE utf8mb4_unicode_ci');

    return $connection;
}
