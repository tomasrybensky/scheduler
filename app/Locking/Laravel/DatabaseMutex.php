<?php

namespace App\Locking\Laravel;

use App\Locking\AbstractMutex;
use App\Locking\Lock;
use DateTimeImmutable;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\Query\Builder;
use InvalidArgumentException;
use Psr\Clock\ClockInterface;

/**
 * Mutex adapter for an SQL table, built on Laravel's query builder (SQLite, MySQL, PostgreSQL).
 * Durable and shared by every host that uses the same database. Times are Unix milliseconds.
 */
final class DatabaseMutex extends AbstractMutex
{
    /**
     * @param  array{int, int}  $pruneLottery  [chances, outOf]: how often acquire() deletes expired rows
     */
    public function __construct(
        private readonly ConnectionInterface $connection,
        private readonly ClockInterface $clock,
        private readonly string $table = 'mutex_locks',
        private readonly array $pruneLottery = [2, 100],
    ) {
        if (preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/', $table) !== 1) {
            throw new InvalidArgumentException("Invalid lock table name [{$table}].");
        }
    }

    public function acquire(string $name, int $ttlSeconds): ?Lock
    {
        $this->assertValidArguments($name, $ttlSeconds);

        $now = $this->clock->now();
        $this->pruneExpiredRowsOccasionally($now);

        $owner = $this->newOwnerToken();
        $expiresAt = $now->modify("+{$ttlSeconds} seconds");

        $inserted = $this->locks()->insertOrIgnore([
            'name' => $name,
            'owner' => $owner,
            'expires_at' => self::milliseconds($expiresAt),
        ]) === 1;

        $acquired = $inserted || $this->locks()
            ->where('name', $name)
            ->where('expires_at', '<=', self::milliseconds($now))
            ->update(['owner' => $owner, 'expires_at' => self::milliseconds($expiresAt)]) === 1;

        return $acquired ? new DatabaseLock($this, $name, $owner, $ttlSeconds, $expiresAt) : null;
    }

    /**
     * @internal used by {@see DatabaseLock}
     */
    public function refreshIfOwned(string $name, string $owner, int $ttlSeconds): ?DateTimeImmutable
    {
        $now = $this->clock->now();
        $expiresAt = $now->modify("+{$ttlSeconds} seconds");

        $updated = $this->ownedUnexpired($name, $owner, $now)
            ->update(['expires_at' => self::milliseconds($expiresAt)]);

        // MySQL reports changed rows, not matched rows: an update that leaves expires_at unchanged returns 0.
        if ($updated === 1 || $this->ownedUnexpired($name, $owner, $now)->exists()) {
            return $expiresAt;
        }

        return null;
    }

    /**
     * @internal used by {@see DatabaseLock}
     */
    public function releaseIfOwned(string $name, string $owner): bool
    {
        return $this->ownedUnexpired($name, $owner, $this->clock->now())->delete() === 1;
    }

    private function ownedUnexpired(string $name, string $owner, DateTimeImmutable $now): Builder
    {
        return $this->locks()
            ->where('name', $name)
            ->where('owner', $owner)
            ->where('expires_at', '>', self::milliseconds($now));
    }

    private function pruneExpiredRowsOccasionally(DateTimeImmutable $now): void
    {
        [$chances, $outOf] = $this->pruneLottery;

        if ($chances > 0 && random_int(1, $outOf) <= $chances) {
            $this->locks()->where('expires_at', '<=', self::milliseconds($now))->delete();
        }
    }

    private function locks(): Builder
    {
        return $this->connection->table($this->table);
    }

    private static function milliseconds(DateTimeImmutable $time): int
    {
        return (int) $time->format('Uv');
    }
}
