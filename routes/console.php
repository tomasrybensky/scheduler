<?php

use App\Scheduling\CommandTarget;
use App\Scheduling\ScheduleOptions;
use App\Scheduling\Scheduler;
use App\Scheduling\TaskTarget;
use App\Tasks\Heartbeat;
use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

$scheduler = app(Scheduler::class);

// Every 15 minutes, not every minute: the demo runs on a scale-to-zero environment that wakes
// for each scheduled task, so anything more frequent would keep it awake for good.
$scheduler->schedule(
    id: Heartbeat::ID,
    cron: Heartbeat::CRON,
    target: new TaskTarget(Heartbeat::class),
    options: new ScheduleOptions(lockTtlSeconds: 60, description: 'Example task: proves the scheduler runs'),
);

$scheduler->schedule(
    id: 'inspire',
    cron: '0 9 * * 1-5',
    target: new CommandTarget([PHP_BINARY, 'artisan', 'inspire']),
    options: new ScheduleOptions(timezone: new DateTimeZone('Europe/Prague')),
);
