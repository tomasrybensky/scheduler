<?php

namespace App\Locking\Laravel;

use App\Locking\Exceptions\LockLost;
use App\Locking\Lock;
use DateTimeImmutable;
use Illuminate\Cache\Lock as LaravelLock;
use InvalidArgumentException;
use Psr\Clock\ClockInterface;

/**
 * Handle for a lock held through Laravel's cache locks.
 *
 * Laravel's database lock stores whole seconds and treats "no row changed" as a failed refresh,
 * so on MySQL a second refresh within the same second would look like a lost lock. Refreshes
 * closer than {@see self::REFRESH_THROTTLE_MICROSECONDS} to the previous one are therefore no-ops,
 * except within that distance of the lease end, where skipping could hide a lock that was lost.
 * There a real refresh runs, and a failed one is confirmed with an ownership check before
 * {@see LockLost} is thrown.
 *
 * The clock must be the one Laravel's locks read (Carbon), otherwise the throttle measures
 * something other than the time the store uses.
 */
final class CacheLock implements Lock
{
    public const REFRESH_THROTTLE_MICROSECONDS = 1_000_000;

    private DateTimeImmutable $lastRefreshedAt;

    private function __construct(
        private readonly LaravelLock $lock,
        private readonly string $name,
        private readonly int $ttlSeconds,
        private readonly ClockInterface $clock,
        private DateTimeImmutable $expiresAt,
    ) {
        $this->lastRefreshedAt = $clock->now();
    }

    /**
     * Try to take the given Laravel lock; null when another owner holds it.
     */
    public static function acquire(LaravelLock $lock, string $name, int $ttlSeconds, ClockInterface $clock): ?self
    {
        $expiresAt = self::leaseEnd($clock->now(), $ttlSeconds);

        if (! $lock->acquire()) {
            return null;
        }

        return new self($lock, $name, $ttlSeconds, $clock, $expiresAt);
    }

    public function name(): string
    {
        return $this->name;
    }

    public function owner(): string
    {
        return $this->lock->owner();
    }

    /**
     * Conservative: whole seconds, taken before the store call, so never later than the store's expiry.
     */
    public function expiresAt(): DateTimeImmutable
    {
        return $this->expiresAt;
    }

    /**
     * A refresh within one second of the previous successful refresh (or of the acquire) does nothing,
     * unless the lease ends within that second.
     *
     * @throws InvalidArgumentException when the TTL is below one second
     */
    public function refresh(?int $ttlSeconds = null): void
    {
        $ttlSeconds ??= $this->ttlSeconds;

        if ($ttlSeconds < 1) {
            throw new InvalidArgumentException('Lock TTL must be at least one second.');
        }

        $now = $this->clock->now();
        $sinceLastRefresh = self::microseconds($now) - self::microseconds($this->lastRefreshedAt);

        $untilExpiry = self::microseconds($this->expiresAt) - self::microseconds($now);

        if ($sinceLastRefresh >= 0 && $sinceLastRefresh < self::REFRESH_THROTTLE_MICROSECONDS
            && $untilExpiry > self::REFRESH_THROTTLE_MICROSECONDS) {
            return;
        }

        $expiresAt = self::leaseEnd($now, $ttlSeconds);

        if (! $this->lock->refresh($ttlSeconds) && ! $this->lock->isOwnedByCurrentProcess()) {
            throw LockLost::forName($this->name);
        }

        $this->expiresAt = $expiresAt;
        $this->lastRefreshedAt = $this->clock->now();
    }

    /**
     * Returns whether this owner's lock was removed. The database store deletes by owner without
     * checking expiry, so releasing your own expired lock that nobody took over may return true.
     */
    public function release(): bool
    {
        return $this->lock->release();
    }

    private static function leaseEnd(DateTimeImmutable $now, int $ttlSeconds): DateTimeImmutable
    {
        return (new DateTimeImmutable('@'.($now->getTimestamp() + $ttlSeconds)))->setTimezone($now->getTimezone());
    }

    private static function microseconds(DateTimeImmutable $time): int
    {
        return (int) $time->format('Uu');
    }
}
