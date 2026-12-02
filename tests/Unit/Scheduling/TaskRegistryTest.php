<?php

use App\Scheduling\CommandTarget;
use App\Scheduling\Exceptions\DuplicateTaskId;
use App\Scheduling\Exceptions\UnknownTask;
use App\Scheduling\ScheduledTask;
use App\Scheduling\ScheduleOptions;
use App\Scheduling\TaskRegistry;

function registryTask(string $id): ScheduledTask
{
    return new ScheduledTask($id, '* * * * *', new CommandTarget(['php', '-v']), new ScheduleOptions, new DateTimeZone('UTC'));
}

it('returns a registered task by id', function () {
    $registry = new TaskRegistry;
    $task = registryTask('reports.daily');
    $registry->add($task);

    expect($registry->get('reports.daily'))->toBe($task)
        ->and($registry->all())->toBe([$task]);
});

it('rejects a duplicate task id', function () {
    $registry = new TaskRegistry;
    $registry->add(registryTask('reports.daily'));

    expect(fn () => $registry->add(registryTask('reports.daily')))->toThrow(DuplicateTaskId::class);
});

it('throws UnknownTask for an unregistered id', function () {
    expect(fn () => (new TaskRegistry)->get('nope'))->toThrow(UnknownTask::class);
});
