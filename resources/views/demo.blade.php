<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="csrf-token" content="{{ csrf_token() }}">
    <title>Scheduler &amp; Mutex: scheduled tasks that never overlap</title>
    <meta name="description" content="Framework-independent scheduled tasks for Laravel, with a mutex only its owner can release. Live demo on real locks.">
    @vite(['resources/css/demo.css', 'resources/js/demo.js'])
</head>
<body>
<!-- ============ HERO ============ -->

<section class="hero">
  <div class="wrap">
    <div>
      <span class="pill live">Live demo on Laravel Cloud</span>
      <h1 style="margin-top:16px">Scheduled tasks that <em>never overlap</em>, even when they run late or crash.</h1>
      <p>Write scheduled work as plain PHP classes. Lock it with a mutex only its owner can release. Laravel still decides <b style="color:#fff">when</b>; we decide <b style="color:#fff">how</b>.</p>
      <a class="btn go" href="#try">Try it live ↓</a>
      <a class="btn ghost" href="{{ $repoUrl }}">Source on GitHub</a>
      <a class="btn ghost" href="{{ $repoUrl }}#readme">README</a>
    </div>
    <div>
      <!-- Laravel: A outlives its lease, B takes it, A's finish deletes B's lock, C joins -->
      <div class="hero-tl">
        <h6><span style="color:#fca5a5">Laravel scheduler</span><span style="color:#64748b">withoutOverlapping(5)</span></h6>
        <div class="tl">
          <div class="row"><span class="lbl">A</span><div class="track"><div class="bar" style="left:0;width:68%;background:var(--a)"></div><div class="lockline" style="left:0;width:40%;background:#93c5fd"></div></div></div>
          <div class="row"><span class="lbl">B</span><div class="track"><div class="bar" style="left:44%;width:56%;background:var(--b)"></div><div class="lockline" style="left:44%;width:24%;background:#fcd34d"></div></div></div>
          <div class="row"><span class="lbl">C</span><div class="track"><div class="bar" style="left:76%;width:24%;background:var(--c)"></div></div></div>
        </div>
        <div class="cap" style="color:#fca5a5">✗ A finishes late and deletes B's lock → C runs next to B</div>
      </div>
      <!-- Ours -->
      <div class="hero-tl">
        <h6><span style="color:#6ee7b7">Our runner</span><span style="color:#64748b">lockTtlSeconds: 300 + refresh</span></h6>
        <div class="tl">
          <div class="row"><span class="lbl">A</span><div class="track"><div class="bar" style="left:0;width:68%;background:var(--a)"></div><div class="lockline" style="left:0;width:68%;background:#6ee7b7"></div></div></div>
          <div class="row"><span class="lbl">B</span><div class="track"><div class="bar" style="left:44%;width:3%;background:#475569"></div><span style="position:absolute;left:48%;top:0;font-size:10.5px;color:#94a3b8">skipped (A still holds it)</span></div></div>
          <div class="row"><span class="lbl">C</span><div class="track"><div class="bar" style="left:76%;width:24%;background:var(--c)"></div><div class="lockline" style="left:76%;width:24%;background:#6ee7b7"></div></div></div>
        </div>
        <div class="cap" style="color:#6ee7b7">✓ A renews its lease while it runs → never two at once</div>
      </div>
    </div>
  </div>
</section>

<!-- ============ PROBLEM ============ -->
<section>
  <div class="wrap">
    <div class="eyebrow">1 · The problem</div>
    <h2>Laravel's scheduler is fine, until a frequent task must not overlap</h2>
    <p class="lead">The brief: interfaces for a scheduler and a mutex, so the engine can be swapped (Laravel → crunz), and a replacement for Laravel's unreliable mutex. First, a fair look at where Laravel is actually unreliable.</p>

    <div class="fair">
      <span class="big">👍</span>
      <div><b>For most apps, Laravel's scheduler just works.</b> One server, or several with a shared cache; tasks that finish well before their next run. <code>onOneServer()</code> works too: every server computes the same minute key and the first one wins.</div>
    </div>

    <div class="callout positive" style="margin-top:14px">
      <div class="ic">🧹</div>
      <div>
        <h4>Locks survive <code>cache:clear</code>, in Laravel too</h4>
        <p>A fresh Laravel app keeps locks apart from cached data: the <code>cache_locks</code> table, a separate Redis database for locks, a separate <code>lock_path</code> for the file store. <code>php artisan cache:clear</code> flushes only the data, so a deploy that clears the cache doesn't release running tasks. Only older or shared setups lose them (memcached, cache and locks in one Redis database, the file store's old config from Laravel 8–12).</p>
