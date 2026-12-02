<?php

namespace App\Locking;

use App\Locking\Exceptions\LockNotAcquired;

/**
 * A named, owner-checked lock with a lease (TTL).
 *
 * Implementations must be safe across processes and, for distributed stores, across hosts.
 */
interface Mutex
{
    /**
     * Atomically take the lock, or take over one whose lease has expired.
     *
     * @param  non-empty-string  $name  at most 191 characters
     * @param  positive-int  $ttlSeconds  lease length; renew it with {@see Lock::refresh()}
     * @return Lock|null null when another owner currently holds the lock (not an error)
     *
     * @throws \InvalidArgumentException when the name or TTL is invalid
     */
    public function acquire(string $name, int $ttlSeconds): ?Lock;

    /**
     * Acquire the lock, run the callback, and always release the lock afterwards.
     *
     * @template TResult
     *
     * @param  non-empty-string  $name
     * @param  positive-int  $ttlSeconds
     * @param  callable(Lock): TResult  $callback
     * @return TResult
     *
     * @throws LockNotAcquired when another owner holds the lock
     */
    public function synchronized(string $name, int $ttlSeconds, callable $callback): mixed;
}
