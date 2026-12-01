<?php

use App\Scheduling\CommandTarget;
use App\Scheduling\ScheduleOptions;
use App\Scheduling\Scheduler;
use App\Scheduling\TaskTarget;
use App\Tasks\LogHeartbeat;
use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

$scheduler = app(Scheduler::class);

$scheduler->schedule(
    id: 'heartbeat',
    cron: '* * * * *',
    target: new TaskTarget(LogHeartbeat::class),
    options: new ScheduleOptions(lockTtlSeconds: 60),
);

$scheduler->schedule(
    id: 'inspire',
    cron: '0 9 * * 1-5',
    target: new CommandTarget([PHP_BINARY, 'artisan', 'inspire']),
    options: new ScheduleOptions(timezone: new DateTimeZone('Europe/Prague')),
);
