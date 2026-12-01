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
     * Release the lock if this owner still holds an unexpired lease; otherwise do nothing.
     *
     * @return bool whether the lock was actually released by this call
     */
    public function release(): bool;
}
