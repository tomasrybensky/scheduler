<?php

namespace Tests\Fixtures\Tasks;

use App\Scheduling\Task;
use App\Scheduling\TaskContext;
use Countable;

/**
 * Needs an interface nothing is bound to, so the container cannot build it.
 */
final class UnresolvableTask implements Task
{
    public function __construct(private readonly Countable $dependency) {}

    public function run(TaskContext $context): void
    {
        //
    }
}
