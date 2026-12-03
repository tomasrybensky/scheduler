<?php

use App\Locking\Laravel\CacheLockMutex;
use App\Locking\Laravel\CarbonClock;
use App\Locking\Lock;
use Illuminate\Cache\ArrayStore;
use Illuminate\Cache\Repository;
use Illuminate\Console\Scheduling\CacheEventMutex;
use Illuminate\Console\Scheduling\CacheSchedulingMutex;
use Illuminate\Console\Scheduling\Event;
use Illuminate\Contracts\Cache\Factory as CacheFactory;
use Illuminate\Contracts\Cache\LockProvider;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;

/**
 * The claims on the solution page, asserted against the real classes on the real lock store:
 * Laravel's scheduler mutex as it ships (CacheEventMutex, behind withoutOverlapping()) next to
 * my Mutex as my runner uses it.
 *
 * Time moves on Carbon, which every side reads, instead of sleeping.
 */
beforeEach(fn () => Carbon::setTestNow(Carbon::now()));

function lockStore(): LockProvider
{
    $store = Cache::store('locks')->getStore();
    assert($store instanceof LockProvider);

    return $store;
}

function myMutex(): CacheLockMutex
{
    return new CacheLockMutex(lockStore(), new CarbonClock);
}

function laravelEventMutex(): CacheEventMutex
{
    return (new CacheEventMutex(app(CacheFactory::class)))->useStore('locks');
}

/**
 * @param  int|null  $leaseSeconds  null keeps withoutOverlapping()'s default, 1440 minutes
 */
function scheduledEvent(string $name, ?int $leaseSeconds): Event
{
    $event = (new Event(laravelEventMutex(), 'reports:daily'))->withoutOverlapping()->createMutexNameUsing($name);

    if ($leaseSeconds !== null) {
        // withoutOverlapping() takes minutes; CacheEventMutex computes expiresAt * 60, so this is 3 s on the same code path
        $event->expiresAt = $leaseSeconds / 60;
    }

    return $event;
}

function passSeconds(int $seconds): void
{
    Carbon::setTestNow(Carbon::now()->addSeconds($seconds));
}

describe('the stolen lock: A outlives its 3 s lease, B takes over, A finishes, C is due', function () {
    it('Laravel: A deletes B\'s lock, so C runs next to B', function () {
        $event = scheduledEvent('laravel', 3);
        $mutex = laravelEventMutex();

        expect($mutex->create($event))->toBeTrue();     // A
        passSeconds(4);
        expect($mutex->create($event))->toBeTrue();     // B takes over

        $mutex->forget($event);                          // A finishes: forceRelease() by key

        expect($mutex->create($event))->toBeTrue();     // C runs next to B
    });

    it('my runner: A\'s release returns false, B keeps the lock, C gets null', function () {
        $mutex = myMutex();

        $a = $mutex->acquire('mine', 3);
        passSeconds(4);
        $b = $mutex->acquire('mine', 3);

        expect($a)->toBeInstanceOf(Lock::class)
            ->and($b)->toBeInstanceOf(Lock::class)
            ->and($a?->release())->toBeFalse()
            ->and($mutex->acquire('mine', 3))->toBeNull();
    });
});

describe('the crashed task: A dies holding the lock, B is due 4 s later', function () {
    it('Laravel: B is blocked by the 24 h default lease', function () {
        $event = scheduledEvent('crash-laravel', null);
        $mutex = laravelEventMutex();

        $mutex->create($event);                          // A, then nobody releases
        passSeconds(4);

        expect($mutex->create($event))->toBeFalse();
    });

    it('my runner: B runs after one short lease', function () {
        $mutex = myMutex();

        $mutex->acquire('crash-mine', 3);
        passSeconds(4);

        expect($mutex->acquire('crash-mine', 3))->toBeInstanceOf(Lock::class);
    });
});

describe('two servers, one minute: Laravel\'s onOneServer()', function () {
    it('runs once with a shared store', function () {
        $event = scheduledEvent('shared', null);
        $minute = Carbon::parse('2026-12-02 03:00');
        [$hostA, $hostB] = [new CacheSchedulingMutex(app(CacheFactory::class)), new CacheSchedulingMutex(app(CacheFactory::class))];

        expect($hostA->useStore('locks')->create($event, $minute))->toBeTrue()
            ->and($hostB->useStore('locks')->create($event, $minute))->toBeFalse();
    });

    it('runs on every host, with no error, when each host has its own store', function () {
        $event = scheduledEvent('per-host', null);
        $minute = Carbon::parse('2026-12-02 03:00');
        $hostStore = fn (): CacheFactory => new class(new Repository(new ArrayStore)) implements CacheFactory
        {
            public function __construct(private Repository $repository) {}

            public function store($name = null): Repository
            {
                return $this->repository;
            }
        };

        expect((new CacheSchedulingMutex($hostStore()))->create($event, $minute))->toBeTrue()
            ->and((new CacheSchedulingMutex($hostStore()))->create($event, $minute))->toBeTrue();
    });
});
