<?php

use App\Demo\PrefixedMutex;
use App\Demo\Tasks\Heartbeat;
use App\Scheduling\ScheduledTask;
use App\Scheduling\ScheduleOptions;
use App\Scheduling\TaskContext;
use App\Scheduling\TaskRegistry;
use App\Scheduling\TaskTarget;
use Illuminate\Support\Facades\Route;
use Tests\Support\FakeClock;
use Tests\Support\InMemoryMutex;

test('the page renders with the heartbeat feed', function () {
    DB::table('demo_runs')->insert([
        'kind' => 'heartbeat', 'run_id' => 'h1', 'host' => 'web-1', 'slot' => now(), 'result' => 'Succeeded',
        'created_at' => now(), 'updated_at' => now(),
    ]);

    $this->get('/')
        ->assertOk()
        ->assertSee('How I solved it')
        ->assertSee('The brief and how I read it')
        ->assertSee('Lock lab')
        ->assertSee('web-1');
});

test('the endpoints that start work are rate limited', function () {
    foreach (['demo.lab', 'demo.race', 'demo.slow.start'] as $name) {
        expect(Route::getRoutes()->getByName($name)->gatherMiddleware())->toContain('throttle:demo');
    }
});

test('a visitor only sees their own slow runs', function () {
    DB::table('demo_runs')->insert([
        'kind' => 'slow', 'run_id' => 'someone-else', 'session' => 'other', 'created_at' => now(), 'updated_at' => now(),
    ]);

    $this->getJson('/demo/slow/someone-else')->assertNotFound();
});

test('PrefixedMutex puts every lock in its own namespace and delegates the rest', function () {
    $inner = new InMemoryMutex(new FakeClock);
    $one = new PrefixedMutex($inner, 'demo:one:');
    $two = new PrefixedMutex($inner, 'demo:two:');

    $lock = $one->acquire('task:x', 60);

    expect($lock?->name())->toBe('demo:one:task:x')
        ->and($one->acquire('task:x', 60))->toBeNull()          // same namespace: held
        ->and($two->acquire('task:x', 60))->not->toBeNull()     // another visitor: free
        ->and($inner->acquire('task:x', 60))->not->toBeNull();  // the real task: untouched
});

test('the heartbeat records its run with the scheduled slot', function () {
    $registry = new TaskRegistry;
    $registry->add(new ScheduledTask(Heartbeat::ID, Heartbeat::CRON, new TaskTarget(Heartbeat::class), new ScheduleOptions, new DateTimeZone('UTC')));
    $clock = new FakeClock(new DateTimeImmutable('2026-12-02 10:07:30', new DateTimeZone('UTC')));

    (new Heartbeat($registry, $clock))->run(TaskContext::withoutLock(Heartbeat::ID));

    $row = DB::table('demo_runs')->where('kind', 'heartbeat')->sole();
    expect(Carbon\Carbon::parse($row->slot)->format('H:i'))->toBe('10:00')
        ->and($row->result)->toBe('Succeeded');
});
