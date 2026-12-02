<?php

namespace App\Demo;

use App\Locking\Laravel\Scheduling\OwnedEventMutex;
use App\Locking\Lock;
use App\Locking\Mutex;
use Closure;
use Illuminate\Console\Scheduling\CacheEventMutex;
use Illuminate\Console\Scheduling\Event;
use Illuminate\Contracts\Cache\Factory as CacheFactory;
use Illuminate\Contracts\Cache\LockProvider;
use InvalidArgumentException;
use LogicException;

/**
 * Runs one lock scenario three ways, side by side, on the same lock store:
 *
 *  - laravel: Laravel's scheduler mutex as it ships (CacheEventMutex, behind withoutOverlapping());
 *  - bound:   the light option, our Mutex bound into Laravel's scheduler (OwnedEventMutex);
 *  - ours:    our Mutex as our own runner uses it.
 *
 * The whole scenario runs inside one request: lock handles can't survive between requests.
 * Each actor (A, B, C) gets its own OwnedEventMutex, as each schedule:run process would.
 * The page then steps through the returned trace. Nothing in the trace is scripted; every
 * outcome is the return value of a real lock call, and every row is read back from the table.
 */
final class LockLab
{
    /** Lease used on every side; Laravel's minimum is one minute, shortened so nobody waits. */
    public const LEASE_SECONDS = 3;

    public const SCENARIOS = ['stolen', 'crashed'];

    /** @var Closure(int): void */
    private readonly Closure $wait;

    /**
     * @param  (Closure(int): void)|null  $wait  lets the given number of seconds pass; tests move Carbon time instead
     */
    public function __construct(
        private readonly Mutex $mutex,
        private readonly CacheFactory $cache,
        private readonly LockRows $rows,
        ?Closure $wait = null,
    ) {
        $this->wait = $wait ?? static function (int $seconds): void {
            sleep($seconds);
        };
    }

    /**
     * @return array<string, mixed>
     */
    public function run(string $scenario, string $runId): array
    {
        $prefix = "demo:{$runId}:";

        return match ($scenario) {
            'stolen' => $this->stolen($prefix),
            'crashed' => $this->crashed($prefix),
            default => throw new InvalidArgumentException("Unknown scenario [{$scenario}]."),
        };
    }

