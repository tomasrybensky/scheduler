<?php

namespace App\Scheduling;

use App\Scheduling\Exceptions\InvalidCronExpression;
use Cron\CronExpression;
use DateTimeImmutable;
use DateTimeZone;
use InvalidArgumentException;

/**
 * A validated, registered schedule entry.
 */
final readonly class ScheduledTask
{
    /**
     * @throws InvalidCronExpression
     * @throws InvalidArgumentException
     */
    public function __construct(
        public string $id,
        public string $cron,
        public Target $target,
        public ScheduleOptions $options,
        public DateTimeZone $timezone,
    ) {
        if (preg_match('/^[A-Za-z0-9][A-Za-z0-9._-]{0,99}$/', $id) !== 1) {
            throw new InvalidArgumentException("Invalid task id [{$id}]: use 1-100 characters from [A-Za-z0-9._-].");
        }

        if (! CronExpression::isValidExpression($cron)) {
            throw InvalidCronExpression::for($id, $cron);
        }
    }

    /**
     * The scheduled time this run belongs to: the latest due time at or before $now, in the task's timezone.
     */
    public function dueTimeAt(DateTimeImmutable $now): DateTimeImmutable
    {
        $dueTime = (new CronExpression($this->cron))->getPreviousRunDate($now, 0, true, $this->timezone->getName());

        return DateTimeImmutable::createFromMutable($dueTime);
    }
}
