<?php

namespace App\Scheduling\Exceptions;

final class DuplicateTaskId extends SchedulingException
{
    public static function for(string $taskId): self
    {
        return new self("Task [{$taskId}] is already scheduled.");
    }
}
