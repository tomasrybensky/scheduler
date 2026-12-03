<?php

use App\Locking\Lock;
use App\Locking\Mutex;
use App\Scheduling\CommandTarget;
use App\Scheduling\Exceptions\UnknownTask;
use App\Scheduling\ScheduledTask;
use App\Scheduling\ScheduleOptions;
use App\Scheduling\Target;
use App\Scheduling\TaskRegistry;
use App\Scheduling\TaskResult;
use App\Scheduling\TaskRunner;
use App\Scheduling\TaskTarget;
use Illuminate\Container\Container;
use Tests\Fixtures\Tasks\FailingTask;
use Tests\Fixtures\Tasks\RecordingTask;
use Tests\Fixtures\Tasks\UnresolvableTask;
use Tests\Support\FakeClock;
use Tests\Support\InMemoryMutex;
use Tests\Support\RecordingLogger;

beforeEach(function () {
    RecordingTask::reset();
    $this->clock = new FakeClock(new DateTimeImmutable('2026-12-01 03:00:30', new DateTimeZone('Europe/Prague')));
    $this->mutex = new InMemoryMutex($this->clock);
    $this->logger = new RecordingLogger;
});

function runnerWith(
    object $test,
    ?Target $target = null,
    ?ScheduleOptions $options = null,
    string $cron = '0 3 * * *',
    ?Mutex $mutex = null,
): TaskRunner {
    $registry = new TaskRegistry;
    $registry->add(new ScheduledTask(
        'demo',
        $cron,
        $target ?? new TaskTarget(RecordingTask::class),
        $options ?? new ScheduleOptions(lockTtlSeconds: 60),
        new DateTimeZone('Europe/Prague'),
    ));

    return new TaskRunner($registry, $mutex ?? $test->mutex, new Container, $test->logger, $test->clock);
}

it('runs a task class and reports success', function () {
    $result = runnerWith($this)->runManually('demo');

    expect($result)->toBe(TaskResult::Succeeded)
        ->and(RecordingTask::$runs)->toBe(1);
});

it('releases the run lock after a successful run', function () {
    runnerWith($this)->runManually('demo');

    expect($this->mutex->acquire('task:demo', 60))->not->toBeNull();
});

it('releases the run lock when the task throws', function () {
    $result = runnerWith($this, new TaskTarget(FailingTask::class))->runManually('demo');

    expect($result)->toBe(TaskResult::Failed)
        ->and($this->mutex->acquire('task:demo', 60))->not->toBeNull()
        ->and($this->logger->hasRecordFor('error', 'demo'))->toBeTrue();
});

it('skips when the previous run still holds the run lock', function () {
    $this->mutex->acquire('task:demo', 60);

    $result = runnerWith($this)->runManually('demo');

    expect($result)->toBe(TaskResult::Skipped)
        ->and(RecordingTask::$runs)->toBe(0)
        ->and($this->logger->hasRecordFor('warning', 'demo'))->toBeTrue();
});

it('runs without a lock when overlap prevention is off', function () {
    $this->mutex->acquire('task:demo', 60);

    $result = runnerWith($this, options: new ScheduleOptions(preventOverlap: false))->runManually('demo');

    expect($result)->toBe(TaskResult::Succeeded)
        ->and(RecordingTask::$runs)->toBe(1);
});

it('skips a scheduled run whose slot another host already took', function () {
    $this->mutex->acquire('task:demo:slot:202612010200', 3600);

    $result = runnerWith($this)->runScheduled('demo');

    expect($result)->toBe(TaskResult::Skipped)
        ->and(RecordingTask::$runs)->toBe(0);
});

it('tells the task which scheduled slot it runs for', function () {
    runnerWith($this)->runScheduled('demo');

    expect(RecordingTask::$lastContext?->scheduledFor()?->format('Y-m-d H:i e'))->toBe('2026-12-01 03:00 Europe/Prague');
});

it('gives a manual run no scheduled slot', function () {
    runnerWith($this)->runManually('demo');

    expect(RecordingTask::$lastContext?->scheduledFor())->toBeNull();
});

