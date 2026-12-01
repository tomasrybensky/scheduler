<?php

namespace App\Scheduling;

use DateTimeZone;
use InvalidArgumentException;

final readonly class ScheduleOptions
{
    /**
     * Run-lock lease; size it to the task's maximum runtime or refresh it from the task.
     *
     * @var positive-int
     */
    public int $lockTtlSeconds;

    /**
     * @param  bool  $preventOverlap  skip a run while the previous one still holds the run lock
     * @param  bool  $onOneServer  run each scheduled slot on one host only (slot lock, never released)
     * @param  int  $lockTtlSeconds  at least 1
     * @param  DateTimeZone|null  $timezone  timezone the cron is evaluated in; null = the application's
     *
     * @throws InvalidArgumentException
     */
    public function __construct(
        public bool $preventOverlap = true,
        public bool $onOneServer = true,
        int $lockTtlSeconds = 3600,
        public ?DateTimeZone $timezone = null,
        public ?string $description = null,
    ) {
        if ($lockTtlSeconds < 1) {
            throw new InvalidArgumentException('lockTtlSeconds must be at least 1.');
        }

        $this->lockTtlSeconds = $lockTtlSeconds;
    }
}
