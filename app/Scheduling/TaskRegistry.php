<?php

namespace App\Scheduling;

use App\Scheduling\Exceptions\DuplicateTaskId;
use App\Scheduling\Exceptions\UnknownTask;

/**
 * All registered tasks of this process, by id. Shared by the engine adapter and the runner.
 */
final class TaskRegistry
{
    /** @var array<string, ScheduledTask> */
    private array $tasks = [];

    /**
     * @throws DuplicateTaskId
     */
    public function add(ScheduledTask $task): void
    {
        if (isset($this->tasks[$task->id])) {
            throw DuplicateTaskId::for($task->id);
        }

        $this->tasks[$task->id] = $task;
    }

    /**
     * @throws UnknownTask
     */
    public function get(string $id): ScheduledTask
    {
        return $this->tasks[$id] ?? throw UnknownTask::for($id);
    }

    /**
     * @return list<ScheduledTask>
     */
    public function all(): array
    {
        return array_values($this->tasks);
    }
}
