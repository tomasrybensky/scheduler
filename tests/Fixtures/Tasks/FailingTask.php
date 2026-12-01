<?php

namespace Tests\Fixtures\Tasks;

use App\Scheduling\Task;
use App\Scheduling\TaskContext;
use RuntimeException;

final class FailingTask implements Task
{
    public function run(TaskContext $context): void
    {
        throw new RuntimeException('boom');
    }
}
