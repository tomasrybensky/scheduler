<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="csrf-token" content="{{ csrf_token() }}">
    <title>Scheduler &amp; Mutex: take-home solution</title>
    <link rel="icon" href="/favicon.svg" type="image/svg+xml">
    <meta name="description" content="Take-home solution: Scheduler and Mutex interfaces that don't tie the app to Laravel, with a working Laravel implementation, proven against Laravel's own classes.">
    @vite(['resources/css/solution.css', 'resources/js/solution.js'])
</head>
<body>
<!-- ============ HERO ============ -->

<section class="hero">
  <div class="wrap">
    <div>
      <span class="pill live">Take-home task · PHP developer · Emorfiq</span>
      <h1 style="margin-top:16px">Scheduler &amp; Mutex: scheduling in Laravel <em>without being tied to it</em>.</h1>
      <p>My solution to the brief: interfaces for a scheduler you can switch from Laravel to crunz, and my own mutex contract, with a working implementation on Laravel. My view: Laravel's lock is fine for most apps; where it fails (frequent tasks that must not overlap) I fix it at two levels. The lock is the valuable part; the Scheduler abstraction is worth it only if the move to crunz is real.</p>
      <div class="meta">Tomáš Rybenský · December 2026 · PHP 8.3+, Laravel 13, PostgreSQL</div>
      <a class="btn go" href="#brief">How I read the brief ↓</a>
      <a class="btn ghost" href="#proof">See the proof</a>
      <a class="btn ghost" href="{{ $repoUrl }}">Source on GitHub</a>
    </div>
    <div class="glance">
      <h6>What's delivered · where to start in the code</h6>
      <ul>
        <li><span class="ck">✓</span><div><b>Typed interfaces</b><small><code>Scheduler</code>, <code>Task</code>, <code>ScheduleOptions</code> · <code>Mutex</code>, <code>Lock</code> in <code>app/Scheduling</code>, <code>app/Locking</code>; no Laravel imports (architecture test)</small></div></li>
        <li><span class="ck">✓</span><div><b>Working Laravel implementation</b><small>Laravel decides <i>when</i>; <code>TaskRunner</code> takes the locks and runs the task; adapters in the <code>…/Laravel</code> folders</small></div></li>
        <li><span class="ck">✓</span><div><b>My own mutex contract</b><small>owner-checked release, lease renewal; also bound into Laravel's own scheduler</small></div></li>
        <li><span class="ck">✓</span><div><b>Tests and checks</b><small>Pest, PHPStan level 7; the lock contract on SQLite and PostgreSQL in CI, MySQL and Redis locally</small></div></li>
        <li><span class="ck note">?</span><div><b>crunz: designed, not built</b><small>an adapter replaces only the "when" part (sketch in the README)</small></div></li>
      </ul>
    </div>
  </div>
</section>

<!-- ============ SUMMARY ============ -->
<section class="summary">
  <div class="wrap">
    <nav class="toc">
      <a href="#brief">1 Brief</a><a href="#problem">2 Problem</a><a href="#built">3 What I built</a><a href="#scheduler">4 Scheduler</a><a href="#mutex">5 Mutex</a><a href="#proof">6 Proof</a><a href="#tradeoffs">7 Trade-offs</a>
    </nav>
  </div>
</section>

