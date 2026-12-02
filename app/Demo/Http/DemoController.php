<?php

namespace App\Demo\Http;

use App\Demo\DemoRun;
use App\Demo\DemoServiceProvider;
use App\Demo\LockLab;
use App\Demo\PrefixedMutex;
use App\Demo\Race;
use App\Demo\Tasks\Heartbeat;
use App\Demo\Tasks\SlowTask;
use App\Locking\Mutex;
use App\Scheduling\TaskRegistry;
use App\Scheduling\TaskRunner;
use Carbon\CarbonImmutable;
use Cron\CronExpression;
use Illuminate\Contracts\View\View;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Psr\Clock\ClockInterface;
use Psr\Log\LoggerInterface;

use function Illuminate\Support\defer;

class DemoController
{
    public function index(): View
    {
        $heartbeats = DB::table('demo_runs')
            ->where('kind', 'heartbeat')
            ->latest('id')
            ->limit(8)
            ->get(['host', 'slot', 'result', 'created_at'])
            ->reverse()
            ->values();

        return view('demo', [
            'heartbeats' => $heartbeats,
            'nextHeartbeat' => CarbonImmutable::instance((new CronExpression(Heartbeat::CRON))->getNextRunDate('now', 0, false, config('app.timezone'))),
            'leaseSeconds' => LockLab::LEASE_SECONDS,
            'slowSeconds' => SlowTask::SECONDS,
            'repoUrl' => 'https://github.com/tomasrybensky/scheduler',
            'lockStoreLabel' => self::lockStoreLabel(),
        ]);
    }

    public function lab(string $scenario, LockLab $lab): JsonResponse
    {
        abort_unless(in_array($scenario, LockLab::SCENARIOS, true), 404);

        return response()->json($lab->run($scenario, self::newId()));
    }

    public function race(Request $request, Race $race): JsonResponse
    {
        $mode = (string) $request->input('mode', 'shared');
        abort_unless(in_array($mode, Race::MODES, true), 422);

        return response()->json($race->run($mode, self::newId()));
    }

    /**
     * Starts demo.slow after the response, under this visitor's own lock prefix: a second click
     * while it runs collides with your own run, never with someone else's.
     */
    public function startSlow(Request $request): JsonResponse
    {
        $runId = self::newId();
        $session = self::sessionKey($request);
        $prefix = "demo:s:{$session}:";

        DB::table('demo_runs')->insert([
            'kind' => 'slow',
            'run_id' => $runId,
            'session' => $session,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        defer(static function () use ($runId, $prefix): void {
            set_time_limit(SlowTask::SECONDS * 3);
            app()->instance(DemoRun::class, new DemoRun($runId, $prefix));

            $runner = new TaskRunner(
                app(TaskRegistry::class),
                new PrefixedMutex(app(Mutex::class), $prefix),
                app(),
                app(LoggerInterface::class),
                app(ClockInterface::class),
            );

            $result = $runner->runManually(DemoServiceProvider::SLOW_TASK);

            DB::table('demo_runs')->where('run_id', $runId)->update(['result' => $result->name, 'updated_at' => now()]);
        });

        return response()->json(['runId' => $runId, 'seconds' => SlowTask::SECONDS]);
    }

    public function showSlow(Request $request, string $runId): JsonResponse
    {
        $run = DB::table('demo_runs')
            ->where('kind', 'slow')
            ->where('run_id', $runId)
            ->where('session', self::sessionKey($request))
            ->first(['progress', 'lease_expires_at', 'result']);

        abort_if($run === null, 404);

        return response()->json([
            'progress' => (int) $run->progress,
            'seconds' => SlowTask::SECONDS,
            'leaseExpiresAt' => $run->lease_expires_at,
            'result' => $run->result,
            'now' => now()->toIso8601String(),
        ]);
    }

    /**
     * "Postgres", "MySQL", "SQLite" or "Redis": what the lock store really is, for the page's labels.
     */
    private static function lockStoreLabel(): string
    {
        $store = config('cache.stores.'.config('locking.store'));
        $driver = is_array($store) ? ($store['driver'] ?? '') : '';

        if ($driver !== 'database') {
            return ucfirst((string) $driver);
        }

        $connection = $store['lock_connection'] ?? $store['connection'] ?? config('database.default');

        return match (config("database.connections.{$connection}.driver")) {
            'pgsql' => 'Postgres',
            'mysql', 'mariadb' => 'MySQL',
            'sqlite' => 'SQLite',
            default => 'database',
        };
    }

    private static function newId(): string
    {
        return Str::lower(Str::random(12));
    }

    private static function sessionKey(Request $request): string
    {
        return substr(hash('sha256', $request->session()->getId()), 0, 16);
    }
}
