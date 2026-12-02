<?php

namespace App\Scheduling;

use InvalidArgumentException;

/**
 * Runs a {@see Task} class, resolved from the container when the task is due.
 */
final readonly class TaskTarget implements Target
{
    /**
     * @param  class-string<Task>  $taskClass
     */
    public function __construct(public string $taskClass)
    {
        if (! is_subclass_of($taskClass, Task::class)) {
            throw new InvalidArgumentException("[{$taskClass}] must implement ".Task::class.'.');
        }
    }
}
