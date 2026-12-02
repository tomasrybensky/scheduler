<?php

namespace App\Scheduling\Exceptions;

final class UnknownTask extends SchedulingException
{
    public static function for(string $taskId): self
    {
        return new self("Unknown task [{$taskId}].");
    }
}
