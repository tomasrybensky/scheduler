<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Lock Store
    |--------------------------------------------------------------------------
    |
    | The store used by App\Locking\Mutex (and therefore by the scheduler's
    | overlap and one-server locks). It must be shared by every host that runs
    | the scheduler. Supported: "database", "redis".
    |
    */

    'store' => env('LOCK_STORE', 'database'),

    'database' => [
        'connection' => env('LOCK_DB_CONNECTION'),
        'table' => 'mutex_locks',
        'prune_lottery' => [2, 100],
    ],

    'redis' => [
        'connection' => 'locks',
    ],

];