<!-- ============ THE BRIEF ============ -->
<section id="brief" style="background:#fff">
  <div class="wrap">
    <div class="eyebrow">1 · The brief and how I read it</div>
    <h2>What you asked for, and the assumptions I made</h2>

    <div class="g2">
      <div class="card">
        <span class="tag l">The brief</span>
        <ul class="ticks-list">
          <li><b>Stay independent</b> of concrete implementations and libraries: proxies and adapters.</li>
          <li><b>Laravel's scheduler now</b>, an open path to <b>crunz</b>.</li>
          <li><b>Your own mutex</b>, because Laravel's is unreliable.</li>
          <li><b>Typed interfaces</b> for Scheduler and Mutex, plus a <b>working Laravel implementation</b>.</li>
          <li><b>Crontab syntax is enough.</b></li>
        </ul>
      </div>
      <div class="card">
        <span class="tag o">How I read it (open to challenge)</span>
        <ul class="ticks-list">
          <li><b>Several servers share one lock store.</b> Overlap matters on one server too; a design correct on several is correct on one.</li>
          <li><b>"Unreliable" needed checking:</b> it fails in <a href="#problem">narrower cases</a> than it sounds.</li>
          <li><b>"Own mutex"</b> = my own contract, on Laravel's atomic locks.</li>
          <li><b>"crony/joby"</b> = scheduled tasks, not queue jobs.</li>
          <li><b>Laravel 13</b>, while the brief links the 12.x docs.</li>
        </ul>
      </div>
    </div>

    <h3 class="subhead">My stance: replace the mutex only when it's needed</h3>
    <p class="lead" style="font-size:15px">Laravel's lock is fine for most apps. When it isn't, there are two levels of fix, and both are built here.</p>
    <div class="ladder">
      <div class="rung r1">
        <div class="lvl">0</div>
        <h4>Level 0: Laravel as it ships</h4>
        <p>Fine with a shared cache, tasks that finish before their next run, and queued jobs with <code>WithoutOverlapping</code>.</p>
        <div class="cost">cost: nothing</div>
      </div>
      <div class="rung r2">
        <div class="lvl">1</div>
        <h4>Level 1 (binding): my Mutex in Laravel's scheduler</h4>
        <p>Your schedule stays plain Laravel. Locks go to a checked store; foreground tasks release by owner. It can't help background tasks or renew a lease.</p>
        <div class="cost">cost: ~140 lines on top of the Mutex</div>
      </div>
      <div class="rung r3">
        <div class="lvl">2</div>
        <h4>Level 2 (my runner): Scheduler, runner and Task</h4>
        <p>What the brief asks for: the engine can change (crunz), every task releases by owner, long tasks renew their lease.</p>
        <div class="cost">cost: a new API, Laravel extras re-exposed by hand</div>
      </div>
    </div>
    <p class="fine">The brief asks for level 2, so it's built in full; level 1 is the lighter answer to the mutex half. <a href="#proof">The proof</a> runs all three side by side.</p>
  </div>
</section>

<!-- ============ PROBLEM ============ -->
<section id="problem">
  <div class="wrap">
    <div class="eyebrow">2 · The problem</div>
    <h2>Laravel's scheduler is fine, until a frequent task must not overlap</h2>

    <div class="fair">
      <span class="big">👍</span>
      <div><b>For most apps, Laravel's scheduler just works:</b> one server, or several with a shared cache, and tasks that finish well before their next run. <code>onOneServer()</code> works too (every server computes the same minute key), and locks are kept apart from cached data, so only <code>cache:clear --locks</code> removes them.</div>
    </div>

    <div class="callout positive" style="margin-top:14px">
      <div class="ic">📬</div>
      <div>
        <h4>Scheduled work dispatched to a queue: Laravel already releases by owner</h4>
        <p>With <code>Schedule::job(…)</code> the scheduler's lock only guards the dispatch. <code>WithoutOverlapping</code> takes the lock <b>in the worker</b> and releases it through the same lock object; <code>ShouldBeUnique</code> stores the owner on the job. A late finish can't delete the next run's lock.</p>
