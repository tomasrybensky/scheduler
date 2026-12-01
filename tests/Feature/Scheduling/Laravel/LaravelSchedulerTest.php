<?php

use App\Scheduling\Exceptions\DuplicateTaskId;
use App\Scheduling\Laravel\LaravelScheduler;
use App\Scheduling\ScheduleOptions;
use App\Scheduling\TaskRegistry;
use App\Scheduling\TaskTarget;
use Illuminate\Console\Scheduling\Event;
use Illuminate\Console\Scheduling\Schedule;
use Tests\Fixtures\Tasks\RecordingTask;

function scheduledEventsFor(string $taskId): array
{
    return array_values(array_filter(
        app(Schedule::class)->events(),
        fn (Event $event) => str_contains((string) $event->command, "scheduler:run-task '{$taskId}'"),
    ));
}

function laravelScheduler(string $defaultTimezone = 'UTC'): LaravelScheduler
{
    return new LaravelScheduler(new TaskRegistry, app(Schedule::class), new DateTimeZone($defaultTimezone));
}

it('registers a background run-task event with the cron and timezone', function () {
    laravelScheduler()->schedule(
        'reports.daily',
        '0 3 * * *',
        new TaskTarget(RecordingTask::class),
        new ScheduleOptions(timezone: new DateTimeZone('Europe/Prague')),
    );

    $events = scheduledEventsFor('reports.daily');

    expect($events)->toHaveCount(1)
        ->and($events[0]->command)->toContain('--scheduled')
        ->and($events[0]->expression)->toBe('0 3 * * *')
        ->and($events[0]->timezone)->toBe('Europe/Prague')
        ->and($events[0]->runInBackground)->toBeTrue()
        ->and($events[0]->description)->toBe('reports.daily');
});

it('uses the application schedule timezone when none is given', function () {
    laravelScheduler('America/New_York')->schedule('reports.daily', '0 3 * * *', new TaskTarget(RecordingTask::class));

    expect(scheduledEventsFor('reports.daily')[0]->timezone)->toBe('America/New_York');
});

it('makes the event due at the scheduled local time', function () {
    laravelScheduler()->schedule(
        'reports.daily',
        '0 3 * * *',
        new TaskTarget(RecordingTask::class),
        new ScheduleOptions(timezone: new DateTimeZone('Europe/Prague')),
    );
    $event = scheduledEventsFor('reports.daily')[0];

    $this->travelTo(new DateTimeImmutable('2026-12-01 03:00:00', new DateTimeZone('Europe/Prague')));
    $dueAtThree = $event->isDue(app());
    $this->travelTo(new DateTimeImmutable('2026-12-01 03:01:00', new DateTimeZone('Europe/Prague')));
    $dueAtOneMinutePast = $event->isDue(app());

    expect($dueAtThree)->toBeTrue()
        ->and($dueAtOneMinutePast)->toBeFalse();
});

it('rejects a duplicate id without registering a second event', function () {
    $scheduler = laravelScheduler();
    $scheduler->schedule('reports.daily', '0 3 * * *', new TaskTarget(RecordingTask::class));

    expect(fn () => $scheduler->schedule('reports.daily', '0 4 * * *', new TaskTarget(RecordingTask::class)))
        ->toThrow(DuplicateTaskId::class)
        ->and(scheduledEventsFor('reports.daily'))->toHaveCount(1);
});
