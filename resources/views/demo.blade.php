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
        <div class="chip"><b>{{ $lockStoreLabel }}</b><small>table mutex_locks</small></div>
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
      <div class="flip"><div class="top"><b>Laravel</b>any cache store</div><div class="why">makes sense: zero config</div><div class="bot"><b>Ours</b>database or Redis only, else boot fails</div></div>
      <div class="flip"><div class="top"><b>Laravel</b>overlap &amp; one-server off</div><div class="why">makes sense: one server</div><div class="bot"><b>Ours</b>both on by default</div></div>
    </div>
  </div>
</section>

<!-- ============ LOCK LAB ============ -->
<section id="try">
  <div class="wrap" data-lab data-url="{{ route('demo.lab', ['scenario' => '__s__']) }}">
    <div class="eyebrow">5 · Try it</div>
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
    <div class="eyebrow">6 · Try it</div>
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
    <div class="eyebrow">7 · Try it</div>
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
    <div class="eyebrow">8 · Honest trade-offs</div>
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
