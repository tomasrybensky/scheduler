<?php

use App\Locking\Database\DatabaseMutex;
use App\Locking\Mutex;
use App\Locking\Redis\RedisMutex;

it('resolves the database mutex by default', function () {
    expect(app(Mutex::class))->toBeInstanceOf(DatabaseMutex::class);
});

it('refuses to boot with an unknown lock store', function () {
    config(['locking.store' => 'file']);

    expect(fn () => app(Mutex::class))
        ->toThrow(InvalidArgumentException::class, 'Unsupported lock store [file].');
});

it('resolves the redis mutex when configured', function () {
    config(['locking.store' => 'redis']);

    expect(app(Mutex::class))->toBeInstanceOf(RedisMutex::class);
});