<pre class="small">php artisan cache:clear            <span class="cm"># cached data only: locks stay</span>
php artisan cache:clear --locks    <span class="cm"># the locks: only on purpose</span></pre>
      </div>
    </div>

    <div class="callout positive" style="margin-top:14px">
      <div class="ic">📬</div>
      <div>
        <h4>Most scheduled work just dispatches a queued job, and there Laravel already does better</h4>
        <p>With <code>Schedule::job(…)</code> the scheduler's lock only guards the dispatch. Overlap is handled on the job by the <code>WithoutOverlapping</code> middleware, which takes the lock <b>in the worker</b> and releases it through the same lock object, checking the owner. So a late finish can't delete the next run's lock, unlike the scheduler's <code>withoutOverlapping()</code>.</p>
<pre class="small">Schedule::job(new GenerateReport)->everyFiveMinutes();

class GenerateReport implements ShouldQueue, ShouldBeUniqueUntilProcessing
{
    public function middleware(): array
    {
        return [(new WithoutOverlapping)->expireAfter(600)];   <span class="cm">// owner-checked release</span>
    }
}</pre>
        <p style="margin-top:10px"><b>What's still missing:</b> the lock can't be renewed. The default <code>expireAfter</code> is 0 (no expiry on Redis, 24 h on the database), so a killed worker blocks the job. A short one lets a slow job overlap, though only once. <code>ShouldBeUnique</code> still releases with <code>forceRelease()</code> by key, from the worker. The queue's own <code>retry_after</code> hands a job that runs too long to a second worker. That's where our renewable <code>Mutex</code> inside <code>handle()</code> fits.</p>
      </div>
    </div>

    <div class="dilemma">
      <div class="short">
        <span class="tag l">TTL too short</span>
        <h3>A slow run outlives its lock</h3>
        <div class="tl" style="margin-top:12px">
          <div class="row"><span class="lbl" style="color:var(--a)">A</span><div class="track"><div class="bar" style="left:0;width:70%;background:var(--a)"></div><div class="lockline" style="left:0;width:40%;background:#93c5fd"></div></div></div>
          <div class="row"><span class="lbl" style="color:var(--b)">B</span><div class="track"><div class="bar" style="left:42%;width:58%;background:var(--b)"></div></div></div>
        </div>
        <div class="axis"><span>lock expires</span><span>A still running</span></div>
        <p style="margin-top:8px">Every 5 min, usually takes 2, sometimes 7. The lock expires, B starts next to A, and A's finish deletes B's lock (Laravel releases by key, not by owner).</p>
      </div>
      <div>
        <span class="tag l">TTL too long (default: 24 h)</span>
        <h3>One crash blocks the task for a day</h3>
        <div class="tl" style="margin-top:12px">
          <div class="row"><span class="lbl">💥</span><div class="track"><div class="bar" style="left:0;width:5%;background:var(--a)"></div><div class="bar" style="left:5%;width:95%;background:repeating-linear-gradient(45deg,#fecaca 0 6px,#fee2e2 6px 12px)"></div></div></div>
        </div>
        <div class="axis"><span>crash</span><span>288 runs of an every-5-min task skipped</span><span>+24 h</span></div>
        <p style="margin-top:8px">OOM, a killed container, a deploy: nothing releases the lock, so it waits for the TTL. The docs suggest <code>schedule:clear-cache</code> by hand.</p>
      </div>
      <div class="knob">
        <div class="slider"><span style="left:22%"></span><span style="left:76%"></span></div>
        <div class="sliderlbl"><span>◀ short TTL: overlaps</span><span><b style="color:var(--ink)">no TTL is right for a frequent, variable task</b></span><span>long TTL: stuck after a crash ▶</span></div>
        <div class="escape"><span class="tag o">Ours</span> short TTL <b>+</b> renewed while running <b>+</b> released only by its owner. The dilemma disappears.</div>
      </div>
    </div>

    <div class="g2s">
      <div class="mini"><span class="ic">🧩</span><div><h4>Tasks are written in Laravel's terms</h4><p>Closures, Artisan commands and fluent options in <code>routes/console.php</code>. Swapping the engine means rewriting every task.</p></div></div>
      <div class="mini"><span class="ic">🔇</span><div><h4>A local cache store fails silently</h4><p>With <code>file</code> or <code>array</code> on several containers, each has its own locks: no error, the task just runs everywhere.</p></div></div>
    </div>
  </div>
