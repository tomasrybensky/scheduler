<?php

use App\Locking\Database\DatabaseMutex;
use Illuminate\Support\Facades\DB;
use Tests\Support\FakeClock;

it('prunes expired rows when the lottery wins', function () {
    $clock = new FakeClock;
    $mutex = new DatabaseMutex(DB::connection()->getPdo(), $clock, pruneLottery: [1, 1]);
    $mutex->acquire('expired-lock', 1);
    $clock->advance(5);

    $mutex->acquire('other-lock', 60);

    $this->assertDatabaseMissing('mutex_locks', ['name' => 'expired-lock']);
});

it('keeps unexpired rows when pruning', function () {
    $clock = new FakeClock;
    $mutex = new DatabaseMutex(DB::connection()->getPdo(), $clock, pruneLottery: [1, 1]);
    $mutex->acquire('live-lock', 60);
    $clock->advance(5);

    $mutex->acquire('other-lock', 60);

    $this->assertDatabaseHas('mutex_locks', ['name' => 'live-lock']);
});

it('rejects a table name that is not an identifier', function () {
    expect(fn () => new DatabaseMutex(DB::connection()->getPdo(), new FakeClock, 'locks; DROP TABLE users'))
        ->toThrow(InvalidArgumentException::class);
});
