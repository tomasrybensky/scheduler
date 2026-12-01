<?php

use App\Locking\Laravel\LockingServiceProvider;
use App\Providers\AppServiceProvider;

return [
    AppServiceProvider::class,
    LockingServiceProvider::class,
];
