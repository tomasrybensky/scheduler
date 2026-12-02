<?php

use App\Scheduling\ScheduleOptions;

it('prevents overlap and runs on one server by default', function () {
    $options = new ScheduleOptions;

    expect($options->preventOverlap)->toBeTrue()
        ->and($options->onOneServer)->toBeTrue()
        ->and($options->lockTtlSeconds)->toBe(3600)
        ->and($options->timezone)->toBeNull()
        ->and($options->description)->toBeNull();
});

it('rejects a lock TTL below one second', function () {
    expect(fn () => new ScheduleOptions(lockTtlSeconds: 0))->toThrow(InvalidArgumentException::class);
});