<p><b>What's still missing:</b> renewal. A long <code>expireAfter</code> lets a killed worker block the job; a short one lets a slow job overlap. A renewable <code>Mutex</code> inside <code>handle()</code> fits there.</p>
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
        <p style="margin-top:8px">The lock expires, B starts next to A, and A's finish deletes B's lock (Laravel releases by key, not by owner).</p>
      </div>
      <div>
        <span class="tag l">TTL too long (default: 24 h)</span>
        <h3>One crash blocks the task for a day</h3>
        <div class="tl" style="margin-top:12px">
          <div class="row"><span class="lbl">💥</span><div class="track"><div class="bar" style="left:0;width:5%;background:var(--a)"></div><div class="bar" style="left:5%;width:95%;background:repeating-linear-gradient(45deg,#fecaca 0 6px,#fee2e2 6px 12px)"></div></div></div>
        </div>
        <div class="axis"><span>crash</span><span>288 runs of an every-5-min task skipped</span><span>+24 h</span></div>
        <p style="margin-top:8px">OOM, a killed container, a deploy: nothing releases the lock until the TTL, or <code>schedule:clear-cache</code> by hand.</p>
      </div>
      <div class="knob">
        <div class="slider"><span style="left:22%"></span><span style="left:76%"></span></div>
        <div class="sliderlbl"><span>◀ short TTL: overlaps</span><span><b style="color:var(--ink)">no TTL is right for a frequent, variable task</b></span><span>long TTL: stuck after a crash ▶</span></div>
        <div class="escape"><span class="tag o">My answer</span> a short lease <b>+</b> renewed while running <b>+</b> released only by its owner removes the trade-off.</div>
      </div>
    </div>
  </div>
</section>

<!-- ============ WHAT I BUILT ============ -->
<section id="built" style="background:#fff">
  <div class="wrap">
    <div class="eyebrow">3 · What I built</div>
    <h2>Laravel decides <span style="color:var(--lara)">when</span>. My runner decides <span style="color:var(--ours)">how</span>.</h2>
    <p class="lead">Every task runs in its own process, under two locks, in a shared store.</p>

    <div class="arch">
      <div class="lane l">
        <h4>Laravel · the "when"</h4>
        <div class="chip"><b>cron</b> every minute<small>* * * * * schedule:run</small></div>
        <div class="chip"><b>Schedule</b><small>which tasks are due now?</small></div>
        <div class="chip"><b>spawns</b><small>scheduler:run-task reports.daily</small></div>
      </div>
      <div class="arrow">➜<small>task id</small></div>
      <div class="lane o">
        <h4>My runner · the "how" (framework-free)</h4>
        <div class="chip step"><span class="n">1</span><div><b>Slot lock</b><small>has this minute already run on any server?</small></div></div>
        <div class="chip step"><span class="n">2</span><div><b>Run lock</b><small>is the previous run still going?</small></div></div>
        <div class="chip step"><span class="n">3</span><div><b>Task::run()</b><small>your plain PHP class</small></div></div>
        <div class="chip step"><span class="n">4</span><div><b>Release + log</b><small>Succeeded · Failed · Skipped</small></div></div>
      </div>
      <div class="arrow">⇄<small>Mutex</small></div>
      <div class="lane d">
        <h4>Shared lock store</h4>
        <div class="chip"><b>PostgreSQL</b><small>Laravel's cache_locks table</small></div>
        <div class="row-db" style="margin-top:6px"><div class="hd">key · owner · expiration</div>task:reports.daily · 9f3c… · 03:10<br>task:reports.daily:slot:0300 · 1ab2… · 04:00</div>
        <div class="chip" style="margin-top:10px">or Redis<small>anything else is refused at boot</small></div>
      </div>
    </div>
    <div class="swap">Swap the engine? <span class="chip" style="background:var(--lara-bg)">Laravel</span> ⇄ <span class="chip" style="background:#f1f5f9">crunz</span> only the red box changes, for features both engines support. Tasks, runner and locks stay. (Designed, not built: see the README.)</div>
  </div>
</section>

<!-- ============ SCHEDULER ============ -->
<section id="scheduler">
  <div class="wrap">
    <div class="eyebrow">4 · Scheduler</div>
    <h2>Scheduler: the contract and how you use it</h2>
    <p class="lead">One registration call, one task method, one options object; nothing references Laravel.</p>
    <div class="cmpcol" style="margin-top:22px">
      <h4><span class="tag o">Contract</span> <code>App\Scheduling</code></h4>
