<?php

namespace App\Providers;

use App\Locking\Laravel\CarbonClock;
use App\Scheduling\Laravel\LaravelScheduler;
use App\Scheduling\Laravel\RunTaskCommand;
use App\Scheduling\Scheduler;
use App\Scheduling\TaskRegistry;
use App\Scheduling\TaskRunner;
use DateTimeZone;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Support\ServiceProvider;
use Psr\Clock\ClockInterface;

class SchedulingServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        // The runner reads time through PSR-20; Laravel doesn't bind it. An app's own clock binding wins.
        $this->app->bindIf(ClockInterface::class, CarbonClock::class, shared: true);

        $this->app->singleton(TaskRegistry::class);

        $this->app->singleton(Scheduler::class, fn (Application $app): Scheduler => new LaravelScheduler(
            $app->make(TaskRegistry::class),
            $app->make(Schedule::class),
            new DateTimeZone(config('app.schedule_timezone') ?? config('app.timezone')),
        ));

        $this->app->singleton(TaskRunner::class);
    }

    public function boot(): void
    {
        if ($this->app->runningInConsole()) {
            $this->commands([RunTaskCommand::class]);
        }
    }
}
