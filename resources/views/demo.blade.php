<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="csrf-token" content="{{ csrf_token() }}">
    <title>Scheduler &amp; Mutex: take-home solution</title>
    <link rel="icon" href="/favicon.svg" type="image/svg+xml">
    <meta name="description" content="Take-home solution: Scheduler and Mutex interfaces that don't tie the app to Laravel, with a working Laravel implementation and a live demo on real locks.">
    @vite(['resources/css/demo.css', 'resources/js/demo.js'])
</head>
<body>
<!-- ============ HERO ============ -->

<section class="hero">
  <div class="wrap">
    <div>
      <span class="pill live">Take-home task · PHP developer · Emorfiq</span>
      <h1 style="margin-top:16px">Scheduler &amp; Mutex: scheduling in Laravel <em>without being tied to it</em>.</h1>
      <p>My solution to the brief: interfaces for a scheduler you can switch from Laravel to crunz, and my own mutex contract, with a working implementation on Laravel. This page explains how I read the brief, the design and its trade-offs, and runs a live demo on real locks.</p>
      <div class="meta">Tomáš Rybenský · December 2026 · PHP 8.3+, Laravel 13, PostgreSQL</div>
      <a class="btn go" href="#brief">How I read the brief ↓</a>
      <a class="btn ghost" href="#try">Try it live</a>
      <a class="btn ghost" href="{{ $repoUrl }}">Source on GitHub</a>
    </div>
    <div class="glance">
      <h6>What's delivered</h6>
      <ul>
        <li><span class="ck">✓</span><div><b>Typed interfaces</b><small><code>Scheduler</code>, <code>Task</code>, <code>ScheduleOptions</code> · <code>Mutex</code>, <code>Lock</code>, crontab syntax</small></div></li>
        <li><span class="ck">✓</span><div><b>Working Laravel implementation</b><small>Laravel decides <i>when</i>; my runner takes the locks and runs the task</small></div></li>
        <li><span class="ck">✓</span><div><b>My own mutex contract</b><small>owner-checked release, lease renewal, on Laravel's atomic locks</small></div></li>
        <li><span class="ck">✓</span><div><b>Level 1 (binding)</b><small>the same mutex bound into Laravel's own scheduler</small></div></li>
        <li><span class="ck">✓</span><div><b>Tests and checks</b><small>Pest, PHPStan level 7; the lock contract on SQLite and PostgreSQL in CI, MySQL and Redis locally</small></div></li>
        <li><span class="ck note">?</span><div><b>crunz: designed, not built</b><small>a crunz adapter replaces only the "when" part, for features both engines support (sketch in the README)</small></div></li>
        <li><span class="ck note">?</span><div><b>Assumptions, trade-offs, questions</b><small>on this page and in the README, for the call</small></div></li>
      </ul>
    </div>
  </div>
</section>

<!-- ============ SUMMARY ============ -->
<section class="summary">
  <div class="wrap">
    <div class="tldr">
      <div>
        <div class="eyebrow">In short</div>
        <ul class="ticks-list">
          <li><b>Two contracts:</b> <code>Scheduler</code> (with <code>Task</code>) and <code>Mutex</code> (with <code>Lock</code>). Laravel decides <i>when</i> a task is due; my runner runs it under owner-checked locks.</li>
          <li><b>Laravel's lock is fine for most apps.</b> It fails for frequent tasks that must not overlap. I fix that at two levels: binding my Mutex into Laravel's scheduler (level 1), or my own runner (level 2).</li>
          <li><b>My view:</b> the lock is the valuable part. The Scheduler abstraction is worth it only if the move to crunz is real; I explain why in <a href="#tradeoffs">Trade-offs and recommendation</a>.</li>
        </ul>
      </div>
      <div class="startcode">
        <div class="eyebrow">Where to start in the code</div>
        <ul>
          <li><code>app/Scheduling/Scheduler.php</code><small>the scheduling contract</small></li>
          <li><code>app/Locking/Mutex.php</code> · <code>Lock.php</code><small>the lock contract</small></li>
          <li><code>app/Scheduling/TaskRunner.php</code><small>slot lock, run lock, run, release</small></li>
          <li><code>app/Locking/Laravel/</code><small>the Laravel implementation, levels 1 and 2</small></li>
        </ul>
      </div>
    </div>
    <nav class="toc">
      <a href="#brief">1 Brief</a><a href="#problem">2 Problem</a><a href="#built">3 What I built</a><a href="#scheduler">4 Scheduler</a><a href="#mutex">5 Mutex</a><a href="#code">6 Code map</a><a href="#try">7–9 Try it</a><a href="#tradeoffs">10 Trade-offs</a>
    </nav>
  </div>
