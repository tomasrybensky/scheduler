<?php

namespace App\Locking\Database;

use App\Locking\Exceptions\LockLost;
use App\Locking\Lock;
use DateTimeImmutable;

final class DatabaseLock implements Lock
{
    public function __construct(
        private readonly DatabaseMutex $mutex,
        private readonly string $name,
        private readonly string $owner,
        private readonly int $ttlSeconds,
        private DateTimeImmutable $expiresAt,
    ) {}

    public function name(): string
    {
        return $this->name;
    }

    public function owner(): string
    {
        return $this->owner;
    }

    public function expiresAt(): DateTimeImmutable
    {
        return $this->expiresAt;
    }

    public function refresh(?int $ttlSeconds = null): void
    {
        $expiresAt = $this->mutex->refreshIfOwned($this->name, $this->owner, $ttlSeconds ?? $this->ttlSeconds);

        if ($expiresAt === null) {
            throw LockLost::forName($this->name);
        }

        $this->expiresAt = $expiresAt;
    }

    public function release(): bool
    {
        return $this->mutex->releaseIfOwned($this->name, $this->owner);
    }
}
