<?php

namespace App\Demo;

use App\Demo\Console\LaravelOneServerCommand;
use App\Demo\Tasks\RaceTask;
use App\Demo\Tasks\SlowTask;
use App\Locking\Mutex;
use App\Scheduling\ScheduledTask;
use App\Scheduling\ScheduleOptions;
use App\Scheduling\TaskRegistry;
use App\Scheduling\TaskTarget;
use DateTimeZone;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;

/**
 * Wires the live demo. Kept out of the core and the adapters: nothing here changes how real
 * tasks are scheduled or locked.
 */
class DemoServiceProvider extends ServiceProvider
{
    /** Demo tasks, registered with the runner only: never in Laravel's schedule, never due by themselves. */
    public const RACE_TASK = 'demo.race';

    public const SLOW_TASK = 'demo.slow';

    public function register(): void
    {
        if (! config('demo.enabled')) {
            return;
        }

        // A race child process: run under the click's lock prefix and log to stderr for the page.
        // Read with getenv(), so it also works when the config is cached.
        $prefix = getenv('DEMO_LOCK_PREFIX');

        if (is_string($prefix) && $prefix !== '') {
            $this->app->extend(Mutex::class, fn (Mutex $mutex): Mutex => new PrefixedMutex($mutex, $prefix));
            config(['logging.default' => 'stderr']);
        }
    }

    public function boot(): void
    {
        if (! config('demo.enabled')) {
            return;
        }

        $registry = $this->app->make(TaskRegistry::class);
        $timezone = new DateTimeZone(config('app.timezone'));

        $registry->add(new ScheduledTask(
            self::RACE_TASK,
            '* * * * *',
            new TaskTarget(RaceTask::class),
            new ScheduleOptions(lockTtlSeconds: 60),
            $timezone,
        ));

        $registry->add(new ScheduledTask(
            self::SLOW_TASK,
            '* * * * *',
            new TaskTarget(SlowTask::class),
            new ScheduleOptions(onOneServer: false, lockTtlSeconds: 3),
            $timezone,
        ));

        RateLimiter::for('demo', fn (Request $request): Limit => Limit::perMinute((int) config('demo.rate_limit'))->by((string) $request->ip()));

        if ($this->app->runningInConsole()) {
            $this->commands([LaravelOneServerCommand::class]);
        }
    }
}
