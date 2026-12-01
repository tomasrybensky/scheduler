<?php

namespace App\Tasks;

use App\Scheduling\Task;
use App\Scheduling\TaskContext;
use Psr\Log\LoggerInterface;

/**
 * Demo task: proves the scheduler runs by writing a log line.
 */
final class LogHeartbeat implements Task
{
    public function __construct(private readonly LoggerInterface $logger) {}

    public function run(TaskContext $context): void
    {
        $this->logger->info('Heartbeat', ['task' => $context->taskId()]);
    }
}
