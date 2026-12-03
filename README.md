# Scheduler & Mutex: framework-independent scheduling on Laravel

**Scheduled tasks that never overlap, even when they run late or crash.** A take-home solution with two small contracts the application depends on instead of Laravel:

- **`Scheduler`** registers tasks with any engine (Laravel today, crunz maybe later). A task is a plain class (`Task::run(TaskContext)`) that runs under my runner's locks and can renew its lease while it works; it has no Laravel types.
- **`Mutex`** is a lock that **only its owner can release**, on a dedicated, durable store (database or Redis; anything else is refused at boot).

**How I read the brief, and my stance.** The brief asks for both interfaces plus a working Laravel implementation, and for "your own mutex" because Laravel's is unreliable. I read "own mutex" as my own *contract*, implemented on Laravel's atomic locks, not a new lock algorithm. Checking where Laravel is actually unreliable showed it's narrower than it sounds, so my stance is: **replace the mutex only when it's needed.** What Laravel lacks is lease renewal; release by owner matters second.

| Option | When | Cost |
|---|---|---|
| Laravel as it ships | Shared cache, tasks that finish well before their next run; queued jobs with `WithoutOverlapping` if `expireAfter` covers the slowest run | nothing |
| **My `Scheduler`, `TaskRunner` and `Task`** | Frequent or long tasks that must not overlap: a short lease renewed while running, released only by its owner, also for background tasks. The engine can change (crunz) | a new API; Laravel extras re-exposed by hand |

I also tried binding my `Mutex` into Laravel's own scheduler and dropped it: see decision D2.

**The problem, fairly stated.** Laravel's scheduler is fine for most apps: one server, or several with a shared cache, and tasks that finish well before their next run. `onOneServer()` works too. It breaks for **frequent tasks that must not overlap**, because `withoutOverlapping()` releases the lock *by key*: the scheduler never keeps the lock's owner (in the foreground it releases through a new lock object; in the background a separate `schedule:finish` process releases it). That leaves no right TTL. A short one lets a slow run outlive its lock, so the next run starts next to it (**the overlap is the real failure**), and then its late finish deletes the next run's lock (the cascade). A long one (the 24 h default) means one crash blocks the task for a day. My runner acquires and releases in the same process through an owner-checked handle, and long tasks renew their lease, so a short lease is safe.

The idea in one sentence: **Laravel only decides *when* a task is due; my runner decides *how* it runs**. It takes the locks, runs the task and releases the locks. That makes the locking correct, and it means switching to crunz changes only the "when" part, for features both engines support (the crunz adapter is designed, not built).

