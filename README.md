# Scheduler & Mutex: framework-independent scheduling on Laravel

A take-home solution: two small contracts, `Scheduler` and `Mutex`, that the application depends on instead of Laravel, a working Laravel implementation, and a mutex that replaces Laravel's *scheduler* mutex, which can release another process's lock, blocks a crashed task for up to 24 hours, and silently fails open when misconfigured. Laravel's atomic locks themselves are fine, so the mutex is a thin adapter over them on a dedicated, durable store; what changes is that our runner keeps the lock it acquired and releases it itself.

The idea in one sentence: **Laravel only decides *when* a task is due; our runner decides *how* it runs**. It takes the locks, runs the task and releases the locks. That makes the locking correct, and it means switching to crunz changes only the "when" part.

---

## Contents

1. [Quick start](#quick-start)
2. [Usage](#usage)
3. [Design](#design)
4. [Decisions and alternatives](#decisions-and-alternatives)
5. [Why not Laravel's mutex](#why-not-laravels-mutex)
6. [Assumptions](#assumptions)
7. [Not built, and how it would be](#not-built-and-how-it-would-be)
8. [Trade-offs: would I do this in production?](#trade-offs-would-i-do-this-in-production)
9. [Questions for you](#questions-for-you)
10. [Tests](#tests)

---

## Quick start

```bash
composer setup                 # install, .env, key, migrate, build assets
php artisan migrate            # creates the mutex_locks table (included in setup)
```

Add one crontab line on every host that should run the scheduler:

```cron
* * * * * cd /path/to/app && php artisan schedule:run >> /dev/null 2>&1
```

Choose the lock store in `.env`. It must be shared by **every** host that runs the scheduler:

```dotenv
LOCK_STORE=locks         # a cache store from config/cache.php: locks (database, default) or locks_redis
LOCK_DB_CONNECTION=      # locks store only, optional: a dedicated DB connection for locks
REDIS_LOCKS_DB=2         # locks_redis only: its own database, never the cache's
REDIS_LOCKS_URL=         # optional; REDIS_URL is deliberately NOT used for locks (its path would override the database)
```

Only stores using the `database` or `redis` cache driver are accepted. Anything else (`file`, `array`, `memcached`, an undefined name, ...) throws when the `Mutex` is resolved, so a misconfiguration can't silently fall back to local locks.

Try it:

```bash
php artisan schedule:list                     # shows the registered tasks
php artisan scheduler:run-task heartbeat      # runs one task by hand, under its run lock
php artisan schedule:run                      # what cron calls every minute
```

`heartbeat` writes a `Heartbeat` line to `storage/logs/laravel.log` every minute. Run `schedule:run` twice within one minute: the second run logs `Skipped: this scheduled slot was already claimed`. That's the one-server lock doing its job, with the second run standing in for a second host.

---

## Usage

### Register tasks (`routes/console.php`)

```php
$scheduler = app(Scheduler::class);

$scheduler->schedule(
    id: 'reports.daily',                                 // stable, unique: used in lock names and logs
    cron: '0 3 * * *',                                   // crontab syntax, validated here
    target: new TaskTarget(SendDailyReport::class),      // a Task class ...
    options: new ScheduleOptions(
        lockTtlSeconds: 600,                             // size to the task's max runtime
        timezone: new DateTimeZone('Europe/Prague'),
    ),
);

$scheduler->schedule(
    id: 'backup.nightly',
    cron: '30 2 * * *',
    target: new CommandTarget([PHP_BINARY, 'artisan', 'backup:run']),   // ... or a command (argv, no shell)
);
```

`ScheduleOptions` defaults: `preventOverlap: true`, `onOneServer: true`, `lockTtlSeconds: 3600`, `timezone: null` (the app's), `description: null`.

### Write a task

```php
final class SendDailyReport implements Task
{
    public function __construct(private ReportMailer $mailer) {}   // resolved from the container when due

    public function run(TaskContext $context): void
    {
        $this->mailer->sendDaily();
    }
}
```

### Long tasks: renew the lease

```php
public function run(TaskContext $context): void
{
    foreach ($this->feed->batches() as $batch) {
        $this->import($batch);
        $context->refreshLock();          // extends the run lock; throws LockLost if it was lost → stop
    }
}
```

### Use the Mutex anywhere

```php
$mutex->synchronized("import:customer:{$id}", 120, fn (Lock $lock) => $importer->run($id));

// or by hand
if ($lock = $mutex->acquire('reports', 60)) {
    try { /* ... */ } finally { $lock->release(); }
}
```

### Run a task by hand

Always go through the runner, so the run lock applies:

```bash
php artisan scheduler:run-task reports.daily
```

A manual run never claims the one-server slot. Otherwise it would be refused because "this minute's slot already ran". Running a `CommandTarget`'s command directly (`php artisan backup:run`) bypasses the locks. If a task must never run twice whatever starts it, put `$mutex->synchronized(...)` inside the task itself.

---

## Design

### Layers

```
┌──────────────────────────────────────────────────────────────────────────────┐
│ Application      routes/console.php · App\Tasks\* · any code needing a lock  │
└──────────────────────────────────────┬───────────────────────────────────────┘
                                       │ depends only on
┌──────────────────────────────────────▼───────────────────────────────────────┐
│ Core (framework-free, enforced by tests/Unit/ArchitectureTest.php)           │
│  App\Scheduling: Scheduler, Task, Target (CommandTarget, TaskTarget),        │
│                  ScheduleOptions, ScheduledTask, TaskRegistry, TaskRunner,   │
│                  TaskContext, TaskResult                                     │
│  App\Locking:    Mutex, Lock, AbstractMutex, exceptions  (the port only)     │
│  depends on: PSR-3 log, PSR-11 container, PSR-20 clock, cron-expression      │
└──────────────────────────────────────▲───────────────────────────────────────┘
                                       │ implemented / wired by
┌──────────────────────────────────────┴───────────────────────────────────────┐
│ Laravel adapters   App\Scheduling\Laravel: LaravelScheduler, RunTaskCommand, │
│                                            SchedulingServiceProvider         │
│                    App\Locking\Laravel:    CacheLockMutex + CacheLock        │
│                                            (Laravel's atomic locks on the    │
│                                            "locks" or "locks_redis" store),  │
│                                            LockingServiceProvider,           │
│                                            CarbonClock                       │
└──────────────────────────────────────────────────────────────────────────────┘
```

### Runtime: one minute, one task

```
crontab ──► artisan schedule:run (Laravel: which tasks are due?)
              └─► spawns in background: artisan scheduler:run-task reports.daily --scheduled
                    └─► TaskRunner::runScheduled('reports.daily')
                          1. slot lock  task:reports.daily:slot:202612010200   (onOneServer; never released)
                          2. run lock   task:reports.daily                     (preventOverlap; released in finally)
                          3. Task::run(TaskContext)  or  proc_open(argv)
                          4. result Succeeded / Failed / Skipped → log + exit code (0 / 1 / 0)
```

Every task runs in its own process. A crash in one task doesn't affect the others, and tasks run in parallel. That's why the adapter registers them with `runInBackground()`; in the foreground, `schedule:run` runs due tasks one after another.

### Two locks, two problems

| | `preventOverlap` | `onOneServer` |
|---|---|---|
| Question | Is it running **right now**? | Has **this scheduled slot** already run? |
| Lock | `task:{id}`, held for the run, released at the end | `task:{id}:slot:{UTC YmdHi}`, never released, expires after 1 h |
| Problem it solves | A run takes longer than the interval, so the next trigger starts a second copy. Happens on one host too | Every host triggers the same slot seconds apart, so a short task runs once per host |

Neither lock is enough alone. A 7-minute task every 5 minutes needs `preventOverlap`, because each slot has its own key. A 2-second task on two hosts needs `onOneServer`, because by the time the second host starts, the run lock is already free again. The slot is the task's **due time** (`getPreviousRunDate(now, allowCurrent: true)` in the task's timezone, converted to UTC). Every host therefore computes the same key, even one that boots late within the interval.

### Lock lifecycle and ownership

```
FREE ──A: acquire()──► HELD(owner=A, expires_at>now) ──A: release()──► FREE
                         │  ▲ A: refresh() extends expires_at
                         │  └ B: acquire() → null (skip)
                         └─ TTL passes ──► EXPIRED ──B: acquire() = takeover (atomic)──► HELD(owner=B)
                                                       afterwards: A.refresh() → LockLost, A.release() → false
```

Every acquire generates a new random 128-bit owner token and hands it to Laravel's lock as the owner. `CacheLockMutex` keeps the returned `Illuminate\Cache\Lock` inside a `CacheLock` handle, so refresh and release always go through the object that acquired the lock. Laravel does the atomic work:

- **Database** (`locks` store, table `mutex_locks` in Laravel's lock schema: `key`, `owner`, `expiration` in whole seconds): acquiring is `insertOrIgnore()`; if the row exists, an `update()` scoped to "expired" takes over. Refresh is an `update()` scoped to key, owner and `expiration > now`; release deletes by key and owner. Expired rows are pruned by a lottery inside acquire (2 in 100). Tested on SQLite and MySQL; the builder also targets PostgreSQL.
- **Redis** (`locks_redis` store, the separate `locks` connection): `SET key owner EX ttl NX`, plus Laravel's Lua scripts for refresh and release that act only when the stored value is still the caller's owner token.

Three quirks come with Laravel's locks, all accepted:

- **Whole-second precision.** `expiresAt()` is computed on our side (PSR-20 clock), truncated to the second and taken before the store call, so it is never later than the expiry the store enforces.
- **Refreshes are throttled to one per second.** Laravel's database refresh counts *changed* rows, and MySQL doesn't count a row whose value didn't change, so a second refresh within the same second would report a lost lock and abort a healthy task. `CacheLock::refresh()` is therefore a no-op within one second of the previous successful refresh (or the acquire), unless the lease ends within that second: skipping there could hide a lock that was already taken over, so a real refresh runs, and a failed one is confirmed with an ownership check before `LockLost` is thrown. A TTL change requested inside the throttle window is dropped. The throttle always measures Carbon time (the clock Laravel's locks read), never a rebound `ClockInterface`.
- **Releasing your own expired lock may return `true`.** The database store deletes by owner without checking expiry. It still can't release a lock someone else took over, which is the property that matters.

Every store passes **the same contract test suite** (`tests/Feature/Locking/MutexContractTest.php`). The in-memory test double used by the unit tests passes it too.

---

## Decisions and alternatives

Each of these was a real choice. The alternatives are in the right-hand column.

| # | Decision | Chosen | Alternatives considered |
|---|---|---|---|
| D0 | Deployment assumption | Several hosts sharing one **durable** lock store | Single host (then `flock` is enough, but it breaks silently on scaling or rolling deploys); Redis required (infrastructure you may not have) |
| D1 | Scheduler shape | Definitions as data: one `schedule(id, cron, Target, options)` method | A fluent proxy mirroring Laravel (large surface every adapter must implement, copies Laravel's design); our own engine (rewrites cron, timezones and DST, against the brief) |
| D2 | Where locking lives | In our `TaskRunner`, in the `run-task` process | Bridging our mutex into Laravel's `EventMutex`. `forget(Event)` gets no lock handle, so ownership is lost again, and with `runInBackground()` the release happens in another process (`schedule:finish`) |
| D3 | Mutex API | `acquire(): ?Lock` with owner-checked `refresh()` / `release()`, plus `synchronized()` | Boolean `acquire(key)` / `release(key)` (anyone can release any key, which is Laravel's flaw); callback-only (no lease renewal) |
| D4 | Lock stores | Database (default) and Redis, both through Laravel's atomic locks | Native DB locks (`GET_LOCK`, advisory: hold a connection for the whole job, break with poolers, no SQLite); `flock` (one machine only) |
| D5 | What runs | `TaskTarget` (class of `Task`, resolved when due) and `CommandTarget` (argv, no shell) | A command string (escaping and injection); closures (no stable identity, can't run in another process without serialization); a `Task` instance (would cross a process boundary and be built every minute) |
| D6 | TTL and renewal | TTL per task, sized to its maximum runtime; long tasks call `refreshLock()` | Automatic renewal with `pcntl` `SIGALRM` (needs the extension, delayed while waiting on a slow query or I/O); a supervisor process (more moving parts) |
| D7 | Overlap vs one server | Two locks, **both on by default** | Laravel's defaults (both off) fit one scheduler instance with infrequent tasks. We assume several hosts, where duplicates are almost always a bug, and the insurance costs one write per run |
| — | Naming | `Task`, not `Job` | "Job" means a queue job in Laravel. These tasks never touch a queue or the `jobs` table |
| — | Where the stores live | **One `CacheLockMutex` adapter over Laravel's atomic locks on a dedicated durable store (whitelisted):** `locks` (database) or `locks_redis`. The contracts stay framework-free; Laravel's locks were never the problem, the scheduler's use of them was. Accepted quirks: whole-second precision, a 1-second refresh throttle, and releasing your own expired lock returns `true` | Our own query-builder and Redis stores (what this replaced: more code to own for the same guarantees); framework-free stores on plain PDO and phpredis (only pays off when leaving Laravel entirely; switching the scheduler to crunz keeps the Laravel app). The code depends on the `Mutex` port and the shared contract suite keeps any rewrite honest |
| — | Folder layout | Per feature, adapters in a folder named after what they depend on (`Scheduling/Laravel`, `Locking/Laravel`, later `Scheduling/Crunz`) | An `Adapters/` level (names the role, adds a level without new information); top-level layers like `Contracts/` and `Infrastructure/` (splits each feature across the tree) |
| — | Value objects | Plain `final readonly` classes validating in the constructor | `spatie/laravel-data` depends on Laravel, so it can't be in the core, and its strengths (request casting, validation rules) aren't needed here |

Smaller calls: a TTL is required for the database and Redis stores, because neither can tell that the holder died. Lock-store failure **fails closed**: the task isn't started and the result is `Failed`. A failed release is logged, and the lock expires on its own. Contention is a `Skipped` result with a warning in the log, never a silent skip. Expired database rows are pruned by a small lottery inside `acquire()` (2 in 100).

---

## Why not Laravel's mutex

To be fair to Laravel first: `Cache::lock()` itself is solid. It has an owner token and an owner-checked `refresh()`. The problem is **how the scheduler uses it**. Line references are to `laravel/framework` v13.44.1.

1. **Ownership is thrown away.** `CacheEventMutex::create()` (`Console/Scheduling/CacheEventMutex.php:41`) acquires a lock and discards the object. `forget()` (`:80`) builds a *new* lock object and calls `forceRelease()` (`:85`). The consequence, with `withoutOverlapping(10)`: A runs 12 minutes and its lock expires at 10. B acquires at 11. A finishes at 12 and deletes **B's** lock. C starts at 13 while B is still running.
2. **The lock is released by a timer, not when the process dies.** The default `withoutOverlapping()` TTL is 1440 minutes (`ManagesAttributes.php:184`). A crash (OOM, SIGKILL, killed container) silently skips the task for up to 24 hours; the docs suggest `schedule:clear-cache`. A shorter TTL makes problem 1 more likely.
3. **The release paths are fragile.** The signal handler needs `pcntl` and is skipped for background tasks (`Event.php:908`). Background tasks release through a follow-up `schedule:finish` command (`CommandBuilder.php:52`) that never runs if the process is killed.
4. **The store may lose data by itself.** Memcached and Redis eviction, or a restart without persistence, drop the lock. `cache:clear` deletes the locks on memcached, on Redis when cache and locks share a database, and on the file store in Laravel 8–12, where `lock_path` equals the data directory. Upgrading to 13 keeps the old config.
5. **Misconfiguration fails open.** With the `file` or `array` store and several containers, each container has its own locks. There's no error; the task just runs everywhere. (`FileStore::add()` *is* atomic on one filesystem, `Cache/FileStore.php:114`, but it's local.)
6. **`onOneServer()` keys on the hour and minute** (`CacheSchedulingMutex.php:45`), so hosts whose clocks disagree across a minute boundary both run. Our slot key has the same limitation, which is why NTP is listed under assumptions.

Laravel's defaults are reasonable for what they assume: one scheduler instance and infrequent tasks. The flaws matter once you opt into `withoutOverlapping()` or `onOneServer()`, and once "one instance" stops being true (rolling deploys, scaling, Laravel Cloud replicas).

---

## Assumptions

- **Several hosts may run the scheduler.** Every host reaches the same durable lock store. A design that is correct on several hosts is also correct on one.
- **Clocks are synced (NTP).** Lease expiry and slot keys depend on them.
- **The lock store is one of the two dedicated stores** (`locks` or `locks_redis`), never the general cache store, so `cache:clear` on the default store doesn't touch the locks. `php artisan cache:clear locks` would, so don't.
- **Redis, if used, can't lose lock keys:**
  - `maxmemory-policy noeviction`, because lock keys have a TTL and would be candidates for `volatile-*` eviction;
  - its own database or instance, never shared with the cache (`cache:clear` runs `FLUSHDB`);
  - persistence on. AOF `everysec` can still lose about 1 s, and async replication can lose a fresh lock on failover. That's accepted for cron.
- **Database locks use the primary,** never a read replica. A lock taken inside an open transaction on the same connection would roll back with it, so `LOCK_DB_CONNECTION` should name a separate connection defined in `config/database.php`.
- **One-second resolution is enough.** Leases are sized in seconds to minutes, so whole-second expiry and a refresh at most once per second cost nothing in practice.
- **Scheduled tasks are not interactive.** A command's stdin is closed; stdout and stderr are forwarded.
- **Built and tested on Laravel 13.44** (the brief links the 12.x docs). Other versions were not tested.
- **A no-TTL guarantee isn't possible with these stores.** If a process pauses longer than its lease (GC, VM freeze, network partition), another process can take over while the first one still thinks it holds the lock. Strict mutual exclusion would need fencing tokens checked by the protected resource. For cron, a lease plus renewal is the usual trade-off.

---

## Not built, and how it would be

**crunz adapter.** Only the "when" part changes. Task registrations, `TaskRunner`, the `Mutex` and the stores stay as they are. A `CrunzScheduler` would generate a tasks file:

```php
// tasks/AppTasks.php, generated from the TaskRegistry
$schedule = new Crunz\Schedule();
$schedule->run(PHP_BINARY.' artisan scheduler:run-task reports.daily --scheduled')
    ->cron('0 3 * * *')
    ->timezone('Europe/Prague');
return $schedule;
```

You then bind `Scheduler` to `CrunzScheduler` and change the crontab line to `vendor/bin/crunz schedule:run`. crunz's own `preventOverlapping()` isn't used, for the same reason Laravel's isn't.

**Queues.** A real application would push heavy work to a queue. Scheduling (*when*) and queueing (*where, with retries*) are separate concerns, and crunz has no queue, so it isn't part of the `Scheduler` contract. There are two ways to connect them:

- **Composition (start here):** a `Task` whose `run()` only dispatches a job through the app's own queue adapter.
- **A marker interface** such as `QueuedTask`: the runner pushes `{taskId, slot}` to the queue and the worker calls the same `TaskRunner`.

Either way the locks need care. The **slot** lock is taken at *dispatch*, and the **run** lock in the *worker*; otherwise a queue retry would find its slot taken and silently skip. For queue jobs themselves, Laravel's tools apply: `ShouldBeUniqueUntilProcessing` plus `WithoutOverlapping` ("process the latest state once"), and `#[DebounceFor]` for bursts. Note that `Schedule::job()->withoutOverlapping()` only protects the *dispatch*, not the run.

**`flock` store.** On a single server, a `FlockMutex` would be the simplest *and* most correct option. The kernel releases the lock when the process dies, so no TTL is needed. It wasn't built because it contradicts the multi-host assumption, and with several hosts it fails open.

---

## Trade-offs: would I do this in production?

I built what the brief asks for, and kept the contracts small. The abstraction still has real costs:

- **Every Laravel scheduler feature must be re-exposed by hand,** or it isn't available: `environments()`, `between()`, maintenance-mode behaviour, before/after hooks, ping URLs, emailing output, sub-minute tasks, queue dispatch. You end up with only what both engines can do.
- **The API is worse than needed.** It has to fit every engine, so it's less expressive than Laravel's fluent API. (Honestly, I like Laravel's better.)
- **Upgrades still break you,** just in the adapter instead of the app. The coupling has moved, not disappeared.
- **It costs the team.** Everyone knows `Schedule::command()->daily()`, nobody knows this API, and there's one more place to look when a task doesn't run.
- **The switch rarely happens.** Rewriting one file of schedule definitions is a small job.

**What is worth it regardless:** the `Mutex`. It fixes a real production problem and is useful far beyond the scheduler. Task logic in plain classes is also worth it, because it's easier to test.

**My recommendation, unless the move to crunz (or off Laravel) is real:** use Laravel's scheduler directly in `routes/console.php`, keep task logic in plain classes, and protect them with our `Mutex` (`synchronized()` inside the task). You keep every Laravel feature, queues included, and still fix the unreliable lock. The `Scheduler` abstraction pays off when several modules register their own tasks, when tasks are defined at runtime (from the database, per tenant), or when the engine really is going to change.

---

## Questions for you

1. **Infrastructure:** how many hosts or containers run the scheduler (one, several, Laravel Cloud, Kubernetes)? Do you have Redis, and is it persistent and separate from the cache?
2. **Which Laravel version and cache store do you use?** On 10–12 with the `file` store, `cache:clear` deletes scheduler locks.
3. **What does "unreliable" mean in your case?** Duplicate runs, stuck tasks, or something else? It decides which of the fixes above matters most.
4. **Why crunz?** Is moving off Laravel the actual plan? It changes whether the abstraction is worth its cost.
5. **Do you already have a queue or job abstraction?** It would become the `Queue` port mentioned above.

---

## Tests

```bash
php artisan test --compact     # all tests
composer test                  # Pint check + PHPStan (level 7) + tests
```

- **`tests/Feature/Locking/MutexContractTest.php`:** one contract suite, run against the in-memory double, `CacheLockMutex` on the `locks` store (SQLite) and on `locks_redis`. It also runs on MySQL with `LOCK_TEST_MYSQL_DATABASE=test php artisan test tests/Feature/Locking` (optional `LOCK_TEST_MYSQL_HOST`, `_PORT`, `_USER`, `_PASSWORD`), using a temporary table and a runtime cache store only. It covers takeover after expiry, owner-only refresh and release, `LockLost`, lease renewal (including a repeated refresh on MySQL), `synchronized()`, and argument validation. Laravel's locks read time through Carbon, so the cache entries move Carbon test time. The Redis cases use database 15 and are **skipped when Redis isn't reachable** (or when the connection isn't on database 15, so a misconfiguration can never flush real data).
- **`tests/Feature/Locking/Laravel/*`:** the adapter's own behaviour (the refresh throttle, a real refresh after more than a second, the conservative `expiresAt()`, refusing non-durable stores) and the provider's wiring (`LOCK_STORE`, the whitelist, the dedicated Redis connection).
- **`tests/Unit/Scheduling/*`:** framework-free unit tests:
  - value-object validation, and due-time and slot computation across timezones;
  - the runner: overlap, slot, manual vs scheduled runs, store down → `Failed`, release failure, unresolvable task, missing program, command exit codes.
- **`tests/Feature/Scheduling/Laravel/*`:** the adapter registers background events with the right cron and timezone, and `scheduler:run-task` returns the right exit codes and applies the slot lock only to scheduled runs.
- **`tests/Unit/ArchitectureTest.php`:** the core may not use `Illuminate`, and the value objects stay final and readonly.
