<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="csrf-token" content="{{ csrf_token() }}">
    <title>Scheduler &amp; Mutex for Laravel</title>
    <link rel="icon" href="/favicon.svg" type="image/svg+xml">
    <meta name="description" content="Scheduler and Mutex interfaces that don't tie the app to Laravel, with a working Laravel implementation, proven against Laravel's own classes.">
    @vite(['resources/css/solution.css', 'resources/js/solution.js'])
</head>
<body>
<!-- ============ HERO ============ -->

<section class="hero">
  <div class="wrap">
    <div>
      <h1>Scheduler &amp; Mutex: scheduling in Laravel <em>without being tied to it</em>.</h1>
      <p>My solution to the brief: interfaces for a scheduler you can switch from Laravel to crunz, and my own mutex contract, with a working implementation on Laravel. Laravel decides <i>when</i> a task is due; my runner decides <i>how</i> it runs: under a short lease that the task renews while it works, released only by its owner.</p>
      <div class="meta">Tomáš Rybenský · December 2026 · PHP 8.3+, Laravel 13, PostgreSQL</div>
      <a class="btn go" href="#brief">How I read the brief ↓</a>
      <a class="btn ghost" href="#behaviour">See it side by side</a>
      <a class="btn ghost" href="{{ $repoUrl }}">Source on GitHub</a>
    </div>
    <div class="glance">
      <h6>What's delivered · where to start in the code</h6>
      <ul>
        <li><span class="ck">✓</span><div><b>Typed interfaces</b><small><code>Scheduler</code>, <code>Task</code>, <code>ScheduleOptions</code> · <code>Mutex</code>, <code>Lock</code> in <code>app/Scheduling</code>, <code>app/Locking</code>; no Laravel imports (architecture test)</small></div></li>
        <li><span class="ck">✓</span><div><b>Working Laravel implementation</b><small>Laravel decides <i>when</i>; <code>TaskRunner</code> takes the locks and runs the task; adapters in the <code>…/Laravel</code> folders</small></div></li>
        <li><span class="ck">✓</span><div><b>My own mutex contract</b><small>owner-checked release and lease renewal, on Laravel's atomic locks</small></div></li>
        <li><span class="ck">✓</span><div><b>Tests and checks</b><small>Pest, PHPStan level 7; the lock contract on SQLite, PostgreSQL and Redis in CI, MySQL locally</small></div></li>
      </ul>
    </div>
  </div>
</section>

<!-- ============ SUMMARY ============ -->
<section class="summary">
  <div class="wrap">
    <nav class="toc">
      <a href="#brief">1 Brief</a><a href="#problem">2 Problem</a><a href="#built">3 What I built</a><a href="#scheduler">4 Scheduler</a><a href="#mutex">5 Mutex</a><a href="#behaviour">6 Side by side</a><a href="#tradeoffs">7 Trade-offs</a>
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

  </div>
</section>

