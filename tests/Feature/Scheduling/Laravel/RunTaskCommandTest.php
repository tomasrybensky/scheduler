<?php

use App\Locking\Mutex;
use App\Scheduling\ScheduleOptions;
use App\Scheduling\Scheduler;
use App\Scheduling\TaskTarget;
use Tests\Fixtures\Tasks\FailingTask;
use Tests\Fixtures\Tasks\RecordingTask;

beforeEach(function () {
    RecordingTask::reset();
    app(Scheduler::class)->schedule('demo', '* * * * *', new TaskTarget(RecordingTask::class), new ScheduleOptions(lockTtlSeconds: 60));
});

it('runs a registered task and exits with 0', function () {
    $this->artisan('scheduler:run-task', ['id' => 'demo'])->assertExitCode(0);

    expect(RecordingTask::$runs)->toBe(1);
    $this->assertDatabaseCount('cache_locks', 0);
});

it('skips and exits with 0 while the task is already running', function () {
    app(Mutex::class)->acquire('task:demo', 60);

    $this->artisan('scheduler:run-task', ['id' => 'demo'])
        ->expectsOutputToContain('Skipped')
        ->assertExitCode(0);

    expect(RecordingTask::$runs)->toBe(0);
});

it('applies the slot lock only for scheduled runs', function () {
    $this->travelTo(new DateTimeImmutable('2026-12-01 03:00:10 UTC'));

    $this->artisan('scheduler:run-task', ['id' => 'demo', '--scheduled' => true])->assertExitCode(0);
    $this->artisan('scheduler:run-task', ['id' => 'demo', '--scheduled' => true])->assertExitCode(0);
    $runsAfterScheduled = RecordingTask::$runs;
    $this->artisan('scheduler:run-task', ['id' => 'demo'])->assertExitCode(0);

    expect($runsAfterScheduled)->toBe(1)
        ->and(RecordingTask::$runs)->toBe(2);
});

it('exits with 1 when the task fails', function () {
    app(Scheduler::class)->schedule('failing', '* * * * *', new TaskTarget(FailingTask::class));

    $this->artisan('scheduler:run-task', ['id' => 'failing'])->assertExitCode(1);
});

it('exits with 1 for an unknown task id', function () {
    $this->artisan('scheduler:run-task', ['id' => 'nope'])
        ->expectsOutputToContain('Unknown task [nope].')
        ->assertExitCode(1);
});
