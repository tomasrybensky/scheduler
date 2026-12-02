<?php

namespace App\Locking\Laravel;

use App\Locking\Mutex;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\ServiceProvider;
use InvalidArgumentException;
use Psr\Clock\ClockInterface;

/**
 * Wires the framework-free Mutex into Laravel. The lock store is an explicit cache store name
 * (config/locking.php); an undefined or non-durable store fails loudly instead of silently
 * falling back to the default cache or something local.
 */
class LockingServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->bindIf(ClockInterface::class, CarbonClock::class, shared: true);

        $this->app->singleton(Mutex::class, function (Application $app): Mutex {
            $store = config('locking.store');

            if (! is_string($store) || $store === '') {
                throw new InvalidArgumentException('Set locking.store (LOCK_STORE) to a cache store name.');
            }

            try {
                return new CacheLockMutex(Cache::store($store)->getStore(), $app->make(ClockInterface::class));
            } catch (InvalidArgumentException $e) {
                throw new InvalidArgumentException("Unsupported lock store [{$store}]: {$e->getMessage()}", previous: $e);
            }
        });
    }
}
