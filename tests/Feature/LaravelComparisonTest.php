<?php

use App\Locking\Laravel\CacheLockMutex;
use App\Locking\Laravel\CarbonClock;
use App\Locking\Laravel\Scheduling\OwnedEventMutex;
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
 *
 *  - level 0: Laravel's scheduler mutex as it ships (CacheEventMutex, behind withoutOverlapping());
 *  - level 1: my Mutex bound into Laravel's scheduler (OwnedEventMutex), one instance per process;
 *  - level 2: my Mutex as my runner uses it.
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

function levelTwoMutex(): CacheLockMutex
{
    return new CacheLockMutex(lockStore(), new CarbonClock);
}

/** What one schedule:run process gets when my Mutex is bound (level 1). */
function levelOneProcess(): OwnedEventMutex
{
    return new OwnedEventMutex(levelTwoMutex(), lockStore());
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
        // withoutOverlapping() takes minutes; both mutexes compute expiresAt * 60, so this is 3 s on the same code path
        $event->expiresAt = $leaseSeconds / 60;
    }

    return $event;
}

function passSeconds(int $seconds): void
{
    Carbon::setTestNow(Carbon::now()->addSeconds($seconds));
}

describe('the stolen lock: A outlives its 3 s lease, B takes over, A finishes, C is due', function () {
    it('level 0: A deletes B\'s lock, so C runs next to B', function () {
        $event = scheduledEvent('level0', 3);
        $mutex = laravelEventMutex();

        expect($mutex->create($event))->toBeTrue();     // A
        passSeconds(4);
        expect($mutex->create($event))->toBeTrue();     // B takes over

        $mutex->forget($event);                          // A finishes: forceRelease() by key

        expect($mutex->create($event))->toBeTrue();     // C runs next to B
    });

    it('level 1: A releases through its own handle, B keeps the lock, C is skipped', function () {
        $event = scheduledEvent('level1', 3);
        [$a, $b, $c] = [levelOneProcess(), levelOneProcess(), levelOneProcess()];

        expect($a->create($event))->toBeTrue();
        passSeconds(4);
        expect($b->create($event))->toBeTrue();

        $a->forget($event);

        expect($c->create($event))->toBeFalse();
    });

    it('level 2: A\'s release returns false, B keeps the lock, C gets null', function () {
        $mutex = levelTwoMutex();

        $a = $mutex->acquire('level2', 3);
        passSeconds(4);
        $b = $mutex->acquire('level2', 3);

        expect($a)->toBeInstanceOf(Lock::class)
            ->and($b)->toBeInstanceOf(Lock::class)
            ->and($a?->release())->toBeFalse()
            ->and($mutex->acquire('level2', 3))->toBeNull();
    });
});

describe('the crashed task: A dies holding the lock, B is due 4 s later', function () {
    it('level 0: B is blocked by the 24 h default lease', function () {
        $event = scheduledEvent('crash0', null);
        $mutex = laravelEventMutex();

        $mutex->create($event);                          // A, then nobody releases
        passSeconds(4);

        expect($mutex->create($event))->toBeFalse();
    });

    it('level 1: B is blocked too, because the binding cannot renew a shorter lease', function () {
        $event = scheduledEvent('crash1', null);

        levelOneProcess()->create($event);
        passSeconds(4);

        expect(levelOneProcess()->create($event))->toBeFalse();
    });

    it('level 2: B runs after one short lease', function () {
        $mutex = levelTwoMutex();

        $mutex->acquire('crash2', 3);
        passSeconds(4);

        expect($mutex->acquire('crash2', 3))->toBeInstanceOf(Lock::class);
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
