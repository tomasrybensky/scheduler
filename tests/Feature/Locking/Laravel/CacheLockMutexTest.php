<?php

use App\Locking\Exceptions\LockLost;
use App\Locking\Laravel\CacheLockMutex;
use App\Locking\Laravel\CarbonClock;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

beforeEach(function () {
    Carbon::setTestNow(Carbon::createFromTimestamp(1_800_000_000));
    $this->mutex = new CacheLockMutex(Cache::store('locks')->getStore(), new CarbonClock);
});

/**
 * The expiration Laravel stored for the lock (whole Unix seconds).
 */
function storedExpiration(string $name): int
{
    return (int) DB::table('mutex_locks')->where('key', 'lock:'.$name)->value('expiration');
}

it('stores the lock in the mutex_locks table under the lock prefix', function () {
    $lock = $this->mutex->acquire('reports', 60);

    $this->assertDatabaseHas('mutex_locks', [
        'key' => 'lock:reports',
        'owner' => $lock->owner(),
        'expiration' => 1_800_000_060,
    ]);
});

it('reports an expiry no later than the one the store enforces', function () {
    Carbon::setTestNow(Carbon::createFromTimestamp(1_800_000_000.7));

    $lock = $this->mutex->acquire('reports', 60);

    expect($lock->expiresAt()->getTimestamp())->toBe(1_800_000_060)
        ->and($lock->expiresAt()->format('u'))->toBe('000000');
});

it('treats a refresh within a second of the last one as a no-op', function () {
    $lock = $this->mutex->acquire('reports', 60);
    Carbon::setTestNow(Carbon::now()->addMilliseconds(900));

    $lock->refresh(120);

    expect(storedExpiration('reports'))->toBe(1_800_000_060)
        ->and($lock->expiresAt()->getTimestamp())->toBe(1_800_000_060);
});

it('extends the stored lease when refreshed more than a second later', function () {
    $lock = $this->mutex->acquire('reports', 10);
    Carbon::setTestNow(Carbon::now()->addSeconds(2));

    $lock->refresh();

    expect(storedExpiration('reports'))->toBe(1_800_000_012)
        ->and($lock->expiresAt()->getTimestamp())->toBe(1_800_000_012);
});

it('measures the throttle from the last real refresh', function () {
    $lock = $this->mutex->acquire('reports', 10);
    Carbon::setTestNow(Carbon::now()->addSeconds(2));
    $lock->refresh();
    Carbon::setTestNow(Carbon::now()->addMilliseconds(500));

    $lock->refresh(60);

    expect(storedExpiration('reports'))->toBe(1_800_000_012);
});

it('throws LockLost when the lock was taken over inside the throttle window', function () {
    Carbon::setTestNow(Carbon::createFromTimestamp(1_800_000_000.9));
    $lock = $this->mutex->acquire('reports', 1);
    Carbon::setTestNow(Carbon::createFromTimestamp(1_800_000_001.2));
    $this->mutex->acquire('reports', 60);

    expect(fn () => $lock->refresh())->toThrow(LockLost::class);
});

it('rejects a refresh TTL below one second', function () {
    $lock = $this->mutex->acquire('reports', 60);

    expect(fn () => $lock->refresh(0))->toThrow(InvalidArgumentException::class);
});

it('rejects a cache store that is not backed by the database or redis driver', function (string $store) {
    expect(fn () => new CacheLockMutex(Cache::store($store)->getStore(), new CarbonClock))
        ->toThrow(InvalidArgumentException::class);
})->with(['array', 'file']);
