<?php

namespace App\Locking\Laravel;

use App\Locking\Mutex;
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

        $this->app->singleton(Mutex::class, fn (): Mutex => self::mutexForStore(config('locking.store')));
    }

    /**
     * The Mutex for a cache store name, or the error a misconfigured app gets at boot.
     *
     * @throws InvalidArgumentException when the name is empty or the store is not durable and shared
     */
    public static function mutexForStore(mixed $store): Mutex
    {
        if (! is_string($store) || $store === '') {
            throw new InvalidArgumentException('Set locking.store (LOCK_STORE) to a cache store name.');
        }

        try {
            return new CacheLockMutex(Cache::store($store)->getStore());
        } catch (InvalidArgumentException $e) {
            throw new InvalidArgumentException("Unsupported lock store [{$store}]: {$e->getMessage()}", previous: $e);
        }
    }
}