<pre>interface Scheduler
{
    <span class="cm">/**
     * @param non-empty-string $id    stable, unique, [A-Za-z0-9._-], max 100: used in lock names and logs
     * @param non-empty-string $cron  crontab syntax, e.g. "0 3 * * *"
     * @throws InvalidCronExpression, DuplicateTaskId, InvalidArgumentException
     */</span>
    public function schedule(string $id, string $cron, Target $target,
                             ScheduleOptions $options = new ScheduleOptions): void;
}

interface Task
{
    public function run(TaskContext $context): void;    <span class="cm">// throw to fail</span>
}

final readonly class ScheduleOptions
{
    public function __construct(
        public bool $preventOverlap = true,              <span class="cm">// run lock</span>
        public bool $onOneServer = true,                 <span class="cm">// slot lock</span>
        int $lockTtlSeconds = 3600,                      <span class="cm">// lease, at least 1</span>
        public ?DateTimeZone $timezone = null,           <span class="cm">// null = the app's</span>
        public ?string $description = null,
    ) {}
}

<span class="cm">// Target: TaskTarget(class-string&lt;Task&gt;) or CommandTarget(list&lt;string&gt; $argv), no shell</span>
<span class="cm">// TaskContext: taskId(), refreshLock(?int $ttlSeconds = null), throws LockLost</span></pre>
    </div>

    <h3 class="subhead">Compared with an Artisan command</h3>
    <p class="lead" style="font-size:15px">A command is already a plain, testable class. What <code>Task</code> adds is the lock it runs under.</p>
    <div class="g2">
      <div class="cmpcol">
        <h4><span class="tag l">Laravel</span> an Artisan command, as Laravel ships</h4>
<pre>final class ImportFeed extends <span class="hlr">Command</span>
{
    protected $signature = 'feed:import';

    public function handle(Feed $feed): void
    {
        foreach ($feed->batches() as $batch) {
            $feed->import($batch);
            <span style="color:#94a3b8">// no way to extend the lock here</span>
        }
    }
}

<span style="color:#94a3b8">// lease 10 min, released by key</span>
Schedule::command('feed:import')->everyFiveMinutes()
    <span class="hlr">->withoutOverlapping(10)</span>
    ->onOneServer();</pre>
      </div>
      <div class="cmpcol">
        <h4><span class="tag o">Level 2</span> a <code>Task</code>, run by my runner</h4>
<pre><span style="color:#94a3b8">// plain PHP, no Laravel types</span>
final class ImportFeed <span class="hl">implements Task</span>
{
    public function __construct(private Feed $feed) {}

    public function run(<span class="hl">TaskContext $context</span>): void
    {
        foreach ($this->feed->batches() as $batch) {
            $this->feed->import($batch);
            <span style="color:#94a3b8">// keep the short lease alive; throws LockLost</span>
            <span class="hl">$context->refreshLock();</span>
        }
    }
}

<span style="color:#94a3b8">// both locks on by default</span>
$scheduler->schedule('feed.import', '*/5 * * * *',
    new TaskTarget(ImportFeed::class),
    new ScheduleOptions(lockTtlSeconds: 60));</pre>
      </div>
    </div>
    <h3 class="subhead">How you use it</h3>
    <div class="codetabs" data-tabs>
      <div class="tabbar">
        <button class="on" data-tab="task">Test a task</button>
        <button data-tab="command">Command target</button>
        <button data-tab="run">Run &amp; inspect</button>
      </div>
      <div class="tabpane" data-pane="task">
        <p class="panehint">The class is resolved from the container only when due, so constructor injection works; a unit test needs no Laravel.</p>
<pre>(new ImportFeed($fakeFeed))->run(TaskContext::withoutLock('feed.import'));
<span class="cm">// throw from run() to fail: logged as Failed, exit code 1</span></pre>
      </div>
      <div class="tabpane" data-pane="command" hidden>
        <p class="panehint">Existing Artisan commands or binaries, as an argv list: no shell, no quoting issues. A non-zero exit is a failure.</p>