    /**
     * A's lease runs out while A is still working; B takes over; A finishes and releases.
     *
     * @return array<string, mixed>
     */
    private function stolen(string $prefix): array
    {
        $lease = self::LEASE_SECONDS;
        $laravel = $this->event($prefix.'laravel', $lease);
        $bound = $this->event($prefix.'bound', $lease);
        $ours = new PrefixedMutex($this->mutex, $prefix);
        $ourName = 'ours';
        $mutex = $this->eventMutex();
        [$boundA, $boundB, $boundC] = [$this->boundMutex(), $this->boundMutex(), $this->boundMutex()];
        $steps = [];

        $laravelA = $mutex->create($laravel);
        $boundAcquiredA = $boundA->create($bound);
        $oursA = $ours->acquire($ourName, $lease);
        $steps[] = $this->step('A starts and takes the lock', [
            $this->side('A', 'create()', $laravelA, $laravelA ? 'acquired' : 'not acquired', 'neutral', $laravel->mutexName()),
            $this->side('A', 'create()', $boundAcquiredA, $boundAcquiredA ? 'acquired, handle kept in this process' : 'not acquired', 'neutral', $bound->mutexName()),
            $this->side('A', 'acquire()', $oursA !== null, $oursA ? 'acquired, owner '.self::short($oursA->owner()) : 'not acquired', 'neutral', $ours->prefix().$ourName),
        ]);

        ($this->wait)($lease + 1);
        $steps[] = $this->step("{$lease} s pass: A's lease runs out, A is still working", [
            $this->side('A', 'still running', true, 'lease expired', 'neutral', $laravel->mutexName()),
            $this->side('A', 'still running', true, 'lease expired', 'neutral', $bound->mutexName()),
            $this->side('A', 'still running', true, 'lease expired', 'neutral', $ours->prefix().$ourName),
        ]);

        $laravelB = $mutex->create($laravel);
        $boundAcquiredB = $boundB->create($bound);
        $oursB = $ours->acquire($ourName, $lease);
        $steps[] = $this->step('B is due and takes over the expired lock', [
            $this->side('B', 'create()', $laravelB, $laravelB ? 'acquired (takeover)' : 'not acquired', 'neutral', $laravel->mutexName()),
            $this->side('B', 'create()', $boundAcquiredB, $boundAcquiredB ? 'acquired (takeover)' : 'not acquired', 'neutral', $bound->mutexName()),
            $this->side('B', 'acquire()', $oursB !== null, $oursB ? 'acquired (takeover), owner '.self::short($oursB->owner()) : 'not acquired', 'neutral', $ours->prefix().$ourName),
        ]);

        $mutex->forget($laravel);
        $boundA->forget($bound);
        $boundKept = $this->rows->find($bound->mutexName()) !== null;
        $released = $oursA?->release() ?? false;
        $steps[] = $this->step('A finishes and releases', [
            $this->side('A', 'forget() → forceRelease()', true, "deleted the lock under the key, which was B's", 'bad', $laravel->mutexName()),
            $this->side('A', 'forget() → $lock->release()', ! $boundKept, $boundKept ? "released through A's own handle: not A's lock any more, B's lock kept" : "B's lock was deleted", $boundKept ? 'good' : 'bad', $bound->mutexName()),
            $this->side('A', '$lock->release()', $released, $released ? 'removed a lock' : "returned false: not A's lock any more, B's lock kept", $released ? 'bad' : 'good', $ours->prefix().$ourName),
        ]);

        $laravelC = $mutex->create($laravel);
        $boundAcquiredC = $boundC->create($bound);
        $oursC = $ours->acquire($ourName, $lease);
        $steps[] = $this->step('C is due while B is still running', [
            $this->side('C', 'create()', $laravelC, $laravelC ? 'acquired: C runs next to B' : 'blocked', $laravelC ? 'bad' : 'good', $laravel->mutexName()),
            $this->side('C', 'create()', $boundAcquiredC, $boundAcquiredC ? 'acquired: C runs next to B' : 'false: Skipped, B still holds the lock', $boundAcquiredC ? 'bad' : 'good', $bound->mutexName()),
            $this->side('C', 'acquire()', $oursC !== null, $oursC ? 'acquired: C runs next to B' : 'null: Skipped, B still holds the lock', $oursC ? 'bad' : 'good', $ours->prefix().$ourName),
        ]);

        $mutex->forget($laravel);
        $boundB->forget($bound);
        $boundC->forget($bound);
        self::release([$oursB, $oursC]);

        return [
            'scenario' => 'stolen',
            'leaseSeconds' => $lease,
            'steps' => $steps,
            'verdict' => [
                'laravel' => $laravelC ? 'Two runs at once: A deleted B\'s lock.' : 'No overlap.',
                'bound' => $boundAcquiredC ? 'Overlap.' : 'No overlap, for tasks in the foreground. A background task releases from schedule:finish, which has no handle: by key again.',
                'ours' => $oursC === null ? 'Never two at once: only the owner can release.' : 'Overlap.',
            ],
        ];
    }