</section>

<!-- ============ THE BRIEF ============ -->
<section id="brief" style="background:#fff">
  <div class="wrap">
    <div class="eyebrow">1 · The brief and how I read it</div>
    <h2>What you asked for, and the assumptions I made</h2>
    <p class="lead">The brief is deliberately open, so the first job was to decide what it really asks and where it's vague. These are my readings, open to challenge on the call.</p>

    <div class="g2">
      <div class="card">
        <span class="tag l">The brief</span>
        <ul class="ticks-list">
          <li><b>Stay independent</b> of concrete implementations and third-party libraries: proxies and adapters.</li>
          <li><b>Laravel's scheduler now</b>, with an open path to <b>crunz</b>.</li>
          <li><b>Your own mutex</b>, because Laravel's is unreliable.</li>
          <li><b>Interfaces for Scheduler and Mutex</b> in full detail, parameter types included, plus a <b>working Laravel implementation</b>.</li>
          <li>Schedule and run crons/jobs at a given time; <b>crontab syntax is enough</b>.</li>
        </ul>
      </div>
      <div class="card">
        <span class="tag o">How I read it</span>
        <ul class="ticks-list">
          <li><b>Several servers share one lock store.</b> Overlap already matters on one server: a slow run meets the next one, and the TTL decides what happens. Several servers add more: the store must be shared, and each minute must run once. A design correct there is correct on one server too.</li>
          <li><b>"Unreliable" needed checking first.</b> Laravel's scheduler lock fails in narrower cases than it sounds; <a href="#problem">the problem</a> shows where it fails and where it doesn't.</li>
          <li><b>"Own mutex" = my own contract, not a new lock algorithm.</b> The Laravel implementation runs on Laravel's atomic locks.</li>
          <li><b>"crony/joby" = scheduled tasks</b>, not queue jobs. Queues are a separate concern; <a href="#problem">the problem</a> shows how they fit.</li>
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
        <p>Your schedule stays plain Laravel. Locks go to a dedicated, checked store; <code>onOneServer()</code> claims the minute there, and foreground tasks release by owner. It can't help background tasks or renew a lease.</p>
        <div class="cost">cost: ~140 lines on top of the Mutex; no new scheduling API</div>
      </div>
      <div class="rung r3">
        <div class="lvl">2</div>
        <h4>Level 2 (my runner): Scheduler, runner and Task</h4>
        <p>What the brief asks for: the engine can change (crunz), every task releases by owner, long tasks renew their lease.</p>
        <div class="cost">cost: a new API, Laravel extras re-exposed by hand</div>
      </div>
    </div>
    <p class="fine">The brief asks for level 2, so it's built in full. Level 1 is the lighter answer to the mutex half, built so you can choose. The <a href="#try">lock lab</a> runs all three side by side. I built the full Scheduler abstraction as asked; <a href="#tradeoffs">Trade-offs and recommendation</a> says where I'd question it.</p>

  </div>
</section>

<!-- ============ PROBLEM ============ -->
<section id="problem">
  <div class="wrap">
    <div class="eyebrow">2 · The problem</div>
    <h2>Laravel's scheduler is fine, until a frequent task must not overlap</h2>
    <p class="lead">Before replacing anything, a fair look at where Laravel's scheduler lock is actually unreliable, and where it isn't.</p>

    <div class="fair">
      <span class="big">👍</span>
      <div><b>For most apps, Laravel's scheduler just works.</b> One server, or several with a shared cache; tasks that finish well before their next run. <code>onOneServer()</code> works too: every server computes the same minute key and the first one wins. Locks even survive <code>cache:clear</code>: a fresh app keeps them apart from cached data (<code>cache_locks</code>, a separate Redis database), and only <code>cache:clear --locks</code> removes them.</div>
    </div>

    <div class="callout positive" style="margin-top:14px">
      <div class="ic">📬</div>
      <div>
        <h4>Dispatching scheduled work to a queue is common, and there Laravel already does better</h4>
        <p>With <code>Schedule::job(…)</code> the scheduler's lock only guards the dispatch. Overlap is handled on the job: the <code>WithoutOverlapping</code> middleware takes the lock <b>in the worker</b> and releases it through the same lock object, and <code>ShouldBeUnique</code> stores the owner on the job and releases by owner too. So a late finish can't delete the next run's lock, unlike the scheduler's <code>withoutOverlapping()</code>.</p>
<pre class="small">Schedule::job(new GenerateReport)->everyFiveMinutes();