</section>

<!-- ============ WHAT WE BUILT ============ -->
<section style="background:#fff">
  <div class="wrap">
    <div class="eyebrow">2 · What we built</div>
    <h2>Laravel decides <span style="color:var(--lara)">when</span>. We decide <span style="color:var(--ours)">how</span>.</h2>
    <p class="lead">Two small contracts and one runner. Every task runs in its own process, under two locks, in a shared database.</p>

    <div class="arch">
      <div class="lane l">
        <h4>Laravel · the "when"</h4>
        <div class="chip"><b>cron</b> every minute<small>* * * * * schedule:run</small></div>
        <div class="chip"><b>Schedule</b><small>which tasks are due now?</small></div>
        <div class="chip"><b>spawns</b><small>scheduler:run-task reports.daily</small></div>
      </div>
      <div class="arrow">➜<small>task id</small></div>
      <div class="lane o">
        <h4>Ours · the "how" (framework-free)</h4>
        <div class="chip step"><span class="n">1</span><div><b>Slot lock</b><small>has this minute already run on any server?</small></div></div>
        <div class="chip step"><span class="n">2</span><div><b>Run lock</b><small>is the previous run still going?</small></div></div>
        <div class="chip step"><span class="n">3</span><div><b>Task::run()</b><small>your plain PHP class</small></div></div>
        <div class="chip step"><span class="n">4</span><div><b>Release + log</b><small>Succeeded · Failed · Skipped</small></div></div>
      </div>
      <div class="arrow">⇄<small>Mutex</small></div>
      <div class="lane d">
        <h4>Shared lock store</h4>
        <div class="chip"><b>{{ $lockStoreLabel }}</b><small>Laravel's cache_locks table</small></div>
        <div class="row-db" style="margin-top:6px"><div class="hd">key · owner · expiration</div>task:reports.daily · 9f3c… · 03:10<br>task:reports.daily:slot:0300 · 1ab2… · 04:00</div>
        <div class="chip" style="margin-top:10px">or Redis<small>anything else is refused at boot</small></div>
      </div>
    </div>
    <div class="swap">Swap the engine? <span class="chip" style="background:var(--lara-bg)">Laravel</span> ⇄ <span class="chip" style="background:#f1f5f9">crunz</span> only the red box changes. Tasks, runner and locks stay.</div>
  </div>
</section>

<!-- ============ SCHEDULER ============ -->
<section>
  <div class="wrap">
    <div class="eyebrow">3 · Scheduler</div>
    <h2>Tasks as plain classes, not framework glue</h2>
    <p class="lead">The main value isn't the scheduling call. It's the <b>task</b>: one class, one method, dependencies injected, no Laravel types.</p>
    <div class="g2">
      <div class="cmpcol">
        <h4><span class="tag l">Laravel</span> work and framework mixed</h4>
<pre>// routes/console.php
Schedule::call(function () {
    <span class="hlr">app(ReportMailer::class)</span>->sendDaily();
})
    ->dailyAt('03:00')
    <span class="hlr">->withoutOverlapping()</span>   <span style="color:#94a3b8">// 24 h lock</span>
    <span class="hlr">->onOneServer()</span>;          <span style="color:#94a3b8">// any cache store</span></pre>
      </div>
      <div class="cmpcol">
        <h4><span class="tag o">Ours</span> a class you can test and run anywhere</h4>