<pre>$scheduler->schedule(
    id: 'backup.nightly',
    cron: '30 2 * * *',
    target: new CommandTarget([PHP_BINARY, 'artisan', 'backup:run']),
);</pre>
      </div>
      <div class="tabpane" data-pane="run" hidden>
        <p class="panehint">Laravel still drives the clock: one crontab line per host.</p>
<pre><span class="cm"># crontab, on every host</span>
* * * * * cd /app &amp;&amp; php artisan schedule:run

php artisan schedule:list                          <span class="cm"># what is registered, next due</span>
php artisan scheduler:run-task reports.daily        <span class="cm"># run now by hand: run lock applies</span>
php artisan scheduler:run-task reports.daily --scheduled   <span class="cm"># what cron runs: + slot lock</span></pre>
      </div>
    </div>
  </div>
</section>

<!-- ============ MUTEX ============ -->
<section id="mutex" style="background:#fff">
  <div class="wrap">
    <div class="eyebrow">5 · Mutex</div>
    <h2>Why Laravel's scheduler unlocks by key, and why I don't</h2>
    <p class="lead"><code>Cache::lock()</code> itself is solid; the problem is <b>how the scheduler releases</b>: it never keeps the lock's owner.</p>

    <div class="who">
      <div class="card" style="border-color:#fecaca">
        <h4 style="color:var(--lara);margin-bottom:10px">Laravel scheduler</h4>
        <div class="proc"><span class="pbox">schedule:run</span> → <span class="key">🔒 acquire · lock object thrown away</span></div>
        <div class="proc"><span class="pbox">foreground</span> same process → <span class="key" style="border-color:var(--lara);color:var(--lara)">🔓 new object, forceRelease(key)</span></div>
        <div class="proc"><span class="pbox">background</span> <code>schedule:finish</code> → <span class="key" style="border-color:var(--lara);color:var(--lara)">🔓 forceRelease(key)</span></div>
        <p style="font-size:13px;color:var(--ink2);margin-top:8px">Without the owner, release deletes <i>whatever</i> sits under the key (<code>CacheEventMutex.php:80-85</code>). A dead process is freed only by the lease, hence the 24 h default.</p>
      </div>
      <div class="card" style="border-color:#a7f3d0">
        <h4 style="color:#047857;margin-bottom:10px">My runner (level 2)</h4>
        <div class="proc"><span class="pbox">scheduler:run-task</span> → <span class="key" style="border-color:var(--ours)">🔒 acquire → Lock handle (owner 9f3c…)</span></div>
        <div class="proc"><span class="pbox">same process</span> runs the task, <code>refreshLock()</code> renews</div>
        <div class="proc"><span class="pbox">same process</span> → <span class="key" style="border-color:var(--ours);color:#047857">🔓 $lock->release() · only if still mine</span></div>
        <p style="font-size:13px;color:var(--ink2);margin-top:8px">One process acquires and releases through the same handle, so a short lease is safe: a crash costs minutes, not a day. Background tasks are fine too: each task runs inside its own <code>scheduler:run-task</code> process, which takes, holds and releases its own locks; the Laravel event that spawns it has no <code>withoutOverlapping()</code>, so <code>schedule:finish</code> has nothing to release.</p>
      </div>
    </div>

    <h3 class="subhead">Level 1 (binding): swap it without my Scheduler</h3>
    <p class="lead" style="font-size:15px">Laravel's scheduler takes its two mutexes from the container if they're bound (<code>Schedule.php:152-158</code>, laravel/framework v13.44.1). It's on by default here (<code>LOCK_BIND_LARAVEL_SCHEDULER</code>).</p>
    <div class="g2">
      <div class="cmpcol">
