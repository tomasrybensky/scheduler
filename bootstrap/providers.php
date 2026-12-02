<?php

use App\Locking\Laravel\LockingServiceProvider;
use App\Providers\AppServiceProvider;
use App\Scheduling\Laravel\SchedulingServiceProvider;

return [
    AppServiceProvider::class,
    LockingServiceProvider::class,
    SchedulingServiceProvider::class,
];