<pre>final class SendDailyReport <span class="hl">implements Task</span>
{
    public function __construct(private ReportMailer $mailer) {}

    public function run(<span class="hl">TaskContext $context</span>): void
    {
        $this->mailer->sendDaily();
    }
}

$scheduler->schedule('reports.daily', '0 3 * * *',
    new TaskTarget(SendDailyReport::class));</pre>
      </div>
    </div>
    <div class="bul">
      <span><b>✓</b> both locks on by default</span>
      <span><b>✓</b> constructor injection</span>
      <span><b>✓</b> unit-testable without Laravel</span>
      <span><b>✓</b> <code>scheduler:run-task reports.daily</code> by hand, same locks</span>
      <span><b>✓</b> every outcome logged</span>
      <span style="border-color:#fde68a;background:#fffbeb">⚠ no queued tasks yet</span>
    </div>
    <h3 class="subhead">How you use it</h3>
    <div class="codetabs" data-tabs>
      <div class="tabbar">
        <button class="on" data-tab="register">Register</button>
        <button data-tab="task">Write a task</button>
        <button data-tab="long">Long task</button>
        <button data-tab="command">Command target</button>
        <button data-tab="run">Run &amp; inspect</button>
      </div>
      <div class="tabpane" data-pane="register">
        <p class="panehint"><code>routes/console.php</code>: one call per task. The id is stable and appears in lock names and logs; the cron is validated right here.</p>
<pre><span class="cm">// routes/console.php</span>
$scheduler = app(Scheduler::class);

$scheduler->schedule(
    id: 'reports.daily',
    cron: '0 3 * * *',
    target: new TaskTarget(SendDailyReport::class),
    options: new ScheduleOptions(
        lockTtlSeconds: 600,                          <span class="cm">// size to the longest run</span>
        timezone: new DateTimeZone('Europe/Prague'),
    ),
);

<span class="cm">// defaults: preventOverlap: true, onOneServer: true, lockTtlSeconds: 3600</span></pre>
      </div>
      <div class="tabpane" data-pane="task" hidden>
        <p class="panehint"><code>App\Scheduling\Task</code>: one method. The class is resolved from the container only when it's due, so constructor injection just works.</p>
<pre>use App\Scheduling\Task;
use App\Scheduling\TaskContext;

final class SendDailyReport implements Task
{
    public function __construct(private ReportMailer $mailer) {}

    public function run(TaskContext $context): void
    {
        $this->mailer->sendDaily();      <span class="cm">// throw to fail: logged as Failed, exit code 1</span>
    }
}

<span class="cm">// unit test: no scheduler, no Laravel</span>
(new SendDailyReport($fakeMailer))->run(TaskContext::withoutLock('reports.daily'));</pre>
      </div>
      <div class="tabpane" data-pane="long" hidden>
        <p class="panehint">Keep the TTL short and renew it while working. If the lease was lost (the process stalled past it and another run took over), <code>refreshLock()</code> throws <code>LockLost</code>: stop.</p>
<pre>public function run(TaskContext $context): void
{
    foreach ($this->feed->batches() as $batch) {
        $this->import($batch);
        $context->refreshLock();         <span class="cm">// extends the run lock by lockTtlSeconds</span>
    }                                    <span class="cm">// throws LockLost if someone else holds it now</span>
}</pre>
      </div>
      <div class="tabpane" data-pane="command" hidden>
        <p class="panehint">Existing Artisan commands or binaries, as an argv list: no shell, so no quoting or injection issues. Output is forwarded; a non-zero exit is a failure.</p>
<pre>$scheduler->schedule(
    id: 'backup.nightly',
    cron: '30 2 * * *',
    target: new CommandTarget([PHP_BINARY, 'artisan', 'backup:run']),
);</pre>
      </div>
      <div class="tabpane" data-pane="run" hidden>
        <p class="panehint">Laravel still drives the clock: one crontab line per host. Every task runs as its own process through our runner.</p>
<pre><span class="cm"># crontab, on every host</span>
* * * * * cd /app &amp;&amp; php artisan schedule:run

