<?php

namespace App\Locking\Laravel\Scheduling;

use App\Locking\Lock;
use App\Locking\Mutex;
use Illuminate\Console\Scheduling\Event;
use Illuminate\Console\Scheduling\EventMutex;
use Illuminate\Contracts\Cache\LockProvider;
use LogicException;

/**
 * The light option: our Mutex behind Laravel's own withoutOverlapping(), bound in the container,
 * so plain Schedule::command(...)->withoutOverlapping() gets the dedicated lock store and, for
 * tasks that run in the foreground, an owner-checked release.
 *
 * How: create() keeps the Lock handle for the event, and forget() in the same process releases
 * through that handle, so a run whose lease expired can't delete the lock of the run after it.
 *
 * Limits, by design of Laravel's EventMutex:
 *  - runInBackground(): the release happens in a separate `schedule:finish` process that only
 *    gets the mutex name, never the handle or owner. forget() then falls back to Laravel's own
 *    release by key (forceRelease), the very flaw this class removes for foreground tasks.
 *  - no renewal: the lease is withoutOverlapping()'s whole minutes, and EventMutex has no way to
 *    extend it while the task runs.
 */
final class OwnedEventMutex implements EventMutex
{
    /** @var array<string, Lock> handles of the locks this process holds, by mutex name */
    private array $held = [];

    public function __construct(
        private readonly Mutex $mutex,
        private readonly LockProvider $store,
    ) {}

    public function create(Event $event): bool
    {
        $lock = $this->mutex->acquire(self::name($event), self::ttl($event));

        if ($lock === null) {
            return false;
        }

        $this->held[$event->mutexName()] = $lock;

        return true;
    }

    public function exists(Event $event): bool
    {
        if (isset($this->held[$event->mutexName()])) {
            return true;
        }

        $probe = $this->mutex->acquire(self::name($event), 1);
        $probe?->release();

        return $probe === null;
    }

    public function forget(Event $event): void
    {
        $name = $event->mutexName();

        if (isset($this->held[$name])) {
            $this->held[$name]->release(); // false when the lease ran out and another run took it: theirs stays
            unset($this->held[$name]);

            return;
        }

        // Another process (schedule:finish, schedule:clear-cache) never held a handle: Laravel's behaviour.
        $this->store->lock($name)->forceRelease();
    }

    /**
     * @return non-empty-string
     */
    private static function name(Event $event): string
    {
        $name = $event->mutexName();

        if ($name === '') {
            throw new LogicException('A scheduled event needs a mutex name to prevent overlapping.');
        }

        return $name;
    }

    /**
     * @return positive-int
     */
    private static function ttl(Event $event): int
    {
        return max(1, (int) round($event->expiresAt * 60));
    }
}
