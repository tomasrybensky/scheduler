<?php

use App\Scheduling\TaskContext;
use App\Tasks\Heartbeat;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Tests\Support\FakeClock;

test('the solution page renders with the heartbeat feed', function () {
    DB::table('heartbeats')->insert(['host' => 'web-1', 'slot' => now(), 'created_at' => now()]);

    $this->get('/')
        ->assertOk()
        ->assertSee('Take-home task')
        ->assertSee('The brief and how I read it')
        ->assertSee('Laravel and my runner, side by side')
        ->assertSee('web-1');
});

test('the heartbeat records the scheduled slot it ran for', function () {
    $clock = new FakeClock(new DateTimeImmutable('2026-12-02 10:07:30', new DateTimeZone('UTC')));
    $slot = new DateTimeImmutable('2026-12-02 11:00:00', new DateTimeZone('Europe/Prague'));

    (new Heartbeat($clock))->run(TaskContext::withoutLock(Heartbeat::ID, $slot));

    expect(Carbon::parse(DB::table('heartbeats')->sole()->slot, 'UTC')->format('H:i'))->toBe('10:00');
});

test('a manual heartbeat records when it ran', function () {
    $clock = new FakeClock(new DateTimeImmutable('2026-12-02 10:07:30', new DateTimeZone('UTC')));

    (new Heartbeat($clock))->run(TaskContext::withoutLock(Heartbeat::ID));

    expect(Carbon::parse(DB::table('heartbeats')->sole()->slot, 'UTC')->format('H:i'))->toBe('10:07');
});