php artisan schedule:list                          <span class="cm"># what is registered, next due</span>
php artisan scheduler:run-task reports.daily        <span class="cm"># run now by hand: run lock applies</span>
php artisan scheduler:run-task reports.daily --scheduled   <span class="cm"># what cron runs: + slot lock</span>

<span class="cm"># log lines: Succeeded · Failed: … · Skipped: the previous run is still in progress</span></pre>
      </div>
    </div>
  </div>
</section>

<!-- ============ MUTEX ============ -->
<section style="background:#fff">
  <div class="wrap">
    <div class="eyebrow">4 · Mutex</div>
    <h2>Why Laravel unlocks by key, and why we don't</h2>
    <p class="lead"><code>Cache::lock()</code> itself is solid. The problem is <b>who releases</b>. In Laravel's scheduler, it isn't the process that took the lock.</p>

    <div class="who">
      <div class="card" style="border-color:#fecaca">
        <h4 style="color:var(--lara);margin-bottom:10px">Laravel scheduler</h4>
        <div class="proc"><span class="pbox">schedule:run</span> → <span class="key">🔒 acquire · owner forgotten</span></div>
        <div class="proc"><span class="pbox">task process</span> runs in the background</div>
        <div class="proc"><span class="pbox">schedule:finish</span> → <span class="key" style="border-color:var(--lara);color:var(--lara)">🔓 forceRelease(key)</span></div>
        <p style="font-size:13px;color:var(--ink2);margin-top:8px">The releasing process never held the lock, so all it can do is delete <i>whatever</i> sits under the key. If it never runs (crash), only the TTL frees it, so the TTL is 24 h.</p>
      </div>
      <div class="card" style="border-color:#a7f3d0">
        <h4 style="color:#047857;margin-bottom:10px">Our runner</h4>
        <div class="proc"><span class="pbox">scheduler:run-task</span> → <span class="key" style="border-color:var(--ours)">🔒 acquire → Lock handle (owner 9f3c…)</span></div>
        <div class="proc"><span class="pbox">same process</span> runs the task, <code>refreshLock()</code> renews</div>
        <div class="proc"><span class="pbox">same process</span> → <span class="key" style="border-color:var(--ours);color:#047857">🔓 $lock->release() · only if still mine</span></div>
        <p style="font-size:13px;color:var(--ink2);margin-top:8px">One process acquires and releases, so ownership is possible. A short TTL is now safe: a crash costs minutes, not a day.</p>
      </div>
    </div>

    <div class="tbl4">
      <div class="flip"><div class="top"><b>Laravel</b>releases by key</div><div class="why">makes sense: releaser isn't the owner</div><div class="bot"><b>Ours</b>releases through the owner's handle</div></div>
      <div class="flip"><div class="top"><b>Laravel</b>24 h default TTL</div><div class="why">makes sense: crash can't unlock</div><div class="bot"><b>Ours</b>TTL sized to task, renewed while running</div></div>
      <div class="flip"><div class="top"><b>Laravel</b>any cache store</div><div class="why">makes sense: zero config</div><div class="bot"><b>Ours</b>a dedicated database or Redis store; boot fails otherwise</div></div>
      <div class="flip"><div class="top"><b>Laravel</b>overlap &amp; one-server off</div><div class="why">makes sense: one server</div><div class="bot"><b>Ours</b>both on by default</div></div>
    </div>
    <h3 class="subhead">How you use it</h3>
    <div class="g2">
      <div class="cmpcol">
        <h4><span class="tag o">Contract</span> <code>App\Locking\Mutex</code> + <code>Lock</code></h4>
<pre>interface Mutex
{
    <span class="cm">// null = someone else holds it (not an error)</span>
    public function acquire(string $name, int $ttlSeconds): ?Lock;

    <span class="cm">// acquire, run, always release; throws LockNotAcquired</span>
    public function synchronized(string $name, int $ttlSeconds, callable $callback): mixed;
}