    /**
     * A crashes while holding the lock (OOM, killed container): nothing releases it.
     *
     * @return array<string, mixed>
     */
    private function crashed(string $prefix): array
    {
        $lease = self::LEASE_SECONDS;
        $laravel = $this->event($prefix.'laravel', null); // Laravel's default lease: 1440 minutes
        $bound = $this->event($prefix.'bound', null);
        $ours = new PrefixedMutex($this->mutex, $prefix);
        $ourName = 'ours';
        $mutex = $this->eventMutex();
        [$boundA, $boundB] = [$this->boundMutex(), $this->boundMutex()];
        $steps = [];

        $laravelA = $mutex->create($laravel);
        $boundAcquiredA = $boundA->create($bound);
        $oursA = $ours->acquire($ourName, $lease);
        $hours = $laravel->expiresAt / 60;
        $steps[] = $this->step('A starts and takes the lock', [
            $this->side('A', 'create()', $laravelA, "acquired, lease {$hours} h (the default)", 'neutral', $laravel->mutexName()),
            $this->side('A', 'create()', $boundAcquiredA, "acquired, lease {$hours} h: withoutOverlapping()'s minutes, no renewal", 'neutral', $bound->mutexName()),
            $this->side('A', 'acquire()', $oursA !== null, "acquired, lease {$lease} s (renewed while running)", 'neutral', $ours->prefix().$ourName),
        ]);

        unset($oursA, $boundA); // crash: the process dies, nobody calls release
        $steps[] = $this->step('A crashes: nothing releases the lock', [
            $this->side('A', 'killed', true, 'lock left behind', 'neutral', $laravel->mutexName()),
            $this->side('A', 'killed', true, 'lock left behind', 'neutral', $bound->mutexName()),
            $this->side('A', 'killed', true, 'lock left behind', 'neutral', $ours->prefix().$ourName),
        ]);

        ($this->wait)($lease + 1);
        $laravelB = $mutex->create($laravel);
        $boundAcquiredB = $boundB->create($bound);
        $oursB = $ours->acquire($ourName, $lease);
        $steps[] = $this->step("{$lease} s later, the next run B is due", [
            $this->side('B', 'create()', $laravelB, $laravelB ? 'acquired' : 'blocked: every run is skipped until the lease ends', $laravelB ? 'good' : 'bad', $laravel->mutexName()),
            $this->side('B', 'create()', $boundAcquiredB, $boundAcquiredB ? 'acquired' : 'blocked: same lease, the binding cannot shorten it', $boundAcquiredB ? 'good' : 'bad', $bound->mutexName()),
            $this->side('B', 'acquire()', $oursB !== null, $oursB ? 'acquired: back to normal after one short lease' : 'blocked', $oursB ? 'good' : 'bad', $ours->prefix().$ourName),
        ]);

        $mutex->forget($laravel);
        $boundB->forget($bound); // no handle for A's lock here: falls back to release by key, which cleans up
        self::release([$oursB]);

        return [
            'scenario' => 'crashed',
            'leaseSeconds' => $lease,
            'steps' => $steps,
            'verdict' => [
                'laravel' => $laravelB ? 'Recovered.' : 'Stuck until the 24 h lease ends (or someone runs schedule:clear-cache).',
                'bound' => $boundAcquiredB ? 'Recovered.' : 'Stuck too: without renewal, a crash costs whatever lease you gave withoutOverlapping().',
                'ours' => $oursB !== null ? "Recovered after {$lease} s." : 'Stuck.',
            ],
        ];
    }

    private function eventMutex(): CacheEventMutex
    {
        return (new CacheEventMutex($this->cache))->useStore(config('locking.store'));
    }

    /**
     * What one schedule:run process gets when our Mutex is bound into Laravel's scheduler.
     */
    private function boundMutex(): OwnedEventMutex
    {
        $store = $this->cache->store(config('locking.store'))->getStore();

        if (! $store instanceof LockProvider) {
            throw new LogicException('The lock store must support atomic locks.');
        }

        return new OwnedEventMutex($this->mutex, $store);
    }

    /**
     * @param  int|null  $leaseSeconds  null keeps withoutOverlapping()'s default (1440 minutes)
     */
    private function event(string $mutexName, ?int $leaseSeconds): Event
    {
        $event = (new Event($this->eventMutex(), 'demo:lab'))
            ->withoutOverlapping()
            ->createMutexNameUsing($mutexName);

        if ($leaseSeconds !== null) {
            // withoutOverlapping() documents whole minutes; both mutexes compute the lease as expiresAt * 60,
            // so a fraction of a minute gives a 3 s lease on exactly the same code path, and nobody waits a minute.
            $event->expiresAt = $leaseSeconds / 60;
        }

        return $event;
    }

    /**
     * @param  list<array<string, mixed>>  $sides  laravel, bound, ours
     * @return array<string, mixed>
     */
    private function step(string $label, array $sides): array
    {
        return ['label' => $label, 'laravel' => $sides[0], 'bound' => $sides[1], 'ours' => $sides[2]];
    }

    /**
     * @param  'good'|'bad'|'neutral'  $tone
     * @return array<string, mixed>
     */
    private function side(string $actor, string $call, bool $returned, string $text, string $tone, string $lockName): array
    {
        return [
            'actor' => $actor,
            'call' => $call,
            'returned' => $returned,
            'text' => $text,
            'tone' => $tone,
            'row' => $this->rows->find($lockName),
        ];
    }

    /**
     * @param  list<Lock|null>  $locks
     */
    private static function release(array $locks): void
    {
        foreach ($locks as $lock) {
            $lock?->release();
        }
    }

    private static function short(string $owner): string
    {
        return substr($owner, 0, 6).'…';
    }
}
