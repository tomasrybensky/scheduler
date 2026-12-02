<?php

namespace Tests\Fixtures\Tasks;

use App\Scheduling\Task;
use App\Scheduling\TaskContext;

final class RecordingTask implements Task
{
    public static int $runs = 0;

    public static function reset(): void
    {
        self::$runs = 0;
    }

    public function run(TaskContext $context): void
    {
        self::$runs++;
    }
}
