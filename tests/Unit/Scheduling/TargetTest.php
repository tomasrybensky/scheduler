<?php

use App\Scheduling\CommandTarget;
use App\Scheduling\TaskTarget;

it('rejects an empty argv', function () {
    expect(fn () => new CommandTarget([]))->toThrow(InvalidArgumentException::class);
});

it('rejects an empty argument', function () {
    expect(fn () => new CommandTarget(['php', '']))->toThrow(InvalidArgumentException::class);
});

it('rejects a class that does not implement Task', function () {
    expect(fn () => new TaskTarget(stdClass::class))->toThrow(InvalidArgumentException::class);
});
