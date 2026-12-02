<?php

use App\Locking\Laravel\CacheLockMutex;
use App\Locking\Laravel\CarbonClock;
use App\Locking\Laravel\LockingServiceProvider;
use App\Locking\Laravel\Scheduling\LockStoreSchedulingMutex;
use App\Locking\Laravel\Scheduling\OwnedEventMutex;
use App\Locking\Mutex;
use Illuminate\Console\Scheduling\CacheEventMutex;
use Illuminate\Console\Scheduling\Event;
use Illuminate\Console\Scheduling\EventMutex;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Console\Scheduling\SchedulingMutex;
use Illuminate\Contracts\Cache\LockProvider;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;

/**
 * One OwnedEventMutex per process, as in real life: each schedule:run builds its own.
 */
function ownedEventMutex(): OwnedEventMutex
{
    $store = Cache::store('locks')->getStore();
    assert($store instanceof LockProvider);

    return new OwnedEventMutex(new CacheLockMutex($store, new CarbonClock), $store);
}

function overlappingEvent(int $leaseSeconds = 3): Event
{
    $event = (new Event(new CacheEventMutex(app('cache')), 'reports:daily'))->withoutOverlapping();
    $event->expiresAt = $leaseSeconds / 60; // @phpstan-ignore assign.propertyType

    return $event;
}

beforeEach(fn () => Carbon::setTestNow(Carbon::now()));

it('is what Laravel\'s scheduler uses once bound', function () {
    $event = app(Schedule::class)->command('inspire')->withoutOverlapping();

    expect($event->mutex)->toBeInstanceOf(OwnedEventMutex::class)
        ->and(app(SchedulingMutex::class))->toBeInstanceOf(LockStoreSchedulingMutex::class);
});

it('keeps the run after an expired one: A\'s late finish does not delete B\'s lock', function () {
    $event = overlappingEvent();
    [$processA, $processB, $processC] = [ownedEventMutex(), ownedEventMutex(), ownedEventMutex()];

    expect($processA->create($event))->toBeTrue();
    Carbon::setTestNow(Carbon::now()->addSeconds(4));            // A's lease runs out, A still working
    expect($processB->create($event))->toBeTrue();               // B takes over

    $processA->forget($event);                                   // A finishes

    expect($processC->create($event))->toBeFalse()               // B still holds it: C is skipped
        ->and($processC->exists($event))->toBeTrue();
});

it('releases its own lock in the same process', function () {
    $event = overlappingEvent();
    $process = ownedEventMutex();

    $process->create($event);
    $process->forget($event);

    expect(ownedEventMutex()->create($event))->toBeTrue();
});

it('falls back to Laravel\'s release by key in a process that never held the lock (schedule:finish)', function () {
    $event = overlappingEvent();

    ownedEventMutex()->create($event);
    ownedEventMutex()->forget($event);                           // background task: another process

    expect(ownedEventMutex()->create($event))->toBeTrue();
});

it('takes its lease from withoutOverlapping(), in whole minutes by default', function () {
    $event = (new Event(new CacheEventMutex(app('cache')), 'reports:daily'))->withoutOverlapping(10);

    ownedEventMutex()->create($event);
    Carbon::setTestNow(Carbon::now()->addMinutes(9));
    expect(ownedEventMutex()->create($event))->toBeFalse();

    Carbon::setTestNow(Carbon::now()->addMinutes(2));
    expect(ownedEventMutex()->create($event))->toBeTrue();
});

it('lets one server claim a minute for onOneServer()', function () {
    $mutex = new LockStoreSchedulingMutex(app(Mutex::class));
    $event = new Event(new CacheEventMutex(app('cache')), 'reports:daily');
    $minute = Carbon::parse('2026-12-02 03:00:00');

    expect($mutex->create($event, $minute))->toBeTrue()
        ->and($mutex->create($event, $minute))->toBeFalse()
        ->and($mutex->exists($event, $minute))->toBeTrue()
        ->and($mutex->create($event, $minute->copy()->addMinute()))->toBeTrue();
});

it('can be switched off', function () {
    config(['locking.bind_laravel_scheduler' => false]);
    $this->app->forgetInstance(EventMutex::class);
    $this->app->offsetUnset(EventMutex::class);
    (new LockingServiceProvider($this->app))->register();

    expect($this->app->bound(EventMutex::class))->toBeFalse();
});
