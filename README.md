# Scheduler & Mutex: framework-independent scheduling on Laravel

Two contracts the application depends on instead of Laravel:

- **`Scheduler`** registers tasks with an engine (Laravel today, crunz possibly later). A task is a plain class with no Laravel types.
- **`Mutex`** is a lock with a lease that only its owner can renew or release.

Laravel decides *when* a task is due; my runner decides *how* it runs, under those locks.

**Solution page: https://scheduler-production-m5ponk.laravel.cloud** The problem, the design, the trade-offs and the proof are there.

## Where to look

- Contracts: `app/Scheduling` (`Scheduler`, `Task`, `ScheduleOptions`, ...) and `app/Locking` (`Mutex`, `Lock`). No Laravel imports, enforced by a test.
- Runner: `app/Scheduling/TaskRunner.php`
- Laravel adapters: `app/Scheduling/Laravel`, `app/Locking/Laravel`
- Registered tasks: `routes/console.php`

## Run it

```bash
composer setup                                          # install, .env, migrate, build
php artisan schedule:list                               # registered tasks
php artisan scheduler:run-task heartbeat --scheduled    # run twice: the second is skipped
composer test                                           # Pint, PHPStan, Pest
```

In production, the usual `* * * * * php artisan schedule:run` on every host, and `LOCK_STORE` set to a store every host shares (`locks` for the database, or `locks_redis`).

## Use it

```php
$scheduler->schedule(
    id: 'feed.import',
    cron: '*/5 * * * *',
    target: new TaskTarget(ImportFeed::class),     // or new CommandTarget([PHP_BINARY, 'artisan', 'backup:run'])
    options: new ScheduleOptions(lockTtlSeconds: 60),
);

final class ImportFeed implements Task
{
    public function __construct(private Feed $feed) {}

    public function run(TaskContext $context): void
    {
        foreach ($this->feed->batches() as $batch) {
            $this->feed->import($batch);
            $context->refreshLock();               // renews the lease; throws LockLost if it was lost
        }
    }
}

$mutex->synchronized("import:customer:{$id}", 120, fn (Lock $lock) => $importer->run($id));
```

## Assumptions

- Several hosts may run the scheduler, sharing one durable lock store, with synced clocks.
- "Own mutex" means my own contract, implemented on Laravel's atomic locks.
- "Crony/joby" means scheduled tasks, not queue jobs.
- Laravel 13, the current version.
- The core uses `dragonmantank/cron-expression` to parse cron. It's a small library with no I/O that both Laravel and crunz depend on, so it doesn't tie the core to either engine.

## Questions

1. How many hosts run the scheduler, and on which cache store?
2. What does "unreliable" mean for you: duplicate runs, stuck tasks, something else?
3. What's driving crunz?
4. Do you already have a queue abstraction?
