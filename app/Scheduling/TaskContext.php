<?php

namespace App\Scheduling;

use App\Locking\Exceptions\LockLost;
use App\Locking\Lock;

/**
 * Passed to {@see Task::run()}. Lets long tasks renew their run-lock lease.
 */
final class TaskContext
{
    /**
     * @param  positive-int  $defaultTtlSeconds  the task's lockTtlSeconds
     */
    public function __construct(
        private readonly string $taskId,
        private readonly ?Lock $lock,
        private readonly int $defaultTtlSeconds,
    ) {}

    public static function withoutLock(string $taskId): self
    {
        return new self($taskId, null, 1);
    }

    public function taskId(): string
    {
        return $this->taskId;
    }

    /**
     * Extend the run lock; does nothing when the task runs without one.
     *
     * @param  positive-int|null  $ttlSeconds  null = the task's lockTtlSeconds
     *
     * @throws LockLost when the lease already expired or another run took it over: stop working
     */
    public function refreshLock(?int $ttlSeconds = null): void
    {
        $this->lock?->refresh($ttlSeconds ?? $this->defaultTtlSeconds);
    }
}