class GenerateReport implements ShouldQueue, ShouldBeUniqueUntilProcessing
{
    public function middleware(): array
    {
        return [(new WithoutOverlapping)->expireAfter(600)];   <span class="cm">// owner-checked release</span>
    }
}</pre>
        <p style="margin-top:10px"><b>What's still missing:</b> the lock can't be renewed, so you choose between a long <code>expireAfter</code> (a killed worker blocks the job) and a short one (a slow job can overlap). That's where a renewable <code>Mutex</code> inside <code>handle()</code> fits.</p>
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
        <div class="escape"><span class="tag o">My answer</span> a short lease <b>+</b> renewed while running <b>+</b> released only by its owner removes the trade-off.</div>
      </div>
    </div>

    <div class="g2s">
      <div class="mini"><span class="ic">🧩</span><div><h4>Schedule definitions use Laravel's fluent API</h4><p>A swap to another engine rewrites <code>routes/console.php</code>; the commands and jobs themselves stay.</p></div></div>
      <div class="mini"><span class="ic">🔇</span><div><h4>A local cache store fails silently</h4><p>With <code>file</code> or <code>array</code> on several containers, each has its own locks: no error, the task just runs everywhere. A boot check can catch the obvious cases (my Mutex refuses those drivers); whether a store is really shared stays an infrastructure assumption.</p></div></div>
    </div>
  </div>
</section>

<!-- ============ WHAT I BUILT ============ -->
<section id="built" style="background:#fff">
  <div class="wrap">
    <div class="eyebrow">3 · What I built</div>
    <h2>Laravel decides <span style="color:var(--lara)">when</span>. My runner decides <span style="color:var(--ours)">how</span>.</h2>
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
        <h4>My runner · the "how" (framework-free)</h4>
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
    <div class="swap">Swap the engine? <span class="chip" style="background:var(--lara-bg)">Laravel</span> ⇄ <span class="chip" style="background:#f1f5f9">crunz</span> only the red box changes, for features both engines support. Tasks, runner and locks stay. (Designed, not built: see the README.)</div>
  </div>
</section>

<!-- ============ SCHEDULER ============ -->
<section id="scheduler">
  <div class="wrap">
    <div class="eyebrow">4 · Scheduler</div>
    <h2>Scheduler: the contract and how you use it</h2>
    <p class="lead">One registration call, one task method, one options object. Everything is typed; nothing references Laravel.</p>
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
            <span style="color:#94a3b8">// keep the short lease alive</span>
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
        <p class="panehint">Laravel still drives the clock: one crontab line per host. Every task runs as its own process through my runner.</p>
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
<section id="mutex" style="background:#fff">
  <div class="wrap">
    <div class="eyebrow">5 · Mutex</div>
    <h2>Why Laravel's scheduler unlocks by key, and why I don't</h2>
    <p class="lead"><code>Cache::lock()</code> itself is solid. The problem is <b>how the scheduler releases</b>: it never keeps the lock's owner. In the foreground the same process releases, but with a new lock object, by key; in the background a separate process releases, and it never had the owner.</p>

    <div class="who">
      <div class="card" style="border-color:#fecaca">
        <h4 style="color:var(--lara);margin-bottom:10px">Laravel scheduler</h4>
        <div class="proc"><span class="pbox">schedule:run</span> → <span class="key">🔒 acquire · lock object thrown away</span></div>
        <div class="proc"><span class="pbox">foreground</span> same process → <span class="key" style="border-color:var(--lara);color:var(--lara)">🔓 new object, forceRelease(key)</span></div>
        <div class="proc"><span class="pbox">background</span> <code>schedule:finish</code> → <span class="key" style="border-color:var(--lara);color:var(--lara)">🔓 forceRelease(key)</span></div>
        <p style="font-size:13px;color:var(--ink2);margin-top:8px">Without the owner, release can only delete <i>whatever</i> sits under the key (<code>CacheEventMutex.php:80-85</code>). If the process dies, only the lease frees it, so the default lease is 24 h.</p>
      </div>
      <div class="card" style="border-color:#a7f3d0">
        <h4 style="color:#047857;margin-bottom:10px">My runner (level 2)</h4>
        <div class="proc"><span class="pbox">scheduler:run-task</span> → <span class="key" style="border-color:var(--ours)">🔒 acquire → Lock handle (owner 9f3c…)</span></div>
        <div class="proc"><span class="pbox">same process</span> runs the task, <code>refreshLock()</code> renews</div>
        <div class="proc"><span class="pbox">same process</span> → <span class="key" style="border-color:var(--ours);color:#047857">🔓 $lock->release() · only if still mine</span></div>
        <p style="font-size:13px;color:var(--ink2);margin-top:8px">One process acquires and releases through the same handle, so ownership holds. A short lease is now safe: a crash costs minutes, not a day.</p>
      </div>
    </div>

    <div class="tbl4">
      <div class="flip"><div class="top"><b>Laravel</b>releases by key</div><div class="why">makes sense: the owner isn't kept, and background release runs elsewhere</div><div class="bot"><b>Mine</b>releases through the owner's handle</div></div>
      <div class="flip"><div class="top"><b>Laravel</b>24 h default lease</div><div class="why">makes sense: a crash can't unlock</div><div class="bot"><b>Mine</b>lease sized to the task, renewed while running</div></div>
      <div class="flip"><div class="top"><b>Laravel</b>any cache store</div><div class="why">makes sense: zero config</div><div class="bot"><b>Mine</b>a dedicated database or Redis store; other drivers fail at boot</div></div>
      <div class="flip"><div class="top"><b>Laravel</b>overlap &amp; one-server off</div><div class="why">makes sense: one server</div><div class="bot"><b>Mine</b>both on by default</div></div>
    </div>
    <h3 class="subhead">Level 1 (binding): swap it without my Scheduler</h3>
    <p class="lead" style="font-size:15px">Laravel's scheduler takes its two mutexes from the container if they're bound (<code>Schedule.php:152-158</code>, laravel/framework v13.44.1). So my Mutex can replace Laravel's without my Scheduler or Task classes. It's on by default here (<code>LOCK_BIND_LARAVEL_SCHEDULER</code>).</p>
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
    <div class="g2">
      <div class="cmpcol">
        <h4><span class="tag o">Contract</span> <code>App\Locking\Mutex</code> + <code>Lock</code></h4>
