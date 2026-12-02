<?php

namespace App\Locking;

use App\Locking\Exceptions\LockLost;

/**
 * A held lock. Only the instance returned by {@see Mutex::acquire()} knows the owner token,
 * so only the holder can refresh or release it.
 */
interface Lock
{
    public function name(): string;

    /**
     * Random token identifying this acquisition (unique per acquire, not per process).
     */
    public function owner(): string;

    public function expiresAt(): \DateTimeImmutable;

    /**
     * Extend the lease.
     *
     * @param  positive-int|null  $ttlSeconds  null reuses the TTL the lock was acquired with
     *
     * @throws LockLost when the lease expired or another owner took the lock over
     */
    public function refresh(?int $ttlSeconds = null): void;

    /**
     * Release the lock if this owner still holds it. Never removes a lock another owner took over.
     *
     * @return bool whether this owner's lock was removed (releasing your own expired lock that
     *              nobody took over may return true or false, depending on the store)
     */
    public function release(): bool;
}
