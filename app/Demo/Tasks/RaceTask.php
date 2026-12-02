<?php

namespace App\Demo\Tasks;

use App\Scheduling\Task;
use App\Scheduling\TaskContext;

/**
 * Demo task for "two servers, one minute": takes a moment, so the losing process clearly
 * loses on the slot lock and not because the winner was already done.
 */
final class RaceTask implements Task
{
    public function run(TaskContext $context): void
    {
        usleep(1_500_000);
    }
}
