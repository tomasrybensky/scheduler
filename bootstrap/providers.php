<?php

use App\Providers\AppServiceProvider;
use App\Providers\LockingServiceProvider;
use App\Providers\SchedulingServiceProvider;

return [
    AppServiceProvider::class,
    LockingServiceProvider::class,
    SchedulingServiceProvider::class,
];
