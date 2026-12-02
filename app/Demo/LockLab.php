<?php

namespace App\Demo;

use App\Locking\Lock;
use App\Locking\Mutex;
use Closure;
use Illuminate\Console\Scheduling\CacheEventMutex;
use Illuminate\Console\Scheduling\Event;
use Illuminate\Contracts\Cache\Factory as CacheFactory;
use InvalidArgumentException;

/**
 * Runs one lock scenario against Laravel's scheduler mutex (CacheEventMutex, the class behind
 * withoutOverlapping()) and against our Mutex, side by side, on the same lock store.
 *
 * The whole scenario runs inside one request: lock handles can't survive between requests.
 * The page then steps through the returned trace. Nothing in the trace is scripted; every
 * outcome is the return value of a real lock call, and every row is read back from the table.
 */
final class LockLab
{
    /** Lease used by both sides; Laravel's minimum is one minute, shortened so nobody waits. */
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
        $ours = new PrefixedMutex($this->mutex, $prefix);
        $event = $this->laravelEvent($prefix.'laravel');

        return match ($scenario) {
            'stolen' => $this->stolen($event, $ours),
            'crashed' => $this->crashed($event, $ours),
            default => throw new InvalidArgumentException("Unknown scenario [{$scenario}]."),
        };
    }

    /**
     * A's lease runs out while A is still working; B takes over; A finishes and releases.
     *
     * @return array<string, mixed>
     */
    private function stolen(Event $event, PrefixedMutex $ours): array
    {
        $lease = self::LEASE_SECONDS;
        // withoutOverlapping() documents whole minutes; CacheEventMutex computes the lease as expiresAt * 60,
        // so a fraction of a minute gives a 3 s lease on exactly the same code path, and nobody waits a minute.
        $event->expiresAt = $lease / 60; // @phpstan-ignore assign.propertyType
        $mutex = $this->eventMutex();
        $ourName = 'ours';
        $steps = [];

        $laravelA = $mutex->create($event);
        $oursA = $ours->acquire($ourName, $lease);
        $steps[] = $this->step('A starts and takes the lock', [
            $this->side('A', 'create()', $laravelA, $laravelA ? 'acquired' : 'not acquired', 'neutral', $event->mutexName()),
            $this->side('A', 'acquire()', $oursA !== null, $oursA ? 'acquired, owner '.self::short($oursA->owner()) : 'not acquired', 'neutral', $ours->prefix().$ourName),
        ]);

        ($this->wait)($lease + 1);
        $steps[] = $this->step("{$lease} s pass: A's lease runs out, A is still working", [
            $this->side('A', 'still running', true, 'lease expired', 'neutral', $event->mutexName()),
            $this->side('A', 'still running', true, 'lease expired', 'neutral', $ours->prefix().$ourName),
        ]);

        $laravelB = $mutex->create($event);
        $oursB = $ours->acquire($ourName, $lease);
        $steps[] = $this->step('B is due and takes over the expired lock', [
            $this->side('B', 'create()', $laravelB, $laravelB ? 'acquired (takeover)' : 'not acquired', 'neutral', $event->mutexName()),
            $this->side('B', 'acquire()', $oursB !== null, $oursB ? 'acquired (takeover), owner '.self::short($oursB->owner()) : 'not acquired', 'neutral', $ours->prefix().$ourName),
        ]);

        $mutex->forget($event);
        $released = $oursA?->release() ?? false;
        $steps[] = $this->step('A finishes and releases', [
            $this->side('A', 'forget() → forceRelease()', true, "deleted the lock under the key, which was B's", 'bad', $event->mutexName()),
            $this->side('A', '$lock->release()', $released, $released ? 'removed a lock' : "returned false: not A's lock any more, B's lock kept", $released ? 'bad' : 'good', $ours->prefix().$ourName),
        ]);

        $laravelC = $mutex->create($event);
        $oursC = $ours->acquire($ourName, $lease);
        $steps[] = $this->step('C is due while B is still running', [
            $this->side('C', 'create()', $laravelC, $laravelC ? 'acquired: C runs next to B' : 'blocked', $laravelC ? 'bad' : 'good', $event->mutexName()),
            $this->side('C', 'acquire()', $oursC !== null, $oursC ? 'acquired: C runs next to B' : 'null: Skipped, B still holds the lock', $oursC ? 'bad' : 'good', $ours->prefix().$ourName),
        ]);

        $this->cleanUp($mutex, $event, [$oursB, $oursC]);

        return [
            'scenario' => 'stolen',
            'leaseSeconds' => $lease,
            'steps' => $steps,
            'verdict' => [
                'laravel' => $laravelC ? 'Two runs at once: A deleted B\'s lock.' : 'No overlap.',
                'ours' => $oursC === null ? 'Never two at once: only the owner can release.' : 'Overlap.',
            ],
        ];
    }

    /**
     * A crashes while holding the lock (OOM, killed container): nothing releases it.
     *
     * @return array<string, mixed>
     */
    private function crashed(Event $event, PrefixedMutex $ours): array
    {
        $lease = self::LEASE_SECONDS;
        $event->withoutOverlapping(); // Laravel's default lease: 1440 minutes
        $mutex = $this->eventMutex();
        $ourName = 'ours';
        $steps = [];

        $laravelA = $mutex->create($event);
        $oursA = $ours->acquire($ourName, $lease);
        $steps[] = $this->step('A starts and takes the lock', [
            $this->side('A', 'create()', $laravelA, 'acquired, lease '.($event->expiresAt / 60).' h (the default)', 'neutral', $event->mutexName()),
            $this->side('A', 'acquire()', $oursA !== null, "acquired, lease {$lease} s (renewed while running)", 'neutral', $ours->prefix().$ourName),
        ]);

        unset($oursA); // crash: the process dies, nobody calls release
        $steps[] = $this->step('A crashes: nothing releases the lock', [
            $this->side('A', 'killed', true, 'lock left behind', 'neutral', $event->mutexName()),
            $this->side('A', 'killed', true, 'lock left behind', 'neutral', $ours->prefix().$ourName),
        ]);

        ($this->wait)($lease + 1);
        $laravelB = $mutex->create($event);
        $oursB = $ours->acquire($ourName, $lease);
        $steps[] = $this->step("{$lease} s later, the next run B is due", [
            $this->side('B', 'create()', $laravelB, $laravelB ? 'acquired' : 'blocked: every run is skipped until the lease ends', $laravelB ? 'good' : 'bad', $event->mutexName()),
            $this->side('B', 'acquire()', $oursB !== null, $oursB ? 'acquired: back to normal after one short lease' : 'blocked', $oursB ? 'good' : 'bad', $ours->prefix().$ourName),
        ]);

        $this->cleanUp($mutex, $event, [$oursB]);

        return [
            'scenario' => 'crashed',
            'leaseSeconds' => $lease,
            'steps' => $steps,
            'verdict' => [
                'laravel' => $laravelB ? 'Recovered.' : 'Stuck until the 24 h lease ends (or someone runs schedule:clear-cache).',
                'ours' => $oursB !== null ? "Recovered after {$lease} s." : 'Stuck.',
            ],
        ];
    }

    private function eventMutex(): CacheEventMutex
    {
        return (new CacheEventMutex($this->cache))->useStore(config('locking.store'));
    }

    private function laravelEvent(string $mutexName): Event
    {
        return (new Event($this->eventMutex(), 'demo:lab'))
            ->withoutOverlapping()
            ->createMutexNameUsing($mutexName);
    }

    /**
     * @param  list<array<string, mixed>>  $sides
     * @return array<string, mixed>
     */
    private function step(string $label, array $sides): array
    {
        return ['label' => $label, 'laravel' => $sides[0], 'ours' => $sides[1]];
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
     * Leaves nothing behind once the trace is recorded.
     *
     * @param  list<Lock|null>  $locks
     */
    private function cleanUp(CacheEventMutex $mutex, Event $event, array $locks): void
    {
        $mutex->forget($event);

        foreach ($locks as $lock) {
            $lock?->release();
        }
    }

    private static function short(string $owner): string
    {
        return substr($owner, 0, 6).'…';
    }
}
