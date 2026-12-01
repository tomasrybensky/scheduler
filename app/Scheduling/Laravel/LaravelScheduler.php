<?php

namespace App\Scheduling\Laravel;

use App\Scheduling\ScheduledTask;
use App\Scheduling\ScheduleOptions;
use App\Scheduling\Scheduler;
use App\Scheduling\Target;
use App\Scheduling\TaskRegistry;
use DateTimeZone;
use Illuminate\Console\Scheduling\Schedule;

/**
 * Uses Laravel's scheduler only to decide WHEN a task is due. Every task is registered as
 * "scheduler:run-task {id} --scheduled" in the background; locking and execution happen in our TaskRunner.
 */
final class LaravelScheduler implements Scheduler
{
    public function __construct(
        private readonly TaskRegistry $registry,
        private readonly Schedule $schedule,
        private readonly DateTimeZone $defaultTimezone,
    ) {}

    public function schedule(string $id, string $cron, Target $target, ScheduleOptions $options = new ScheduleOptions): void
    {
        $task = new ScheduledTask($id, $cron, $target, $options, $options->timezone ?? $this->defaultTimezone);

        $this->registry->add($task);

        $this->schedule->command(RunTaskCommand::NAME, [$task->id, '--scheduled'])
            ->cron($task->cron)
            ->timezone($task->timezone->getName())
            ->runInBackground()
            ->description($options->description ?? $task->id);
    }
}
