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

    /*
    |--------------------------------------------------------------------------
    | Laravel's own scheduler
    |--------------------------------------------------------------------------
    |
    | The light option: bind the Mutex into Laravel's scheduler, so plain
    | Schedule::command(...)->withoutOverlapping()->onOneServer() uses the lock
    | store above, and foreground tasks release their lock by owner. Tasks
    | registered through App\Scheduling\Scheduler don't need it: our runner
    | takes their locks itself.
    |
    */

    'bind_laravel_scheduler' => (bool) env('LOCK_BIND_LARAVEL_SCHEDULER', true),

];