<pre><span class="cm">// LockingServiceProvider (in this repo)</span>
<span class="cm">// withoutOverlapping()</span>
$this->app->singleton(EventMutex::class, fn ($app) =>
    new OwnedEventMutex($app->make(Mutex::class), $lockStore));
<span class="cm">// onOneServer()</span>
$this->app->singleton(SchedulingMutex::class, fn ($app) =>
    new LockStoreSchedulingMutex($app->make(Mutex::class)));

<span class="cm">// your schedule stays plain Laravel</span>
Schedule::command('reports:daily')
    ->everyFiveMinutes()
    ->withoutOverlapping(10)
    ->onOneServer();</pre>
      </div>
      <div class="cmpcol">
        <div class="mini" style="margin-bottom:12px"><span class="ic">✅</span><div><h4>What binding fixes</h4><p>The <b>store</b>: dedicated, and other drivers fail at boot. <b><code>onOneServer()</code></b>: fully, it only claims a minute. <b>Foreground tasks</b>: <code>create()</code> keeps the lock handle and <code>forget()</code> releases through it, in the same <code>schedule:run</code> process, so a late finish can't delete the next run's lock.</p></div></div>
        <div class="mini"><span class="ic">⚠️</span><div><h4>What it can't fix</h4><p><b>Background tasks</b>: <code>runInBackground()</code> releases from a separate <code>schedule:finish</code> process that gets only the lock's name, so it's by key again. <b>Renewal</b>: <code>EventMutex</code> can't extend a lease, so it stays whole minutes.</p></div></div>
      </div>
    </div>
    <h3 class="subhead">How you use it</h3>
    <div class="cmpcol">
      <h4><span class="tag o">Contract</span> <code>App\Locking\Mutex</code> + <code>Lock</code>, usable anywhere, not only in the scheduler</h4>
<pre>interface Mutex
{
    public function acquire(string $name, int $ttlSeconds): ?Lock;               <span class="cm">// null = someone else holds it (not an error)</span>
    <span class="cm">// acquire, run, always release; throws LockNotAcquired</span>
    public function synchronized(string $name, int $ttlSeconds, callable $callback): mixed;
}

interface Lock
{
    public function name(): string;
    public function expiresAt(): DateTimeImmutable;
    public function owner(): string;                          <span class="cm">// random token per acquire</span>
    public function refresh(?int $ttlSeconds = null): void;   <span class="cm">// extend the lease; throws LockLost</span>
    public function release(): bool;                          <span class="cm">// never removes another owner's lock</span>
}

