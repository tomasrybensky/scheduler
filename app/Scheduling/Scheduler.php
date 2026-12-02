<?php

namespace App\Scheduling;

use App\Scheduling\Exceptions\DuplicateTaskId;
use App\Scheduling\Exceptions\InvalidCronExpression;

/**
 * Registers what runs when. Implementations hand the definition to a scheduling engine
 * (Laravel today, crunz possibly later); execution always goes through {@see TaskRunner}.
 */
interface Scheduler
{
    /**
     * @param  non-empty-string  $id  stable and unique, [A-Za-z0-9._-], max 100 chars; used in lock names and logs
     * @param  non-empty-string  $cron  crontab syntax, e.g. "0 3 * * *"
     *
     * @throws InvalidCronExpression
     * @throws DuplicateTaskId
     * @throws \InvalidArgumentException when the id is not allowed
     */
    public function schedule(string $id, string $cron, Target $target, ScheduleOptions $options = new ScheduleOptions): void;
}