interface Lock                                <span class="cm">// + name(), expiresAt()</span>
{
    public function owner(): string;          <span class="cm">// random token per acquire</span>
    public function refresh(?int $ttlSeconds = null): void;   <span class="cm">// LockLost</span>
    public function release(): bool;          <span class="cm">// never removes another owner's lock</span>
}</pre>
      </div>
      <div class="cmpcol">
        <h4><span class="tag o">Anywhere</span> not only in the scheduler</h4>
<pre><span class="cm">// the short way</span>
$mutex->synchronized("import:customer:{$id}", 120,
    fn (Lock $lock) => $importer->run($id));

<span class="cm">// by hand</span>
if ($lock = $mutex->acquire('reports', 60)) {
    try {
        foreach ($chunks as $chunk) {
            $this->process($chunk);
            $lock->refresh();
        }
    } finally {
        $lock->release();
    }
}</pre>
      </div>
    </div>
    <div style="margin-top:20px">
      <div class="cmpcol">
        <h4><span class="tag o">Config</span> one dedicated store, shared by every host</h4>
<pre><span class="cm"># .env</span>
LOCK_STORE=locks          <span class="cm"># database: Laravel's cache_locks table</span>
<span class="cm"># LOCK_STORE=locks_redis  # Redis: its own connection and DB</span>
<span class="cm"># no table of our own: rows are written by Laravel's DatabaseLock</span>

<span class="cm"># anything else fails at boot, e.g. LOCK_STORE=file:</span>
<span class="er">Unsupported lock store [file]: Lock store must use
the database or redis cache driver; [Illuminate\Cache\FileStore] given.</span></pre>
      </div>
    </div>
  </div>
</section>

<!-- ============ IN THE CODE ============ -->
<section>
  <div class="wrap">
    <div class="eyebrow">5 · In the code</div>
    <h2>Small core, thin adapters</h2>
    <p class="lead">The core has no Laravel imports (an architecture test enforces it). Laravel appears only in the adapters, so a crunz adapter replaces one folder.</p>
    <div class="filemap">
      <div class="fm core">
        <h4>Core · framework-free <span>app/Scheduling · app/Locking</span></h4>
        <ul>
          <li><code>Scheduler</code><small>schedule(id, cron, Target, options): the only scheduling call</small></li>
          <li><code>Task</code> · <code>TaskContext</code><small>your work · lease renewal for long tasks</small></li>
          <li><code>TaskTarget</code> · <code>CommandTarget</code><small>a Task class, or an argv command</small></li>
          <li><code>ScheduleOptions</code><small>preventOverlap, onOneServer, lockTtlSeconds, timezone</small></li>
          <li><code>TaskRunner</code><small>slot lock → run lock → run → release → Succeeded / Failed / Skipped</small></li>
          <li><code>Mutex</code> · <code>Lock</code><small>owner-checked lock with a lease; one contract test suite for every store</small></li>
        </ul>
      </div>
      <div class="fm lara">
        <h4>Laravel adapters <span>…/Laravel</span></h4>
        <ul>
          <li><code>LaravelScheduler</code><small>registers each task as <code>scheduler:run-task {id} --scheduled</code>, in the background</small></li>
          <li><code>RunTaskCommand</code><small>the process that runs one task through <code>TaskRunner</code></small></li>
          <li><code>CacheLockMutex</code> · <code>CacheLock</code><small>Laravel's atomic cache locks, owner kept in the handle</small></li>
          <li><code>LockingServiceProvider</code><small>LOCK_STORE → Mutex; refuses non-durable stores</small></li>
        </ul>
      </div>
      <div class="fm demo">
        <h4>This demo <span>app/Demo</span></h4>
        <ul>
          <li><code>LockLab</code> · <code>Race</code><small>the live widgets above and below, on real locks</small></li>
          <li><code>PrefixedMutex</code><small>a lock namespace per click, so visitors never collide</small></li>
          <li><code>Heartbeat</code><small>the real scheduled task, every 15 min</small></li>
        </ul>
      </div>
    </div>
    <div class="bul">
      <span><b>✓</b> Pint + PHPStan level 7</span>
      <span><b>✓</b> one Mutex contract suite: in-memory, SQLite, Postgres, MySQL, Redis</span>
      <span><b>✓</b> Postgres in CI</span>
      <span><b>✓</b> architecture test: core without <code>Illuminate</code></span>
    </div>
  </div>