$mutex->synchronized("import:customer:{$id}", 120, fn (Lock $lock) => $importer->run($id));</pre>
    </div>
    <p class="fine" style="margin-top:10px"><b>Config:</b> one dedicated store shared by every host, <code>LOCK_STORE=locks</code> (database, Laravel's <code>cache_locks</code> table) or <code>locks_redis</code>. Anything else fails at boot: <code>Unsupported lock store [file]: Lock store must use the database or redis cache driver</code>.</p>
  </div>
</section>

<!-- ============ PROOF ============ -->
<section id="proof">
  <div class="wrap">
    <div class="eyebrow">6 · Proof</div>
    <h2>The same scenarios, three ways</h2>
    <p class="lead">Recorded from real runs on PostgreSQL and asserted in the test suite: <code>tests/Feature/LaravelComparisonTest.php</code> runs Laravel's own classes next to mine. Lease 3 s on every side (shorter than <code>withoutOverlapping()</code>'s one-minute minimum, same code path).</p>

    <h3 class="subhead">The stolen lock</h3>
    <div class="trace">
      <table>
        <thead><tr><th>Step</th><th class="l">Level 0: Laravel as it ships</th><th class="b">Level 1 (binding)</th><th class="o">Level 2 (my runner)</th></tr></thead>
        <tbody>
          <tr><td><span class="actor-tag" style="background:var(--a)">A</span> takes the lock</td><td>acquired</td><td>acquired, handle kept</td><td>acquired, owner <code>59bcdf…</code></td></tr>
          <tr><td>3 s pass, A still works</td><td colspan="3" class="mid">lease expired on every side</td></tr>
          <tr><td><span class="actor-tag" style="background:var(--b)">B</span> is due</td><td>acquired (takeover)</td><td>acquired (takeover)</td><td>acquired (takeover), owner <code>c6e40c…</code></td></tr>
          <tr><td><span class="actor-tag" style="background:var(--a)">A</span> finishes, releases</td><td class="bad"><code>forceRelease()</code>: deleted B's lock</td><td class="good">released through A's handle: B's lock kept</td><td class="good"><code>release()</code> returned false: B's lock kept</td></tr>
          <tr><td><span class="actor-tag" style="background:var(--c)">C</span> is due, B still runs</td><td class="bad">acquired: C runs next to B</td><td class="good">false: skipped</td><td class="good">null: skipped</td></tr>
        </tbody>
      </table>
    </div>
    <p class="fine">Level 1 holds only for tasks in the foreground: a background task releases from <code>schedule:finish</code>, which has no handle.</p>

    <h3 class="subhead">The crashed task</h3>
    <div class="trace">
      <table>
        <thead><tr><th>Step</th><th class="l">Level 0</th><th class="b">Level 1 (binding)</th><th class="o">Level 2 (my runner)</th></tr></thead>
        <tbody>
          <tr><td><span class="actor-tag" style="background:var(--a)">A</span> takes the lock</td><td>lease 24 h (the default)</td><td>lease 24 h: <code>withoutOverlapping()</code>'s minutes</td><td>lease 3 s, renewed while running</td></tr>
          <tr><td><span class="actor-tag" style="background:var(--a)">A</span> crashes</td><td colspan="3" class="mid">nobody releases the lock</td></tr>
          <tr><td><span class="actor-tag" style="background:var(--b)">B</span> is due 4 s later</td><td class="bad">blocked for 24 h</td><td class="bad">blocked for 24 h: no renewal</td><td class="good">acquired: back after one short lease</td></tr>
        </tbody>
      </table>
    </div>
    <p class="fine">Laravel could use a short lease too, but then the stolen lock happens: renewal is what makes a short lease safe.</p>

    <h3 class="subhead">Two servers, one minute</h3>
    <div class="trace">
      <table>
        <thead><tr><th>Store</th><th class="l">Laravel <code>onOneServer()</code></th><th class="o">My runner</th></tr></thead>
        <tbody>
          <tr><td>shared (PostgreSQL)</td><td class="good">host A ran, host B skipped</td><td class="good">host A Succeeded, host B: <i>Skipped: this scheduled slot was already claimed</i></td></tr>
          <tr><td>one per server (<code>file</code>/<code>array</code>)</td><td class="bad">host A ran, host B ran, no error</td><td class="good">refuses to boot: <i>Unsupported lock store [file]: Lock store must use the database or redis cache driver</i></td></tr>
        </tbody>
      </table>
    </div>
    <p class="fine">With a shared store Laravel is right too. The boot check catches local drivers, but it can't prove a store is shared: that stays an infrastructure assumption. Tests: <code>LaravelComparisonTest</code>, <code>TaskRunnerTest</code> (slot), <code>LockingServiceProviderTest</code> (boot check).</p>

    <h3 class="subhead">Run it twice</h3>
    <div class="trace">
      <table>
        <tbody>
          <tr><td><span class="actor-tag" style="background:var(--a)">1</span> run 1</td><td>10 s of work on a 3 s lease, <code>refreshLock()</code> every second · lease renewed 10× · <b>Succeeded</b>, lock released</td></tr>
          <tr><td><span class="actor-tag" style="background:var(--b)">2</span> run 2, 2 s later</td><td class="good"><i>Skipped: the previous run is still in progress</i></td></tr>
        </tbody>
      </table>
    </div>
    <p class="fine">Tests: <code>TaskRunnerTest</code> (run lock), <code>MutexContractTest</code> (renewal, on SQLite and PostgreSQL).</p>

    <div class="feed">
      <h5><span class="pill live">live</span> On Laravel Cloud: the scheduler's own heartbeat task, every 15 minutes</h5>
      <div class="ticks">
        @foreach ($heartbeats as $beat)
          <div class="tick" title="{{ $beat->host }}"><i></i>{{ \Illuminate\Support\Carbon::parse($beat->slot, 'UTC')->setTimezone(config('app.timezone'))->format('H:i') }}</div>
        @endforeach
        <div class="tick"><i style="background:#e2e8f0"></i>{{ $nextHeartbeat->format('H:i') }} next</div>
      </div>
      @if ($heartbeats->isEmpty())
        <p class="fine" style="margin-top:8px">No runs recorded yet. The first one is due at {{ $nextHeartbeat->format('H:i') }} ({{ config('app.timezone') }}).</p>
      @else
        <p class="fine" style="margin-top:8px">Each tick is one real <code>scheduler:run-task heartbeat --scheduled</code>, triggered by Laravel Cloud's scheduler. Times in {{ config('app.timezone') }}.</p>
      @endif
    </div>
  </div>
