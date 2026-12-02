<?php

use App\Locking\Laravel\DatabaseMutex;
use App\Locking\Laravel\RedisMutex;
use App\Locking\Mutex;
use Illuminate\Support\Facades\Redis;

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

it('keeps the locks connection on its own Redis database when REDIS_URL is set', function () {
    putenv('REDIS_URL=redis://127.0.0.1:6379/0');
    $_ENV['REDIS_URL'] = $_SERVER['REDIS_URL'] = 'redis://127.0.0.1:6379/0';

    try {
        $this->refreshApplication();

        $selectedDatabase = Redis::connection('locks')->client()->getDbNum();
    } finally {
        putenv('REDIS_URL');
        unset($_ENV['REDIS_URL'], $_SERVER['REDIS_URL']);
    }

    expect($selectedDatabase)->toBe(15);
});
