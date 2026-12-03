<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Lock Store
    |--------------------------------------------------------------------------
    |
    | The cache store (config/cache.php) whose atomic locks back App\Locking\Mutex
    | and therefore the scheduler's overlap and one-server locks. It must be
    | durable and shared by every host that runs the scheduler, so only stores
    | using the "database" or "redis" driver are accepted: "locks" (database,
    | table cache_locks) or "locks_redis" (the dedicated Redis connection).
    |
    */

    'store' => env('LOCK_STORE', 'locks'),

];