</section>

<!-- ============ TRADE-OFFS ============ -->
<section id="tradeoffs" style="background:#fff">
  <div class="wrap">
    <div class="eyebrow">7 · Trade-offs and recommendation</div>
    <h2>Where I'd push back, and what I'd recommend</h2>
    <p class="lead">Your adapter policy makes sense where a library reaches deep into the app. The scheduler is a small surface already at the edge, so it's the only place I'd question it.</p>
    <div class="scale">
      <div class="verdictcard y"><h3>Mutex: when it's needed</h3><ul><li>Laravel's lock is fine for most apps: don't replace it by reflex</li><li>a frequent task that must not overlap, or a store you can't trust: level 1 (binding)</li><li>background tasks or long runs that need renewal: level 2 (my runner)</li><li>thin either way: Laravel's own atomic locks underneath, useful beyond the scheduler</li></ul></div>
      <div class="verdictcard m"><h3>Scheduler abstraction: only if the switch is real</h3><ul><li>paid for now, for a swap that may never come: more code, an API less expressive than Laravel's, one more layer to learn</li><li>the swap is free only within what both engines share; to use what one does better, the adapter (and often the contract) changes</li><li>the swap is already cheap without it: definitions live in <code>routes/console.php</code>, the work in Commands and Jobs</li><li><code>Task</code> earns its place through the lock, not the plain class: crunz alone could run <code>php artisan feed:import</code></li><li>pays off when modules register their own tasks, tasks are defined at runtime (per tenant), or the switch is decided</li></ul></div>
    </div>
    <div class="recommend">
      <h3>My recommendation</h3>
      <p>Unless the move to crunz is decided: keep Laravel's scheduler, bind my Mutex into it (level 1), and use my runner (level 2) where tasks run in the background or need renewal. If the switch is real, the full Scheduler is ready.</p>
    </div>
    <h3 class="subhead">Questions I'd ask you</h3>
    <div class="bul">
      <span>How many servers or containers run the scheduler?</span>
      <span>Which cache store, and is Redis shared with the cache?</span>
      <span>What did "unreliable" look like: duplicate runs, stuck tasks?</span>
      <span>What's driving crunz, and how many schedule entries would a switch touch?</span>
    </div>
    <p style="margin-top:18px;font-size:14px;color:var(--ink2)"><b>Not built yet:</b> queued tasks (<code>QueuedTask</code> marker) · the crunz adapter · sub-minute tasks</p>
  </div>
</section>

<footer>Scheduler &amp; Mutex · a take-home task · <a href="{{ $repoUrl }}">GitHub</a> · <a href="{{ $repoUrl }}#readme">README</a></footer>
</body>
</html>
