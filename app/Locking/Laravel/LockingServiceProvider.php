<?php

namespace App\Locking\Laravel;

use App\Locking\Database\DatabaseMutex;
use App\Locking\Mutex;
use App\Locking\Redis\RedisMutex;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Redis;
use Illuminate\Support\ServiceProvider;
use InvalidArgumentException;
use Psr\Clock\ClockInterface;

/**
 * Wires the framework-free Mutex into Laravel. The store is an explicit choice (config/locking.php);
 * an unknown store fails loudly instead of silently falling back to something local.
 */
class LockingServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->bindIf(ClockInterface::class, CarbonClock::class, shared: true);

        $this->app->singleton(Mutex::class, function (Application $app): Mutex {
            $store = config('locking.store');

            return match ($store) {
                'database' => new DatabaseMutex(
                    DB::connection(config('locking.database.connection'))->getPdo(),
                    $app->make(ClockInterface::class),
                    config('locking.database.table'),
                    config('locking.database.prune_lottery'),
                ),
                'redis' => new RedisMutex(
                    Redis::connection(config('locking.redis.connection'))->client(),
                    $app->make(ClockInterface::class),
                ),
                default => throw new InvalidArgumentException('Unsupported lock store ['.(is_scalar($store) ? $store : gettype($store)).'].'),
            };
        });
    }
}
