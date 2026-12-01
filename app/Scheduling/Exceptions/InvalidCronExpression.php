<?php

namespace App\Scheduling\Exceptions;

final class InvalidCronExpression extends SchedulingException
{
    public static function for(string $taskId, string $cron): self
    {
        return new self("Task [{$taskId}] has an invalid cron expression [{$cron}].");
    }
}