it('skips the same slot again after the first run finished', function () {
    $runner = runnerWith($this, cron: '* * * * *');

    $first = $runner->runScheduled('demo');
    $second = $runner->runScheduled('demo');

    expect($first)->toBe(TaskResult::Succeeded)
        ->and($second)->toBe(TaskResult::Skipped)
        ->and(RecordingTask::$runs)->toBe(1);
});

it('runs the next slot after the previous slot ran', function () {
    $runner = runnerWith($this, cron: '* * * * *');

    $first = $runner->runScheduled('demo');
    $this->clock->advance(60);
    $second = $runner->runScheduled('demo');

    expect($first)->toBe(TaskResult::Succeeded)
        ->and($second)->toBe(TaskResult::Succeeded)
        ->and(RecordingTask::$runs)->toBe(2);
});

it('ignores the slot lock on a manual run', function () {
    $this->mutex->acquire('task:demo:slot:202612010200', 3600);

    $result = runnerWith($this)->runManually('demo');

    expect($result)->toBe(TaskResult::Succeeded);
});

it('fails without running the task when the lock store is down', function () {
    $unavailableStore = new class implements Mutex
    {
        public function acquire(string $name, int $ttlSeconds): ?Lock
        {
            throw new RuntimeException('Connection refused');
        }

        public function synchronized(string $name, int $ttlSeconds, callable $callback): mixed
        {
            throw new RuntimeException('Connection refused');
        }
    };

    $result = runnerWith($this, mutex: $unavailableStore)->runManually('demo');

    expect($result)->toBe(TaskResult::Failed)
        ->and(RecordingTask::$runs)->toBe(0)
        ->and($this->logger->hasRecordFor('error', 'demo'))->toBeTrue();
});

it('keeps the result when releasing the lock throws', function () {
    $storeLostDuringRun = new class implements Mutex
    {
        public function acquire(string $name, int $ttlSeconds): ?Lock
        {
            return new class($name) implements Lock
            {
                public function __construct(private readonly string $name) {}

                public function name(): string
                {
                    return $this->name;
                }

                public function owner(): string
                {
                    return str_repeat('0', 32);
                }

                public function expiresAt(): DateTimeImmutable
                {
                    return new DateTimeImmutable;
                }

                public function refresh(?int $ttlSeconds = null): void {}

                public function release(): bool
                {
                    throw new RuntimeException('Connection lost');
                }
            };
        }

        public function synchronized(string $name, int $ttlSeconds, callable $callback): mixed
        {
            return null;
        }
    };

    $result = runnerWith($this, mutex: $storeLostDuringRun)->runManually('demo');

    expect($result)->toBe(TaskResult::Succeeded)
        ->and($this->logger->hasRecordFor('warning', 'demo'))->toBeTrue();
});

it('fails and releases the lock when the task cannot be resolved', function () {
    $result = runnerWith($this, new TaskTarget(UnresolvableTask::class))->runManually('demo');

    expect($result)->toBe(TaskResult::Failed)
        ->and($this->mutex->acquire('task:demo', 60))->not->toBeNull()
        ->and($this->logger->hasRecordFor('error', 'demo'))->toBeTrue();
});

it('runs a command and reports its exit code', function (array $argv, TaskResult $expected) {
    $result = runnerWith($this, new CommandTarget($argv))->runManually('demo');

    expect($result)->toBe($expected);
})->with([
    'exit code 0' => [[PHP_BINARY, '-r', 'exit(0);'], TaskResult::Succeeded],
    'exit code 3' => [[PHP_BINARY, '-r', 'exit(3);'], TaskResult::Failed],
]);

it('fails when the command binary does not exist', function () {
    $result = runnerWith($this, new CommandTarget(['/nonexistent/binary']))->runManually('demo');

    expect($result)->toBe(TaskResult::Failed)
        ->and($this->logger->hasRecordFor('error', 'demo'))->toBeTrue();
});

it('throws UnknownTask for an unregistered id', function () {
    expect(fn () => runnerWith($this)->runManually('nope'))->toThrow(UnknownTask::class);
});
