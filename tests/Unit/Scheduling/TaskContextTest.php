<?php

use App\Locking\Exceptions\LockLost;
use App\Scheduling\TaskContext;
use Tests\Support\FakeClock;
use Tests\Support\InMemoryMutex;

it('extends the lock with the default TTL', function () {
    $clock = new FakeClock;
    $mutex = new InMemoryMutex($clock);
    $context = new TaskContext('demo', $mutex->acquire('task:demo', 10), defaultTtlSeconds: 10);
    $clock->advance(8);

    $context->refreshLock();
    $clock->advance(8);

    expect($mutex->acquire('task:demo', 10))->toBeNull();
});

it('does nothing when there is no lock', function () {
    $context = TaskContext::withoutLock('demo');

    $context->refreshLock();

    expect($context->taskId())->toBe('demo');
});

it('throws LockLost after the lock was taken over', function () {
    $clock = new FakeClock;
    $mutex = new InMemoryMutex($clock);
    $context = new TaskContext('demo', $mutex->acquire('task:demo', 10), defaultTtlSeconds: 10);
    $clock->advance(11);
    $mutex->acquire('task:demo', 10);

    expect(fn () => $context->refreshLock())->toThrow(LockLost::class);
});
