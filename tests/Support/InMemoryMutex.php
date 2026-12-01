<?php

namespace Tests\Support;

use App\Locking\AbstractMutex;
use App\Locking\Exceptions\LockLost;
use App\Locking\Lock;
use DateTimeImmutable;

/**
 * Test double that follows the Mutex contract (proven by MutexContractTest).
 */
final class InMemoryMutex extends AbstractMutex
{
    /** @var array<string, array{owner: string, expiresAt: DateTimeImmutable}> */
    private array $locks = [];

    public function __construct(private readonly FakeClock $clock) {}

    public function acquire(string $name, int $ttlSeconds): ?Lock
    {
        $this->assertValidArguments($name, $ttlSeconds);

        if ($this->isHeld($name)) {
            return null;
        }

        $owner = $this->newOwnerToken();
        $this->locks[$name] = ['owner' => $owner, 'expiresAt' => $this->expiry($ttlSeconds)];

        $mutex = $this;

        return new class($mutex, $name, $owner, $ttlSeconds) implements Lock
        {
            public function __construct(
                private readonly InMemoryMutex $mutex,
                private readonly string $name,
                private readonly string $owner,
                private readonly int $ttlSeconds,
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
                return $this->mutex->expiresAtOf($this->name);
            }

            public function refresh(?int $ttlSeconds = null): void
            {
                if (! $this->mutex->refreshIfOwned($this->name, $this->owner, $ttlSeconds ?? $this->ttlSeconds)) {
                    throw LockLost::forName($this->name);
                }
            }

            public function release(): bool
            {
                return $this->mutex->releaseIfOwned($this->name, $this->owner);
            }
        };
    }

    public function refreshIfOwned(string $name, string $owner, int $ttlSeconds): bool
    {
        if (! $this->isHeldBy($name, $owner)) {
            return false;
        }

        $this->locks[$name]['expiresAt'] = $this->expiry($ttlSeconds);

        return true;
    }

    public function releaseIfOwned(string $name, string $owner): bool
    {
        if (! $this->isHeldBy($name, $owner)) {
            return false;
        }

        unset($this->locks[$name]);

        return true;
    }

    public function expiresAtOf(string $name): DateTimeImmutable
    {
        return $this->locks[$name]['expiresAt'] ?? $this->clock->now();
    }

    private function isHeld(string $name): bool
    {
        return isset($this->locks[$name]) && $this->locks[$name]['expiresAt'] > $this->clock->now();
    }

    private function isHeldBy(string $name, string $owner): bool
    {
        return $this->isHeld($name) && $this->locks[$name]['owner'] === $owner;
    }

    private function expiry(int $ttlSeconds): DateTimeImmutable
    {
        return $this->clock->now()->modify("+{$ttlSeconds} seconds");
    }
}
