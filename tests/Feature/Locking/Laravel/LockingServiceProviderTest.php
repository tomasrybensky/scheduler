<?php

use App\Locking\Database\DatabaseMutex;
use App\Locking\Mutex;

it('resolves the database mutex by default', function () {
    expect(app(Mutex::class))->toBeInstanceOf(DatabaseMutex::class);
});

it('refuses to boot with an unknown lock store', function () {
    config(['locking.store' => 'file']);

    expect(fn () => app(Mutex::class))
        ->toThrow(InvalidArgumentException::class, 'Unsupported lock store [file].');
});
