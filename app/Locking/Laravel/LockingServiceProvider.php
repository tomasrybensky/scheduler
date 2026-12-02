<?php

namespace App\Locking\Laravel;

use App\Locking\Laravel\Scheduling\LockStoreSchedulingMutex;
use App\Locking\Laravel\Scheduling\OwnedEventMutex;
use App\Locking\Mutex;
use Illuminate\Console\Scheduling\EventMutex;
use Illuminate\Console\Scheduling\SchedulingMutex;
use Illuminate\Contracts\Cache\LockProvider;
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

        $this->app->singleton(Mutex::class, fn (): Mutex => self::mutexForStore(config('locking.store')));

        if (config('locking.bind_laravel_scheduler')) {
            $this->app->singleton(EventMutex::class, fn (Application $app): EventMutex => new OwnedEventMutex(
                $app->make(Mutex::class),
                self::lockProvider(config('locking.store')),
            ));
            $this->app->singleton(SchedulingMutex::class, fn (Application $app): SchedulingMutex => new LockStoreSchedulingMutex($app->make(Mutex::class)));
        }
    }

    private static function lockProvider(mixed $store): LockProvider
    {
        $provider = Cache::store(is_string($store) ? $store : null)->getStore();

        if (! $provider instanceof LockProvider) {
            throw new InvalidArgumentException('The lock store must support atomic locks.');
        }

        return $provider;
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