<!-- ============ PROBLEM ============ -->
<section id="problem">
  <div class="wrap">
    <div class="eyebrow">2 · The problem</div>
    <h2>Laravel's scheduler is fine, until a long task must not overlap</h2>

    <div class="fair">
      <svg class="logo" viewBox="0 0 24 24" role="img" aria-label="Laravel"><path fill="currentColor" d="M23.642 5.43a.364.364 0 01.014.1v5.149c0 .135-.073.26-.189.326l-4.323 2.49v4.934a.378.378 0 01-.188.326L9.93 23.949a.316.316 0 01-.066.027c-.008.002-.016.008-.024.01a.348.348 0 01-.192 0c-.011-.002-.02-.008-.03-.012-.02-.008-.042-.014-.062-.025L.533 18.755a.376.376 0 01-.189-.326V2.974c0-.033.005-.066.014-.098.003-.012.01-.02.014-.032a.369.369 0 01.023-.058c.004-.013.015-.022.023-.033l.033-.045c.012-.01.025-.018.037-.027.014-.012.027-.024.041-.034H.53L5.043.05a.375.375 0 01.375 0L9.93 2.647h.002c.015.01.027.021.04.033l.038.027c.013.014.02.03.033.045.008.011.02.021.025.033.01.02.017.038.024.058.003.011.01.021.013.032.01.031.014.064.014.098v9.652l3.76-2.164V5.527c0-.033.004-.066.013-.098.003-.01.01-.02.013-.032a.487.487 0 01.024-.059c.007-.012.018-.02.025-.033.012-.015.021-.03.033-.043.012-.012.025-.02.037-.028.014-.01.026-.023.041-.032h.001l4.513-2.598a.375.375 0 01.375 0l4.513 2.598c.016.01.027.021.042.031.012.01.025.018.036.028.013.014.022.03.034.044.008.012.019.021.024.033.011.02.018.04.024.06.006.01.012.021.015.032zm-.74 5.032V6.179l-1.578.908-2.182 1.256v4.283zm-4.51 7.75v-4.287l-2.147 1.225-6.126 3.498v4.325zM1.093 3.624v14.588l8.273 4.761v-4.325l-4.322-2.445-.002-.003H5.04c-.014-.01-.025-.021-.04-.031-.011-.01-.024-.018-.035-.027l-.001-.002c-.013-.012-.021-.025-.031-.04-.01-.011-.021-.022-.028-.036h-.002c-.008-.014-.013-.031-.02-.047-.006-.016-.014-.027-.018-.043a.49.49 0 01-.008-.057c-.002-.014-.006-.027-.006-.041V5.789l-2.18-1.257zM5.23.81L1.47 2.974l3.76 2.164 3.758-2.164zm1.956 13.505l2.182-1.256V3.624l-1.58.91-2.182 1.255v9.435zm11.581-10.95l-3.76 2.163 3.76 2.163 3.759-2.164zm-.376 4.978L16.21 7.087 14.63 6.18v4.283l2.182 1.256 1.58.908zm-8.65 9.654l5.514-3.148 2.756-1.572-3.757-2.163-4.323 2.489-3.941 2.27z"/></svg>
      <div><b>For most apps, Laravel's scheduler just works:</b> one server, or several with a shared cache, and tasks that finish well before their next run. <code>onOneServer()</code> works too (every server computes the same minute key), and locks are kept apart from cached data, so only <code>cache:clear --locks</code> removes them. And often the scheduler isn't the issue at all, because the work is queued: the scheduler only dispatches it, and the worker kills a job at <code>--timeout</code>, so a slow job can't run twice. One problem remains there: a killed worker's lock stays until it expires.</div>
    </div>

    <p class="lead" style="margin-top:22px;font-size:16px"><b>Where it goes wrong: long tasks.</b> A task the scheduler runs itself (a command or closure) has no timeout, only <code>withoutOverlapping()</code>'s lease, and no lease length is right:</p>
    <div class="dilemma">
      <div class="short">
        <span class="tag l">TTL too short</span>
        <h3>A slow run outlives its lock</h3>
        <div class="tl" style="margin-top:12px">
          <div class="row"><span class="lbl" style="color:var(--a)">A</span><div class="track"><div class="bar" style="left:0;width:70%;background:var(--a)"></div><div class="lockline" style="left:0;width:40%;background:#93c5fd"></div></div></div>
          <div class="row"><span class="lbl" style="color:var(--b)">B</span><div class="track"><div class="bar" style="left:42%;width:58%;background:var(--b)"></div></div></div>
        </div>
        <div class="axis"><span>lock expires</span><span>A still running</span></div>
        <p style="margin-top:8px">The lock expires and B starts next to A: <b>two runs at once</b>. Then A's finish deletes B's lock (release by key), so a third can join.</p>
      </div>
      <div>
        <span class="tag l">TTL too long (default: 24 h)</span>
        <h3>One crash blocks the task for a day</h3>
        <div class="tl" style="margin-top:12px">
          <div class="row"><span class="lbl" style="color:var(--a)" title="crash"><svg class="hi sm" xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24" stroke-width="1.5" stroke="currentColor" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" d="m3.75 13.5 10.5-11.25L12 10.5h8.25L9.75 21.75 12 13.5H3.75Z"/></svg></span><div class="track"><div class="bar" style="left:0;width:5%;background:var(--a)"></div><div class="bar" style="left:5%;width:95%;background:repeating-linear-gradient(45deg,#fecaca 0 6px,#fee2e2 6px 12px)"></div></div></div>
        </div>
        <div class="axis"><span>crash</span><span>288 runs of an every-5-min task skipped</span><span>+24 h</span></div>
        <p style="margin-top:8px">OOM, a killed container, a deploy: nothing releases the lock until the TTL, or <code>schedule:clear-cache</code> by hand.</p>
      </div>
      <div class="knob">
        <div class="slider"><span style="left:22%"></span><span style="left:76%"></span></div>
        <div class="sliderlbl"><span>◀ short TTL: overlaps</span><span><b style="color:var(--ink)">no lease is right for a long, variable task</b></span><span>long TTL: stuck after a crash ▶</span></div>
        <div class="escape"><span class="tag o">My answer</span> a short lease <b>+</b> renewed while running (no overlap) <b>+</b> released only by its owner (no cascade) removes the trade-off.</div>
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
    <div class="swap">Swap the engine? <span class="chip" style="background:var(--lara-bg)">Laravel</span> ⇄ <span class="chip" style="background:#f1f5f9">crunz</span> only the red box changes, for features both engines support. Tasks, runner and locks stay. (The crunz adapter isn&rsquo;t built.)</div>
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
<span class="cm">// TaskContext: taskId(), scheduledFor(): ?DateTimeImmutable (null = run by hand),</span>
<span class="cm">//              refreshLock(?int $ttlSeconds = null), throws LockLost</span></pre>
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
        <h4><span class="tag o">Mine</span> a <code>Task</code>, run by my runner</h4>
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
    <div class="callout" style="margin-top:20px">
      <div class="ic"><svg class="hi" xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24" stroke-width="1.5" stroke="currentColor" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" d="m7.875 14.25 1.214 1.942a2.25 2.25 0 0 0 1.908 1.058h2.006c.776 0 1.497-.4 1.908-1.058l1.214-1.942M2.41 9h4.636a2.25 2.25 0 0 1 1.872 1.002l.164.246a2.25 2.25 0 0 0 1.872 1.002h2.092a2.25 2.25 0 0 0 1.872-1.002l.164-.246A2.25 2.25 0 0 1 16.954 9h4.636M2.41 9a2.25 2.25 0 0 0-.16.832V12a2.25 2.25 0 0 0 2.25 2.25h15A2.25 2.25 0 0 0 21.75 12V9.832c0-.287-.055-.57-.16-.832M2.41 9a2.25 2.25 0 0 1 .382-.632l3.285-3.832a2.25 2.25 0 0 1 1.708-.786h8.43c.657 0 1.281.287 1.709.786l3.284 3.832c.163.19.291.404.382.632M4.5 20.25h15A2.25 2.25 0 0 0 21.75 18v-2.625c0-.621-.504-1.125-1.125-1.125H3.375c-.621 0-1.125.504-1.125 1.125V18a2.25 2.25 0 0 0 2.25 2.25Z"/></svg></div>
      <div>
        <h4>Tasks, commands and queued work</h4>
        <p><b><code>TaskTarget</code></b> is the native unit: it renews its lease and knows its <code>scheduledFor()</code>. <b><code>CommandTarget</code></b> is the bridge for existing Artisan commands and binaries, so they don't need rewriting; it gets the lease only.</p>
        <p style="margin-top:8px"><b>A <code>Task</code> isn't a queue job.</b> Laravel queues scheduled work with <code>Schedule::job()</code> (retries, <code>failed_jobs</code>, Horizon); a <code>Task</code> runs in its own process. Queueing stays out of <code>Scheduler</code> because crunz has no queue. Today a task can just dispatch a job: the slot lock gives one dispatch per slot, and the worker prevents overlap (<code>WithoutOverlapping</code>, or my <code>Mutex</code> inside the job). A <code>QueuedTask</code> marker could hand scheduled tasks to a queue; it should be built on your queue adapter, not next to it.</p>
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
        <p class="panehint">Existing Artisan commands or binaries, as an argv list: no shell, no quoting issues. A non-zero exit is a failure. A command can't call <code>refreshLock()</code>, so it gets the lease only: size <code>lockTtlSeconds</code> to its longest run, or make it a <code>Task</code> if it's frequent and must not overlap.</p>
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
        <div class="proc"><span class="pbox">schedule:run</span> → <span class="key"><svg class="hi xs" xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24" stroke-width="1.5" stroke="currentColor" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" d="M16.5 10.5V6.75a4.5 4.5 0 1 0-9 0v3.75m-.75 11.25h10.5a2.25 2.25 0 0 0 2.25-2.25v-6.75a2.25 2.25 0 0 0-2.25-2.25H6.75a2.25 2.25 0 0 0-2.25 2.25v6.75a2.25 2.25 0 0 0 2.25 2.25Z"/></svg>acquire · lock object thrown away</span></div>
        <div class="proc"><span class="pbox">foreground</span> same process → <span class="key" style="border-color:var(--lara);color:var(--lara)"><svg class="hi xs" xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24" stroke-width="1.5" stroke="currentColor" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" d="M13.5 10.5V6.75a4.5 4.5 0 1 1 9 0v3.75M3.75 21.75h10.5a2.25 2.25 0 0 0 2.25-2.25v-6.75a2.25 2.25 0 0 0-2.25-2.25H3.75a2.25 2.25 0 0 0-2.25 2.25v6.75a2.25 2.25 0 0 0 2.25 2.25Z"/></svg>new object, forceRelease(key)</span></div>
        <div class="proc"><span class="pbox">background</span> <code>schedule:finish</code> → <span class="key" style="border-color:var(--lara);color:var(--lara)"><svg class="hi xs" xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24" stroke-width="1.5" stroke="currentColor" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" d="M13.5 10.5V6.75a4.5 4.5 0 1 1 9 0v3.75M3.75 21.75h10.5a2.25 2.25 0 0 0 2.25-2.25v-6.75a2.25 2.25 0 0 0-2.25-2.25H3.75a2.25 2.25 0 0 0-2.25 2.25v6.75a2.25 2.25 0 0 0 2.25 2.25Z"/></svg>forceRelease(key)</span></div>
        <p style="font-size:13px;color:var(--ink2);margin-top:8px">Without the owner, release deletes <i>whatever</i> sits under the key (<code>CacheEventMutex.php:80-85</code>). A dead process is freed only by the lease, hence the 24 h default.</p>
      </div>
      <div class="card" style="border-color:#a7f3d0">
        <h4 style="color:#047857;margin-bottom:10px">My runner</h4>
        <div class="proc"><span class="pbox">scheduler:run-task</span> → <span class="key" style="border-color:var(--ours)"><svg class="hi xs" xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24" stroke-width="1.5" stroke="currentColor" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" d="M16.5 10.5V6.75a4.5 4.5 0 1 0-9 0v3.75m-.75 11.25h10.5a2.25 2.25 0 0 0 2.25-2.25v-6.75a2.25 2.25 0 0 0-2.25-2.25H6.75a2.25 2.25 0 0 0-2.25 2.25v6.75a2.25 2.25 0 0 0 2.25 2.25Z"/></svg>acquire → Lock handle (owner 9f3c…)</span></div>
        <div class="proc"><span class="pbox">same process</span> runs the task, <code>refreshLock()</code> renews</div>
        <div class="proc"><span class="pbox">same process</span> → <span class="key" style="border-color:var(--ours);color:#047857"><svg class="hi xs" xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24" stroke-width="1.5" stroke="currentColor" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" d="M13.5 10.5V6.75a4.5 4.5 0 1 1 9 0v3.75M3.75 21.75h10.5a2.25 2.25 0 0 0 2.25-2.25v-6.75a2.25 2.25 0 0 0-2.25-2.25H3.75a2.25 2.25 0 0 0-2.25 2.25v6.75a2.25 2.25 0 0 0 2.25 2.25Z"/></svg>$lock->release() · only if still mine</span></div>
        <p style="font-size:13px;color:var(--ink2);margin-top:8px">One process acquires and releases through the same handle, so a short lease is safe: a crash costs minutes, not a day. Background tasks are fine too: each task runs inside its own <code>scheduler:run-task</code> process, which takes, holds and releases its own locks; the Laravel event that spawns it has no <code>withoutOverlapping()</code>, so <code>schedule:finish</code> has nothing to release.</p>
      </div>
    </div>

    <div class="callout" style="margin-top:20px">
      <div class="ic"><svg class="hi" xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24" stroke-width="1.5" stroke="currentColor" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" d="M12 6v6h4.5m4.5 0a9 9 0 1 1-18 0 9 9 0 0 1 18 0Z"/></svg></div>
      <div>
        <h4>Where renewal stops</h4>
        <p>Renewal is done by the task: it calls <code>refreshLock()</code> between chunks of work. Nothing renews the lease while a single step runs. That's deliberate: a timer signal is delayed during blocking I/O, and a separate process would keep a hung task's lock alive. So size the lease to the <b>longest gap between refreshes</b>, not the whole run (e.g. 60 s for batches of about 10 s), and above any single step that can't be split. If a step still stalls past the lease, the next run can start, and the stalled one stops at its next refresh (<code>LockLost</code>). A <code>CommandTarget</code> can't renew at all: it gets the lease only, like Laravel.</p>
      </div>
    </div>
    <p class="fine" style="margin-top:16px"><b>An alternative I tried and dropped:</b> binding my Mutex into Laravel's own scheduler (it picks up a bound <code>EventMutex</code>, <code>Schedule.php:152</code>). It only stops the cascade, a late run deleting the next run's lock; the overlap itself needs renewal, which <code>EventMutex</code> can't do. <code>onOneServer()</code> already works with a shared cache.</p>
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
<section id="behaviour">
  <div class="wrap">
    <div class="eyebrow">6 · Side by side</div>
    <h2>Laravel and my runner, side by side</h2>
    <p class="lead">The same situations on both, for a task that runs every 5 minutes. My runner uses a 60 s lease, renewed after each batch.</p>

    <h3 class="subhead">A run outlives its lease</h3>
    <div class="trace">
      <table>
        <thead><tr><th>Step</th><th class="l">Laravel <code>withoutOverlapping()</code></th><th class="o">My runner</th></tr></thead>
        <tbody>
          <tr><td><span class="actor-tag" style="background:var(--a)">A</span> takes the lock</td><td>acquired</td><td>acquired, owner <code>59bcdf…</code></td></tr>
          <tr><td>A's lease runs out while A still works</td><td class="mid">any run longer than its lease: nothing renews it</td><td class="mid">only if A stalls between two refreshes (a frozen query)</td></tr>
          <tr><td><span class="actor-tag" style="background:var(--b)">B</span> is due</td><td class="bad">acquired: <b>A and B run at once</b></td><td class="bad">acquired: A and B overlap until A's next <code>refreshLock()</code> throws <code>LockLost</code> and A stops</td></tr>
          <tr><td><span class="actor-tag" style="background:var(--a)">A</span> ends, releases</td><td class="bad">A finishes · <code>forceRelease()</code>: deleted B's lock</td><td class="good">A stopped by <code>LockLost</code> · <code>release()</code> returned false: B's lock kept</td></tr>
          <tr><td><span class="actor-tag" style="background:var(--c)">C</span> is due, B still runs</td><td class="bad">acquired: C joins B</td><td class="good">null: skipped</td></tr>
        </tbody>
      </table>
    </div>
    <p class="fine">The overlap is the real failure; the stolen lock only makes it worse. Laravel reaches it with any slow run, my runner only when a task stops renewing, and then it stops the task.</p>

    <h3 class="subhead">The crashed task</h3>
    <div class="trace">
      <table>
        <thead><tr><th>Step</th><th class="l">Laravel</th><th class="o">My runner</th></tr></thead>
        <tbody>
          <tr><td><span class="actor-tag" style="background:var(--a)">A</span> takes the lock</td><td>lease 24 h (the default)</td><td>lease 60 s, renewed after each batch</td></tr>
          <tr><td><span class="actor-tag" style="background:var(--a)">A</span> crashes</td><td colspan="2" class="mid">nobody releases the lock</td></tr>
          <tr><td><span class="actor-tag" style="background:var(--b)">B</span> is due 5 min later</td><td class="bad">blocked for 24 h: 288 runs skipped</td><td class="good">acquired: the lease ended 60 s after the crash</td></tr>
        </tbody>
      </table>
    </div>
    <p class="fine">Laravel could use a short lease too, but then any slow run overlaps the next one: renewal is what makes a short lease safe.</p>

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
    <p class="fine">With a shared store Laravel is right too. The boot check catches local drivers, but it can't prove a store is shared: that stays an infrastructure assumption.</p>

    <h3 class="subhead">Run it twice</h3>
    <div class="trace">
      <table>
        <tbody>
          <tr><td><span class="actor-tag" style="background:var(--a)">1</span> run 1 starts</td><td>12 min of work on a 60 s lease, <code>refreshLock()</code> after each batch (about 10 s)</td></tr>
          <tr><td><span class="actor-tag" style="background:var(--b)">2</span> run 2, due 5 min in, run 1 still working</td><td class="good"><i>Skipped: the previous run is still in progress</i></td></tr>
          <tr><td><span class="actor-tag" style="background:var(--a)">1</span> run 1 ends at 12 min</td><td class="good"><b>Succeeded</b>, lock released; the next slot runs normally</td></tr>
        </tbody>
      </table>
    </div>

    <div class="feed">
      <h5><span class="pill live">live</span> On Laravel Cloud: the scheduler's own heartbeat task, every 15 minutes</h5>
      <div class="ticks">
        @foreach ($heartbeats as $beat)
          <div class="tick" title="{{ $beat->host }}"><i></i>{{ $beat->slot->setTimezone(config('app.timezone'))->format('H:i') }}</div>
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
    <h2>My stance, and what I'd recommend</h2>
    <h3 class="subhead" style="margin-top:8px">Replace the mutex only when it's needed</h3>
    <div class="ladder two">
      <div class="rung r1">
        <h4>Laravel as it ships</h4>
        <p>Fine with a shared cache and tasks that finish well before their next run. Queued jobs too: <code>--timeout</code> below <code>retry_after</code> stops a slow job instead of running it twice.</p>
        <div class="cost">cost: nothing</div>
      </div>
      <div class="rung r3">
        <h4>My runner: Scheduler, runner and Task</h4>
        <p>For frequent or long tasks that must not overlap: a short lease renewed while running, released only by its owner, also for background tasks. It's what the brief asks for, and the engine can change.</p>
        <div class="cost">cost: a new API, Laravel extras re-exposed by hand</div>
      </div>
    </div>
    <h3 class="subhead">Where I'd push back</h3>
    <p class="lead">An adapter pays off when a swap is likely, several implementations exist, or a library leaks into many places. Otherwise it's cost paid now for a maybe-later. For the scheduler, none of the three holds yet: the swap is a maybe, there's one implementation, and scheduling already lives in one file.</p>
    <div class="scale">
      <div class="verdictcard y"><h3>Mutex: when it's needed</h3><ul><li>Laravel's lock is fine for most apps: don't replace it by reflex</li><li>frequent or long tasks that must not overlap: renewal is the part Laravel lacks</li><li>the cascade (a late run deleting the next lock) is second-order; the overlap is the failure</li><li>thin: Laravel's own atomic locks underneath, useful beyond the scheduler</li></ul></div>
      <div class="verdictcard m"><h3>Scheduler abstraction: only if the switch is real</h3><ul><li>paid for now, for a swap that may never come: more code, an API less expressive than Laravel's, one more layer to learn</li><li>the swap is free only within what both engines share; to use what one does better, the adapter (and often the contract) changes</li><li>the swap is already cheap without it: definitions live in <code>routes/console.php</code>, the work in Commands and Jobs</li><li><code>Task</code> earns its place through the lock, not the plain class: crunz alone could run <code>php artisan feed:import</code></li><li>pays off when modules register their own tasks, tasks are defined at runtime (per tenant), or the switch is decided</li></ul></div>
    </div>
    <div class="recommend">
      <h3>My recommendation</h3>
      <p>Keep Laravel's scheduler with a shared cache for most tasks. Use my Mutex with renewal for frequent or long tasks that must not overlap: inside the task or job, or by registering just those tasks through my Scheduler (the rest stay on <code>Schedule::</code>). Take the full Scheduler abstraction only if the move to crunz is decided.</p>
    </div>
  </div>
</section>

<footer>Scheduler &amp; Mutex for Laravel · <a href="{{ $repoUrl }}">GitHub</a> · <a href="{{ $repoUrl }}#readme">README</a></footer>
</body>
</html>
