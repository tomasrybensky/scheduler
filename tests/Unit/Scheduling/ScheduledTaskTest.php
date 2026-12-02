<?php

use App\Scheduling\CommandTarget;
use App\Scheduling\Exceptions\InvalidCronExpression;
use App\Scheduling\ScheduledTask;
use App\Scheduling\ScheduleOptions;

function scheduledTask(string $id = 'reports.daily', string $cron = '0 3 * * *', string $timezone = 'Europe/Prague'): ScheduledTask
{
    return new ScheduledTask($id, $cron, new CommandTarget(['php', '-v']), new ScheduleOptions, new DateTimeZone($timezone));
}

it('rejects an invalid cron expression', function () {
    expect(fn () => scheduledTask(cron: '61 * * * *'))->toThrow(InvalidCronExpression::class);
});

it('rejects an id that is unsafe for lock names and argv', function (string $id) {
    expect(fn () => scheduledTask(id: $id))->toThrow(InvalidArgumentException::class);
})->with([
    'empty' => '',
    'with a space' => 'has space',
    'with a semicolon' => 'a;rm',
    'longer than 100 characters' => str_repeat('a', 101),
]);

it('returns the current minute as due time when the task is due now', function () {
    $now = new DateTimeImmutable('2026-12-01 03:00:40', new DateTimeZone('Europe/Prague'));

    $dueTime = scheduledTask()->dueTimeAt($now);

    expect($dueTime->format('Y-m-d H:i:s e'))->toBe('2026-12-01 03:00:00 Europe/Prague');
});

it('returns the previous due time when the run starts late', function () {
    $now = new DateTimeImmutable('2026-12-01 03:04:10', new DateTimeZone('Europe/Prague'));

    $dueTime = scheduledTask()->dueTimeAt($now);

    expect($dueTime->format('Y-m-d H:i:s e'))->toBe('2026-12-01 03:00:00 Europe/Prague');
});

it('computes the same due time on hosts with different default timezones', function () {
    $originalTimezone = date_default_timezone_get();

    try {
        date_default_timezone_set('America/New_York');
        $fromNewYorkHost = scheduledTask()->dueTimeAt(new DateTimeImmutable('2026-12-01 02:00:40 UTC'));

        date_default_timezone_set('Asia/Tokyo');
        $fromTokyoHost = scheduledTask()->dueTimeAt(new DateTimeImmutable('2026-12-01 02:00:40 UTC'));
    } finally {
        date_default_timezone_set($originalTimezone);
    }

    expect($fromNewYorkHost->getTimestamp())->toBe($fromTokyoHost->getTimestamp())
        ->and($fromNewYorkHost->getTimestamp())->toBe((new DateTimeImmutable('2026-12-01 02:00:00 UTC'))->getTimestamp());
});
