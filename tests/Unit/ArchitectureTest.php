<?php

arch('the scheduling core does not depend on Laravel')
    ->expect('App\Scheduling')
    ->not->toUse('Illuminate')
    ->ignoring('App\Scheduling\Laravel');

arch('the locking core does not depend on Laravel')
    ->expect('App\Locking')
    ->not->toUse('Illuminate')
    ->ignoring('App\Locking\Laravel');

arch('the locking port holds only contracts; stores are Laravel adapters')
    ->expect('App\Locking')
    ->toBeInterfaces()
    ->ignoring([
        'App\Locking\AbstractMutex',
        'App\Locking\Exceptions',
        'App\Locking\Laravel',
    ]);

arch('scheduling value objects are final and readonly')
    ->expect([
        'App\Scheduling\ScheduleOptions',
        'App\Scheduling\ScheduledTask',
        'App\Scheduling\CommandTarget',
        'App\Scheduling\TaskTarget',
    ])
    ->toBeFinal()
    ->toBeReadonly();