**Solution page:** LIVE_URL. A visual walk-through of the brief, the design, the trade-offs, and the proof: the same lock scenarios on Laravel's own classes and on my runner. See [Solution page](#solution-page).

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
11. [Solution page](#solution-page)

---

## Quick start

```bash
composer setup                 # install, .env, key, migrate, build assets
php artisan migrate            # creates Laravel's cache and cache_locks tables (included in setup)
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

`heartbeat` runs every 15 minutes and records each run in the `heartbeats` table (the solution page lists them). Run `php artisan scheduler:run-task heartbeat --scheduled` twice: the second run logs `Skipped: this scheduled slot was already claimed`. That's the one-server lock doing its job, with the second run standing in for a second host.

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
        $this->mailer->sendDaily($context->scheduledFor());   // the slot this run belongs to; null when run by hand
    }
}
```

`scheduledFor()` is the same on every host for a given slot, so it works as an idempotency key ("the report for 03:00").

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

Renewal is cooperative: nothing renews the lease while a single step runs, and there is no background process (see D6). Size `lockTtlSeconds` to the **longest gap between two `refreshLock()` calls**, not to the whole run (e.g. 60 s for batches of about 10 s), and above any step that can't be split. If a step stalls past the lease anyway, the next run can start, and the stalled run stops at its next refresh with `LockLost`. Calling `refreshLock()` often is cheap: one indexed update, and calls closer than 1 s apart are skipped.

**Commands can't renew.** A `CommandTarget` runs in a child process that has no `TaskContext`, so it gets the lease only: size `lockTtlSeconds` to the command's maximum runtime. That's Laravel's TTL dilemma again (with release by owner), so a command that is frequent and must not overlap is worth turning into a `Task`. (The runner could renew on the child's behalf while it's alive; see [Not built](#not-built-and-how-it-would-be).)

### Use the Mutex anywhere

```php
$mutex->synchronized("import:customer:{$id}", 120, fn (Lock $lock) => $importer->run($id));

// or by hand
if ($lock = $mutex->acquire('reports', 60)) {
    try { /* ... */ } finally { $lock->release(); }
}
```

### Queued work: a `Task` isn't a queue job

In Laravel, `Schedule::job()` and `Artisan::queue()` put scheduled work on a queue with retries, backoff, `failed_jobs` and Horizon. A `Task` has none of that: it runs synchronously in its own `scheduler:run-task` process. Queueing isn't part of the `Scheduler` contract because crunz has no queue: scheduling decides *when*, the queue decides *where, with retries*.

What works today is a task that only dispatches:

```php
final class QueueDailyReports implements Task
{
    public function __construct(private JobQueue $queue) {}     // your queue adapter, or Laravel's dispatch()

    public function run(TaskContext $context): void
    {
        $this->queue->push(new GenerateDailyReports($context->scheduledFor()));
    }
}

$scheduler->schedule('reports.queue', '0 3 * * *', new TaskTarget(QueueDailyReports::class),
    new ScheduleOptions(preventOverlap: false));   // the slot lock gives one dispatch per slot
```

The locks split. The scheduler guarantees **one dispatch per slot**; the **worker** guarantees that runs don't overlap, with Laravel's `WithoutOverlapping` job middleware, or my `Mutex` inside `handle()` when the job is long and needs renewal. Laravel works the same way: `Schedule::job()->withoutOverlapping()` only protects the dispatch, not the run. If most scheduled entries end up queued, see `QueuedTask` under [Not built](#not-built-and-how-it-would-be).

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
│ Application      routes/console.php · App\Tasks · any code needing a lock    │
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

- **Database** (`locks` store: Laravel's own `cache_locks` table, keys prefixed `lock:`; columns `key`, `owner`, `expiration` in whole seconds): acquiring is `insertOrIgnore()`; if the row exists, an `update()` scoped to "expired" takes over. Refresh is an `update()` scoped to key, owner and `expiration > now`; release deletes by key and owner. Expired rows are pruned by a lottery inside acquire (2 in 100). Tested on SQLite, PostgreSQL and MySQL.
- **Redis** (`locks_redis` store, the separate `locks` connection): `SET key owner EX ttl NX`, plus Laravel's Lua scripts for refresh and release that act only when the stored value is still the caller's owner token.

Three quirks come with Laravel's locks, all accepted:

- **Whole-second precision.** `expiresAt()` is computed on my side (PSR-20 clock), truncated to the second and taken before the store call, so it is never later than the expiry the store enforces.
- **Refreshes are throttled to one per second.** Laravel's database refresh counts *changed* rows, and MySQL doesn't count a row whose value didn't change, so a second refresh within the same second would report a lost lock and abort a healthy task. `CacheLock::refresh()` is therefore a no-op within one second of the previous successful refresh (or the acquire), unless the lease ends within that second: skipping there could hide a lock that was already taken over, so a real refresh runs, and a failed one is confirmed with an ownership check before `LockLost` is thrown. A TTL change requested inside the throttle window is dropped. The throttle always measures Carbon time (the clock Laravel's locks read), never a rebound `ClockInterface`.
- **Releasing your own expired lock may return `true`.** The database store deletes by owner without checking expiry. It still can't release a lock someone else took over, which is the property that matters.

Every store passes **the same contract test suite** (`tests/Feature/Locking/MutexContractTest.php`). The in-memory test double used by the unit tests passes it too.

---

## Decisions and alternatives

Each of these was a real choice. The alternatives are in the right-hand column.

| # | Decision | Chosen | Alternatives considered |
|---|---|---|---|
| D0 | Deployment assumption | Several hosts sharing one **durable** lock store | Single host (then `flock` is enough, but it breaks silently on scaling or rolling deploys); Redis required (infrastructure you may not have) |
| D1 | Scheduler shape | Definitions as data: one `schedule(id, cron, Target, options)` method | A fluent proxy mirroring Laravel (large surface every adapter must implement, copies Laravel's design); a custom engine (rewrites cron, timezones and DST, against the brief) |
| D2 | Where locking lives | In my `TaskRunner`, in the `run-task` process | Binding my mutex into Laravel's scheduler (it uses a bound `EventMutex`/`SchedulingMutex`, `Schedule.php:152-158`): **built, then dropped.** Keeping the handle per event gives release by owner, but only for foreground tasks (with `runInBackground()` the release happens in `schedule:finish`, which has no handle), and it can't renew a lease. Release by owner only stops the cascade; the overlap needs renewal. `onOneServer()` already works with a shared cache |
| D3 | Mutex API | `acquire(): ?Lock` with owner-checked `refresh()` / `release()`, plus `synchronized()` | Boolean `acquire(key)` / `release(key)` (anyone can release any key, which is Laravel's flaw); callback-only (no lease renewal) |
| D4 | Lock stores | Database (default) and Redis, both through Laravel's atomic locks | Native DB locks (`GET_LOCK`, advisory: hold a connection for the whole job, break with poolers, no SQLite); `flock` (one machine only) |
| D5 | What runs | `TaskTarget` (class of `Task`, resolved when due): the native unit, with renewal and `scheduledFor()`. `CommandTarget` (argv, no shell): the bridge for existing Artisan commands and binaries, so they don't need rewriting; lease only, no renewal | A command string (escaping and injection); closures (no stable identity, can't run in another process without serialization); a `Task` instance (would cross a process boundary and be built every minute) |
| D6 | TTL and renewal | TTL per task, sized to its maximum runtime; long tasks call `refreshLock()` | Automatic renewal with `pcntl` `SIGALRM` (needs the extension, delayed while waiting on a slow query or I/O); a supervisor process (more moving parts) |
| D7 | Overlap vs one server | Two locks, **both on by default** | Laravel's defaults (both off) fit one scheduler instance with infrequent tasks. I assume several hosts, where duplicates are almost always a bug, and the insurance costs one write per run |
| — | Naming | `Task`, not `Job` | "Job" means a queue job in Laravel. These tasks never touch a queue or the `jobs` table |
| — | Where the stores live | **One `CacheLockMutex` adapter over Laravel's atomic locks on a dedicated durable store (whitelisted):** `locks` (database) or `locks_redis`. The contracts stay framework-free; Laravel's locks were never the problem, the scheduler's use of them was. Accepted quirks: whole-second precision, a 1-second refresh throttle, and releasing your own expired lock returns `true` | My own query-builder and Redis stores (what this replaced: more code to own for the same guarantees); framework-free stores on plain PDO and phpredis (only pays off when leaving Laravel entirely; switching the scheduler to crunz keeps the Laravel app). The code depends on the `Mutex` port and the shared contract suite keeps any rewrite honest |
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
6. **`onOneServer()` itself is fine with a shared store.** It keys on the event and the minute the scheduler started (`CacheSchedulingMutex.php:45`). Every host's cron fires on its own clock, so with NTP they all compute the same key and the first one wins. Clock skew is harmless unless it reaches about a minute; the same applies to my slot key, which is why NTP is listed under assumptions. Its real failure modes are the store (points 4 and 5) and being off by default.

Laravel's defaults are reasonable for what they assume: one scheduler instance and infrequent tasks. The flaws matter once you opt into `withoutOverlapping()` or `onOneServer()`, and once "one instance" stops being true (rolling deploys, scaling, Laravel Cloud replicas).

---

## Assumptions

- **Several hosts may run the scheduler.** Every host reaches the same durable lock store. A design that is correct on several hosts is also correct on one.
- **Clocks are synced (NTP).** Lease expiry and slot keys depend on them.
- **The lock store is one of the two dedicated stores** (`locks` or `locks_redis`), never the general cache store, so `cache:clear` on the default store doesn't touch them. Neither does `cache:clear locks` (it empties that store's `cache` data table); `cache:clear locks --locks` empties `cache_locks`, including Laravel's own locks if the app's cache is the database, so only on purpose.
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

**`QueuedTask`, for when many scheduled entries are queued.** A marker interface plus a `TaskQueue` port. For a `QueuedTask`, the runner claims the slot and pushes `{taskId, slot}` instead of running it. One generic worker job then calls the same `TaskRunner`, which takes the run lock **in the worker**, so the task can renew it there. Only the id travels, because tasks are resolved by class. Open decisions: whether a worker that finds the run lock held releases the job back with a delay or drops it, and making sure a retry never needs the slot again (otherwise it would find the slot taken and silently skip). It isn't built because its shape should follow your existing queue adapter (question 5), not duplicate it.

**Renewal for commands.** The runner already waits on the child process in a `stream_select()` loop. With a timeout of about a third of the lease, it could refresh the run lock between waits, so the lease lives exactly as long as the child. Paired with a `maxRuntimeSeconds` option that kills the child, a hung command can't hold the lock forever (the objection in D6). It would give existing Artisan commands the main benefit without rewriting them as tasks. Not built, to keep the scope tight.

**`flock` store.** On a single server, a `FlockMutex` would be the simplest *and* most correct option. The kernel releases the lock when the process dies, so no TTL is needed. It wasn't built because it contradicts the multi-host assumption, and with several hosts it fails open.

---

## Trade-offs: would I do this in production?

I built what the brief asks for, and kept the contracts small. The abstraction still has real costs:

- **Every Laravel scheduler feature must be re-exposed by hand,** or it isn't available: `environments()`, `between()`, maintenance-mode behaviour, before/after hooks, ping URLs, emailing output, sub-minute tasks, queue dispatch. You end up with only what both engines can do.
- **The API is worse than needed.** It has to fit every engine, so it's less expressive than Laravel's fluent API. (Honestly, I like Laravel's better.)
- **Upgrades still break you,** just in the adapter instead of the app. The coupling has moved, not disappeared.
- **It costs the team.** Everyone knows `Schedule::command()->daily()`, nobody knows this API, and there's one more place to look when a task doesn't run.
- **The swap is free only within what both engines share.** Then it really is just a new adapter and a binding, with no change in the app. But the contract can only offer what both engines can do, and the moment you want something one of them does better, the adapter (and often the `Scheduler` contract) has to change.
- **The swap is already cheap without it.** Scheduling is isolated by convention: definitions in `routes/console.php`, the work in `app/Console/Commands` and `app/Jobs`. Moving to crunz means rewriting that one file of definitions; the commands and jobs stay.
- **`Task` earns its place through the lock, not the plain class.** An Artisan command is already a class with injected dependencies, testable, and run in its own process with `runInBackground()`, like these tasks. (Jobs via `Schedule::job(SendDailyReport::class)` and invokable classes via `Schedule::call(SendDailyReport::class)->name('reports.daily')` are resolved when due too; invokable classes run inside `schedule:run` and need `name()` before `withoutOverlapping()`.) What `Task` adds is the lock it runs under (`TaskContext::refreshLock()`, release by owner) and independence from Laravel itself. For a Laravel → crunz switch alone, commands would do: crunz can run `php artisan reports:daily` too.
- **The switch rarely happens,** and the cost of the abstraction is paid every day until it does.

An adapter pays off when a swap is likely, several implementations exist, or a library leaks into many places. Otherwise it's cost paid now for a maybe-later. For the scheduler, none of the three holds yet: the swap is a maybe, there's one implementation, and scheduling already lives in one file.

**The `Mutex`: when it's needed.** Laravel's scheduler lock is fine for most apps. What it adds is renewal, for frequent or long tasks that must not overlap; release by owner keeps that safe. It's useful beyond the scheduler too. That's the consistent bottom line: the scheduling abstraction is the weak part; the lock (the `Mutex`, renewal, release by owner) is what's worth having.

**My recommendation, unless the move to crunz (or off Laravel) is real:** use Laravel's scheduler directly in `routes/console.php`, keep task logic in plain classes, and use my `Mutex` with renewal inside the tasks that must not overlap (or run those through my runner). You keep every Laravel feature, queues included, and still fix the unreliable lock. The `Scheduler` abstraction pays off when several modules register their own tasks, when tasks are defined at runtime (from the database, per tenant), or when the engine really is going to change.

---

## Questions for you

1. **Infrastructure:** how many hosts or containers run the scheduler (one, several, Laravel Cloud, Kubernetes)? Do you have Redis, and is it persistent and separate from the cache?
2. **Which Laravel version and cache store do you use?** On 10–12 with the `file` store, `cache:clear` deletes scheduler locks.
3. **What does "unreliable" mean in your case?** Duplicate runs, stuck tasks, or something else? It decides which of the fixes above matters most.
4. **Why crunz?** What's driving it, and how many schedule entries would a switch touch? Is moving off Laravel the actual plan? It decides whether the abstraction is worth its cost.
5. **Do you already have a queue or job abstraction?** It would become the `Queue` port mentioned above.

---

## Tests

```bash
php artisan test --compact     # all tests
composer test                  # Pint check + PHPStan (level 7) + tests
```

- **`tests/Feature/Locking/MutexContractTest.php`:** one contract suite, run against the in-memory double, `CacheLockMutex` on the `locks` store (SQLite) and on `locks_redis`. It also runs on PostgreSQL with `LOCK_TEST_PGSQL_DATABASE=test php artisan test tests/Feature/Locking` (CI does this, with `postgres` and `redis` services, so the Redis cases run there too) and on MySQL with `LOCK_TEST_MYSQL_DATABASE=test` (optional `_HOST`, `_PORT`, `_USER`, `_PASSWORD` for both), using a temporary table and a runtime cache store only. It covers takeover after expiry, owner-only refresh and release, `LockLost`, lease renewal (including a repeated refresh on MySQL), `synchronized()`, and argument validation. Laravel's locks read time through Carbon, so the cache entries move Carbon test time. The Redis cases use database 15 and are **skipped when Redis isn't reachable** (or when the connection isn't on database 15, so a misconfiguration can never flush real data).
- **`tests/Feature/Locking/Laravel/*`:** the adapter's own behaviour (the refresh throttle, a real refresh after more than a second, the conservative `expiresAt()`, refusing non-durable stores) and the provider's wiring (`LOCK_STORE`, the whitelist, the dedicated Redis connection).
- **`tests/Unit/Scheduling/*`:** framework-free unit tests:
  - value-object validation, and due-time and slot computation across timezones;
  - the runner: overlap, slot, manual vs scheduled runs, store down → `Failed`, release failure, unresolvable task, missing program, command exit codes.
- **`tests/Feature/Scheduling/Laravel/*`:** the adapter registers background events with the right cron and timezone, and `scheduler:run-task` returns the right exit codes and applies the slot lock only to scheduled runs.
- **`tests/Unit/ArchitectureTest.php`:** the core may not use `Illuminate`, and the value objects stay final and readonly.
- **`tests/Feature/LaravelComparisonTest.php`:** the solution page's claims, against Laravel's own classes on the real lock store. A run outlives its lease: Laravel's `CacheEventMutex` deletes the next run's lock and lets a third run in; my `Mutex` keeps it. Crashed task: Laravel stays blocked on the 24 h lease; my runner recovers after one short lease. `onOneServer()`: once with a shared store, on every host with a per-host store. Carbon time instead of sleeping.

---

## Solution page

The page at `/` (`SolutionPageController`, `resources/views/solution.blade.php`) explains the brief, the design and the trade-offs, and shows the proof as traces recorded from real runs. The traces are asserted by `tests/Feature/LaravelComparisonTest.php`, `TaskRunnerTest` and `LockingServiceProviderTest`, so the page can't drift from the code without a test failing.

The one live element is the heartbeat feed: the `heartbeat` task (every 15 minutes, through `Scheduler`) writes a row per real run, and the page lists the last ones. It proves the scheduler runs where the app is deployed.

Hosting (Laravel Cloud): Flex compute with scale-to-zero and Serverless Postgres. The environment sleeps between visits and wakes for scheduled tasks, which is why nothing is scheduled more often than every 15 minutes.

Run it locally: `composer setup`, then `composer dev` (or any PHP server) and open `/`. Postgres: set `DB_CONNECTION=pgsql` and the `DB_*` values in `.env`; the lock store stays `LOCK_STORE=locks`.
