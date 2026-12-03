<?php

use App\Scheduling\ScheduledTask;
use App\Scheduling\ScheduleOptions;
use App\Scheduling\TaskContext;
use App\Scheduling\TaskRegistry;
use App\Scheduling\TaskTarget;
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

test('the heartbeat records its run with the scheduled slot', function () {
    $registry = new TaskRegistry;
    $registry->add(new ScheduledTask(Heartbeat::ID, Heartbeat::CRON, new TaskTarget(Heartbeat::class), new ScheduleOptions, new DateTimeZone('UTC')));
    $clock = new FakeClock(new DateTimeImmutable('2026-12-02 10:07:30', new DateTimeZone('UTC')));

    (new Heartbeat($registry, $clock))->run(TaskContext::withoutLock(Heartbeat::ID));

    expect(Carbon::parse(DB::table('heartbeats')->sole()->slot)->format('H:i'))->toBe('10:00');
});
