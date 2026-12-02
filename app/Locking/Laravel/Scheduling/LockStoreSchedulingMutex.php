<?php

namespace App\Locking\Laravel\Scheduling;

use App\Locking\Mutex;
use DateTimeInterface;
use Illuminate\Console\Scheduling\Event;
use Illuminate\Console\Scheduling\SchedulingMutex;

/**
 * Laravel's onOneServer() on our Mutex and its dedicated, shared lock store. Same key as
 * Laravel's own CacheSchedulingMutex (event + hour and minute), held for an hour, never released:
 * claiming a minute needs no owner, so nothing is lost by binding.
 */
final class LockStoreSchedulingMutex implements SchedulingMutex
{
    public const TTL_SECONDS = 3600;

    public function __construct(private readonly Mutex $mutex) {}

    public function create(Event $event, DateTimeInterface $time): bool
    {
        return $this->mutex->acquire(self::name($event, $time), self::TTL_SECONDS) !== null;
    }

    public function exists(Event $event, DateTimeInterface $time): bool
    {
        $probe = $this->mutex->acquire(self::name($event, $time), 1);
        $probe?->release();

        return $probe === null;
    }

    /**
     * @return non-empty-string
     */
    private static function name(Event $event, DateTimeInterface $time): string
    {
        return $event->mutexName().$time->format('Hi');
    }
}
