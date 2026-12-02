<?php

namespace App\Locking;

use App\Locking\Exceptions\LockNotAcquired;
use InvalidArgumentException;

/**
 * Shared behaviour for every store: argument validation, owner tokens and {@see synchronized()}.
 */
abstract class AbstractMutex implements Mutex
{
    public const MAX_NAME_LENGTH = 191;

    public function synchronized(string $name, int $ttlSeconds, callable $callback): mixed
    {
        $lock = $this->acquire($name, $ttlSeconds);

        if ($lock === null) {
            throw LockNotAcquired::forName($name);
        }

        try {
            return $callback($lock);
        } finally {
            $lock->release();
        }
    }

    /**
     * @throws InvalidArgumentException
     */
    protected function assertValidArguments(string $name, int $ttlSeconds): void
    {
        if ($name === '' || strlen($name) > self::MAX_NAME_LENGTH) {
            throw new InvalidArgumentException('Lock name must be 1 to '.self::MAX_NAME_LENGTH.' characters long.');
        }

        if ($ttlSeconds < 1) {
            throw new InvalidArgumentException('Lock TTL must be at least one second.');
        }
    }

    protected function newOwnerToken(): string
    {
        return bin2hex(random_bytes(16));
    }
}
