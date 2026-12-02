<?php

namespace App\Scheduling;

/**
 * A unit of scheduled work. Resolved from the container only when it is due.
 *
 * Not a Laravel queue job: it runs synchronously inside the scheduler:run-task process.
 */
interface Task
{
    public function run(TaskContext $context): void;
}