</section>

<!-- ============ LOCK LAB ============ -->
<section id="try">
  <div class="wrap" data-lab data-url="{{ route('demo.lab', ['scenario' => '__s__']) }}">
    <div class="eyebrow">6 · Try it</div>
    <h2>Lock lab <span class="pill live" style="vertical-align:middle">real {{ $lockStoreLabel }}</span></h2>
    <p class="lead">The same steps run against Laravel's scheduler mutex (<code>CacheEventMutex</code>, the class behind <code>withoutOverlapping()</code>) and against ours, on the same lock table. Every outcome is the return value of a real lock call; every row is read back from the table.</p>

    <div class="toggle" data-lab-scenarios>
      <span class="on" data-scenario="stolen">The stolen lock</span>
      <span data-scenario="crashed">The crashed task</span>
    </div>
    <p class="labnote" data-lab-intro="stolen">A's lease runs out while it is still working; B takes over; then A finishes and releases. Lease {{ $leaseSeconds }} s on both sides (Laravel's minimum is one minute, shortened so you don't wait; same code path).</p>
    <p class="labnote" data-lab-intro="crashed" hidden>A crashes while holding the lock (OOM, a killed container, a deploy). Laravel keeps its default 24 h lease; ours uses a {{ $leaseSeconds }} s lease that a running task would keep renewing.</p>

    <div class="stepper" data-lab-stepper></div>

    <div class="lab">
      <div class="labcol l">
        <h4 style="color:var(--lara)">Laravel scheduler mutex</h4>
        <div class="lablog" data-lab-log="laravel"><div class="empty">Press <b>Run the scenario</b>.</div></div>
        <div class="row-db" data-lab-row="laravel"><div class="hd">lock row</div>—</div>
        <div class="verdict" data-lab-verdict="laravel" hidden></div>
      </div>
      <div class="labcol o">
        <h4 style="color:#047857">Our Mutex</h4>
        <div class="lablog" data-lab-log="ours"><div class="empty">Press <b>Run the scenario</b>.</div></div>
        <div class="row-db" data-lab-row="ours"><div class="hd">lock row</div>—</div>
        <div class="verdict" data-lab-verdict="ours" hidden></div>
      </div>
    </div>
    <div class="controls">
      <button class="btn go" data-lab-run>Run the scenario</button>
      <button class="btn dark" data-lab-next disabled>Next step ▸</button>
      <span class="status" data-lab-status></span>
    </div>
  </div>
</section>

