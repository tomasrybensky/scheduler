<?php

namespace App\Locking\Database;

use App\Locking\AbstractMutex;
use App\Locking\Lock;
use DateTimeImmutable;
use InvalidArgumentException;
use PDO;
use PDOException;
use Psr\Clock\ClockInterface;

/**
 * Lock store backed by an SQL table. Durable and shared by every host that uses the same database.
 *
 * Uses only portable SQL (SQLite, MySQL, PostgreSQL). Times are Unix milliseconds from the injected clock.
 */
final class DatabaseMutex extends AbstractMutex
{
    /**
     * @param  array{int, int}  $pruneLottery  [chances, outOf]: how often acquire() deletes expired rows
     */
    public function __construct(
        private readonly PDO $pdo,
        private readonly ClockInterface $clock,
        private readonly string $table = 'mutex_locks',
        private readonly array $pruneLottery = [2, 100],
    ) {
        if (preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/', $table) !== 1) {
            throw new InvalidArgumentException("Invalid lock table name [{$table}].");
        }

        $this->pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
    }

    public function acquire(string $name, int $ttlSeconds): ?Lock
    {
        $this->assertValidArguments($name, $ttlSeconds);

        $now = $this->clock->now();
        $this->pruneExpiredRowsOccasionally($now);

        $owner = $this->newOwnerToken();
        $expiresAt = $now->modify("+{$ttlSeconds} seconds");

        if (! $this->insert($name, $owner, $expiresAt) && ! $this->takeOverExpired($name, $owner, $expiresAt, $now)) {
            return null;
        }

        return new DatabaseLock($this, $name, $owner, $ttlSeconds, $expiresAt);
    }

    /**
     * @internal used by {@see DatabaseLock}
     */
    public function refreshIfOwned(string $name, string $owner, int $ttlSeconds): ?DateTimeImmutable
    {
        $now = $this->clock->now();
        $expiresAt = $now->modify("+{$ttlSeconds} seconds");

        $updated = $this->execute(
            "UPDATE {$this->table} SET expires_at = ? WHERE name = ? AND owner = ? AND expires_at > ?",
            [self::milliseconds($expiresAt), $name, $owner, self::milliseconds($now)],
        );

        if ($updated === 1 || $this->isHeldBy($name, $owner, $now)) {
            return $expiresAt;
        }

        return null;
    }

    /**
     * @internal used by {@see DatabaseLock}
     */
    public function releaseIfOwned(string $name, string $owner): bool
    {
        return $this->execute(
            "DELETE FROM {$this->table} WHERE name = ? AND owner = ? AND expires_at > ?",
            [$name, $owner, self::milliseconds($this->clock->now())],
        ) === 1;
    }

    /**
     * MySQL reports changed rows, not matched rows, so an UPDATE that leaves expires_at unchanged returns 0.
     * This confirms ownership in that case.
     */
    private function isHeldBy(string $name, string $owner, DateTimeImmutable $now): bool
    {
        $statement = $this->pdo->prepare("SELECT 1 FROM {$this->table} WHERE name = ? AND owner = ? AND expires_at > ?");
        $statement->execute([$name, $owner, self::milliseconds($now)]);

        return $statement->fetchColumn() !== false;
    }

    private function insert(string $name, string $owner, DateTimeImmutable $expiresAt): bool
    {
        try {
            $this->execute(
                "INSERT INTO {$this->table} (name, owner, expires_at) VALUES (?, ?, ?)",
                [$name, $owner, self::milliseconds($expiresAt)],
            );

            return true;
        } catch (PDOException $exception) {
            if (self::isUniqueViolation($exception)) {
                return false;
            }

            throw $exception;
        }
    }

    private function takeOverExpired(string $name, string $owner, DateTimeImmutable $expiresAt, DateTimeImmutable $now): bool
    {
        return $this->execute(
            "UPDATE {$this->table} SET owner = ?, expires_at = ? WHERE name = ? AND expires_at <= ?",
            [$owner, self::milliseconds($expiresAt), $name, self::milliseconds($now)],
        ) === 1;
    }

    private function pruneExpiredRowsOccasionally(DateTimeImmutable $now): void
    {
        [$chances, $outOf] = $this->pruneLottery;

        if ($chances > 0 && random_int(1, $outOf) <= $chances) {
            $this->execute("DELETE FROM {$this->table} WHERE expires_at <= ?", [self::milliseconds($now)]);
        }
    }

    /**
     * @param  list<string|int>  $bindings
     * @return int affected rows
     */
    private function execute(string $sql, array $bindings): int
    {
        $statement = $this->pdo->prepare($sql);
        $statement->execute($bindings);

        return $statement->rowCount();
    }

    private static function isUniqueViolation(PDOException $exception): bool
    {
        return str_starts_with((string) $exception->getCode(), '23');
    }

    private static function milliseconds(DateTimeImmutable $time): int
    {
        return (int) $time->format('Uv');
    }
}
