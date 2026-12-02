<?php

namespace App\Demo;

use App\Locking\AbstractMutex;
use App\Locking\Lock;
use App\Locking\Mutex;

/**
 * Puts every lock of one demo run (or one visitor) in its own namespace, so clicks on the public
 * demo page never contend with each other or with the real scheduled tasks.
 */
final class PrefixedMutex extends AbstractMutex
{
    public function __construct(
        private readonly Mutex $inner,
        private readonly string $prefix,
    ) {}

    public function acquire(string $name, int $ttlSeconds): ?Lock
    {
        $this->assertValidArguments($this->prefix.$name, $ttlSeconds);

        return $this->inner->acquire($this->prefix.$name, $ttlSeconds);
    }

    public function prefix(): string
    {
        return $this->prefix;
    }
}