<!-- ============ RACE ============ -->
<section style="background:#fff">
  <div class="wrap" data-race data-url="{{ route('demo.race') }}">
    <div class="eyebrow">7 · Try it</div>
    <h2>Two servers, one minute <span class="pill live" style="vertical-align:middle">live</span></h2>
    <p class="lead">Laravel's <code>onOneServer()</code> handles this too, <b>if every server shares the cache</b>. The difference shows when they don't. Press the button: real processes, <b>host A</b> and <b>host B</b>, fire the same minute.</p>

    <div class="controls">
      <div class="toggle" data-race-modes>
        <span class="on" data-mode="per-server">Store per server</span>
        <span data-mode="shared">Shared store ({{ $lockStoreLabel }})</span>
      </div>
      <button class="btn go" data-race-run>Trigger this minute</button>
      <span class="status" data-race-status></span>
    </div>

    <div class="racepair">
      <div>
        <h4 style="color:var(--lara)">Laravel <code>onOneServer()</code> <small class="storelbl" data-race-store="laravel"></small></h4>
        <div class="race2" data-race-hosts="laravel">
          <div class="host idle"><h5>host A</h5><div class="line">waiting for the minute…</div></div>
          <div class="host idle"><h5>host B</h5><div class="line">waiting for the minute…</div></div>
        </div>
        <div class="store" data-race-verdict="laravel" hidden></div>
      </div>
      <div>
        <h4 style="color:#047857">Our runner <small class="storelbl" data-race-store="ours"></small></h4>
        <div class="race2" data-race-hosts="ours">
          <div class="host idle"><h5>host A</h5><div class="line">waiting for the minute…</div></div>
          <div class="host idle"><h5>host B</h5><div class="line">waiting for the minute…</div></div>
        </div>
        <div class="store" data-race-verdict="ours" hidden></div>
      </div>
    </div>
    <p class="fine"><b>Store per server</b> gives Laravel the <code>array</code> cache, which lives inside each process, just like a <code>file</code> cache on separate containers. Our side is asked to boot with the <code>file</code> store. These are processes, not machines; with a shared store the lock lives in the database, so servers race exactly the same way.</p>

    <div class="feed">
      <h5><span class="pill live">real</span> Meanwhile on Laravel Cloud: the scheduler's own heartbeat task, every 15 minutes</h5>
      <div class="ticks">
        @foreach ($heartbeats as $beat)
          <div class="tick" title="{{ $beat->host }} · {{ $beat->result }}"><i></i>{{ \Illuminate\Support\Carbon::parse($beat->slot, 'UTC')->setTimezone(config('app.timezone'))->format('H:i') }}</div>
        @endforeach
        <div class="tick"><i style="background:#e2e8f0"></i>{{ $nextHeartbeat->format('H:i') }} next</div>
      </div>
      @if ($heartbeats->isEmpty())
        <p class="fine" style="margin-top:8px">No runs recorded yet. The first one is due at {{ $nextHeartbeat->format('H:i') }} ({{ config('app.timezone') }}).</p>
      @else
        <p class="fine" style="margin-top:8px">Each tick is one real <code>scheduler:run-task demo.heartbeat --scheduled</code>, triggered by Laravel Cloud's scheduler, which wakes this sleeping app for it. Times in {{ config('app.timezone') }}.</p>
      @endif
    </div>
  </div>
</section>

<!-- ============ RUN TWICE ============ -->
<section>
  <div class="wrap" data-slow data-start-url="{{ route('demo.slow.start') }}" data-show-url="{{ route('demo.slow.show', ['runId' => '__id__']) }}" data-lease="3" data-seconds="{{ $slowSeconds }}">
    <div class="eyebrow">8 · Try it</div>
    <h2>Run it twice <span class="pill live" style="vertical-align:middle">live</span></h2>
    <p class="lead">A {{ $slowSeconds }}-second task on a 3-second lease, which it renews every second with <code>$context-&gt;refreshLock()</code>. Start it, then start it again while it runs.</p>
    <div class="rt">
      <div data-slow-runs><div class="fine">No runs yet.</div></div>
      <div class="controls"><button class="btn dark" data-slow-run>Run demo.slow</button><span class="status" data-slow-status></span></div>
      <p class="fine">Purple bar: the lock's lease, read from the lock table. It never runs out while the task works, because the task keeps renewing it. Your runs use your own lock namespace, so other visitors never block you.</p>
    </div>
  </div>
</section>

<!-- ============ TRADE-OFFS ============ -->
<section style="background:#fff">
  <div class="wrap">
    <div class="eyebrow">9 · Honest trade-offs</div>
    <h2>Would I ship this?</h2>
    <div class="scale">
      <div class="verdictcard y"><h3>Mutex: yes</h3><ul><li>fixes a real production failure</li><li>useful beyond the scheduler</li><li>thin: Laravel's own atomic locks underneath</li></ul></div>
      <div class="verdictcard m"><h3>Scheduler: only if the engine change is real</h3><ul><li>loses Laravel extras unless re-exposed</li><li>new API for the team to learn</li><li>pays off with modules, tenants, runtime-defined tasks</li></ul></div>
    </div>
    <p style="margin-top:18px;font-size:14px;color:var(--ink2)"><b>Next:</b> queued tasks (<code>QueuedTask</code> marker) · crunz adapter · sub-minute tasks</p>
  </div>
</section>

<footer>Scheduler &amp; Mutex · a take-home task · <a href="{{ $repoUrl }}">GitHub</a> · <a href="{{ $repoUrl }}#readme">README</a></footer>
</body>
</html>
