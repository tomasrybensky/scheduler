<?php

namespace App\Scheduling;

use App\Locking\Exceptions\LockLost;
use App\Locking\Lock;
use DateTimeImmutable;

/**
 * Passed to {@see Task::run()}. Tells the task which scheduled run it is and lets long tasks
 * renew their run-lock lease.
 */
final class TaskContext
{
    /**
     * @param  positive-int  $defaultTtlSeconds  the task's lockTtlSeconds
     * @param  DateTimeImmutable|null  $scheduledFor  the due time of this run; null for a manual run
     */
    public function __construct(
        private readonly string $taskId,
        private readonly ?Lock $lock,
        private readonly int $defaultTtlSeconds,
        private readonly ?DateTimeImmutable $scheduledFor = null,
    ) {}

    public static function withoutLock(string $taskId, ?DateTimeImmutable $scheduledFor = null): self
    {
        return new self($taskId, null, 1, $scheduledFor);
    }

    public function taskId(): string
    {
        return $this->taskId;
    }

    /**
     * The scheduled time this run belongs to (the same for every host), in the task's timezone.
     * A natural idempotency key. Null when the task was started by hand.
     */
    public function scheduledFor(): ?DateTimeImmutable
    {
        return $this->scheduledFor;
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