<pre>interface Mutex
{
    <span class="cm">// null = someone else holds it (not an error)</span>
    public function acquire(string $name,
                            int $ttlSeconds): ?Lock;

    <span class="cm">// acquire, run, always release; throws LockNotAcquired</span>
    public function synchronized(string $name, int $ttlSeconds,
                                 callable $callback): mixed;
}

interface Lock
{
    public function name(): string;
    public function expiresAt(): DateTimeImmutable;
    <span class="cm">// random token per acquire</span>
    public function owner(): string;
    <span class="cm">// extend the lease; throws LockLost</span>
    public function refresh(?int $ttlSeconds = null): void;
    <span class="cm">// never removes another owner's lock</span>
    public function release(): bool;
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
<span class="cm"># no table of my own: rows are written by Laravel's DatabaseLock</span>

<span class="cm"># anything else fails at boot, e.g. LOCK_STORE=file:</span>
<span class="er">Unsupported lock store [file]: Lock store must use
the database or redis cache driver; [Illuminate\Cache\FileStore] given.</span></pre>
      </div>
    </div>
  </div>
</section>

<!-- ============ IN THE CODE ============ -->
<section id="code">
  <div class="wrap">
    <div class="eyebrow">6 · In the code</div>
    <h2>Small core, thin adapters</h2>
    <p class="lead">The core has no Laravel imports (an architecture test enforces it). Laravel appears only in the adapters, so a crunz adapter would replace one folder.</p>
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
          <li><code>OwnedEventMutex</code> · <code>LockStoreSchedulingMutex</code><small>level 1: my Mutex bound into Laravel's own scheduler</small></li>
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
      <span><b>✓</b> one Mutex contract suite: in-memory, SQLite and PostgreSQL in CI; MySQL and Redis locally</span>
      <span><b>✓</b> architecture test: core without <code>Illuminate</code></span>
    </div>
  </div>
</section>

<!-- ============ LOCK LAB ============ -->
<section id="try">
  <div class="wrap" data-lab data-url="{{ route('demo.lab', ['scenario' => '__s__']) }}">
    <div class="eyebrow">7 · Try it</div>
    <h2>Lock lab: three ways, same locks <span class="pill live" style="vertical-align:middle">real {{ $lockStoreLabel }}</span></h2>
    <p class="lead">The same steps, three ways, on the same lock table: Laravel's scheduler mutex as it ships (<code>CacheEventMutex</code>, behind <code>withoutOverlapping()</code>), level 1 (my Mutex bound into Laravel's scheduler, one instance per process like real <code>schedule:run</code>s), and level 2 (my runner). Every outcome is the return value of a real lock call; every row is read back from the table.</p>

    <div class="toggle" data-lab-scenarios>
      <span class="on" data-scenario="stolen">The stolen lock</span>
      <span data-scenario="crashed">The crashed task</span>
    </div>
    <p class="labnote" data-lab-intro="stolen">A's lease runs out while it is still working; B takes over; then A finishes and releases. Lease {{ $leaseSeconds }} s on every side (<code>withoutOverlapping()</code>'s minimum is one minute, shortened so you don't wait; same code path).</p>
    <p class="labnote" data-lab-intro="crashed" hidden>A crashes while holding the lock (OOM, a killed container, a deploy). Laravel keeps its default 24 h lease, and so does the binding, which can't renew; my runner uses a {{ $leaseSeconds }} s lease that a running task would keep renewing. Laravel could use a short lease too, but then "The stolen lock" happens: renewal is what makes a short lease safe.</p>

    <div class="stepper" data-lab-stepper></div>

    <div class="lab lab3">
      <div class="labcol l">
        <h4 style="color:var(--lara)">Level 0: Laravel as it ships</h4>
        <div class="lablog" data-lab-log="laravel"><div class="empty">Press <b>Run the scenario</b>.</div></div>
        <div class="row-db" data-lab-row="laravel"><div class="hd">lock row</div>—</div>
        <div class="verdict" data-lab-verdict="laravel" hidden></div>
      </div>
      <div class="labcol b">
        <h4 style="color:var(--db)">Level 1 (binding)</h4>
        <div class="lablog" data-lab-log="bound"><div class="empty">Press <b>Run the scenario</b>.</div></div>
        <div class="row-db" data-lab-row="bound"><div class="hd">lock row</div>—</div>
        <div class="verdict" data-lab-verdict="bound" hidden></div>
      </div>
      <div class="labcol o">
        <h4 style="color:#047857">Level 2 (my runner)</h4>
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
    <div class="eyebrow">8 · Try it</div>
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
        <h4 style="color:#047857">My runner <small class="storelbl" data-race-store="ours"></small></h4>
        <div class="race2" data-race-hosts="ours">
          <div class="host idle"><h5>host A</h5><div class="line">waiting for the minute…</div></div>
          <div class="host idle"><h5>host B</h5><div class="line">waiting for the minute…</div></div>
        </div>
        <div class="store" data-race-verdict="ours" hidden></div>
      </div>
    </div>
    <p class="fine"><b>Store per server</b> gives Laravel the <code>array</code> cache, which lives inside each process, just like a <code>file</code> cache on separate containers. My runner is asked to boot with the <code>file</code> store and refuses. That's a config check, not a better lock: it catches local drivers, but it can't prove a store is shared (a <code>database</code> store on a per-container SQLite file would pass). These are processes, not machines; with a shared store the lock lives in the database, so servers race exactly the same way.</p>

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
    <div class="eyebrow">9 · Try it</div>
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
<section id="tradeoffs" style="background:#fff">
  <div class="wrap">
    <div class="eyebrow">10 · Trade-offs and recommendation</div>
    <h2>Where I'd push back, and what I'd recommend</h2>
    <div class="scale">
      <div class="verdictcard y"><h3>Mutex: when it's needed</h3><ul><li>Laravel's lock is fine for most apps: don't replace it by reflex</li><li>a frequent task that must not overlap, or a store you can't trust: level 1 (binding)</li><li>background tasks or long runs that need renewal: level 2 (my runner)</li><li>thin either way: Laravel's own atomic locks underneath, useful beyond the scheduler</li></ul></div>
      <div class="verdictcard m"><h3>Scheduler abstraction: only if the switch is real</h3><ul><li>paid for now, for a swap that may never come: more code, an API less expressive than Laravel's, one more layer to read and learn</li><li>the swap is free only within what both engines share; to use what one does better, the adapter (and often the contract) changes</li><li>the swap is already cheap without it: definitions live in <code>routes/console.php</code>, the work in Commands and Jobs</li><li><code>Task</code> earns its place through the lock, not the plain class: for crunz alone, Artisan commands would do (crunz can run <code>php artisan feed:import</code>)</li><li>pays off when modules register their own tasks, tasks are defined at runtime (per tenant), or the switch is decided</li></ul></div>
    </div>
    <div class="callout" style="margin-top:20px">
      <div class="ic">🧭</div>
      <div>
        <h4>Why the scheduler specifically</h4>
        <p>Your adapter policy makes sense where a library reaches deep into the app. The scheduler is a small surface that already sits at the edge, which makes it a weaker case. That's the only place I'd question it.</p>
      </div>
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
