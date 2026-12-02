<?php

namespace App\Demo;

use App\Locking\Laravel\LockingServiceProvider;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Process\ProcessResult;
use Illuminate\Process\Pool;
use Illuminate\Support\Facades\Process;
use InvalidArgumentException;
use RuntimeException;

use function Illuminate\Support\php_binary;

/**
 * "Two servers, one minute": starts real processes, host A and host B, that fire the same minute.
 *
 *  - ours:    `scheduler:run-task demo.race --scheduled`, our runner and slot lock;
 *  - Laravel: `demo:laravel-one-server`, Laravel's own CacheSchedulingMutex (onOneServer()).
 *
 * With a shared store both sides run once. With a store per server (Laravel on the array store,
 * which lives inside each process) Laravel runs on both hosts, and ours refuses to boot.
 */
final class Race
{
    public const MODES = ['shared', 'per-server'];

    /**
     * @param  array<string, string>  $env  extra environment for the child processes (tests point them at a shared database)
     */
    public function __construct(private readonly array $env = []) {}

    /**
     * @return array<string, mixed>
     */
    public function run(string $mode, string $runId): array
    {
        if (! in_array($mode, self::MODES, true)) {
            throw new InvalidArgumentException("Unknown mode [{$mode}].");
        }

        $prefix = "demo:{$runId}:";
        $time = CarbonImmutable::now(); // one minute for both hosts, as one cron tick would give them
        $laravelStore = $mode === 'shared' ? (string) config('locking.store') : 'array';
        $laravelCommand = [
            php_binary(), 'artisan', 'demo:laravel-one-server',
            '--store='.$laravelStore,
            '--time='.$time->getTimestamp(),
            '--name='.$prefix.'laravel-race',
        ];
        $oursCommand = [php_binary(), 'artisan', 'scheduler:run-task', 'demo.race', '--scheduled'];
        $env = $this->env + ['DEMO_LOCK_PREFIX' => $prefix];
        $runOurs = $mode === 'shared';

        $pool = Process::pool(function (Pool $pool) use ($laravelCommand, $oursCommand, $env, $runOurs): void {
            $pool->as('laravel-a')->path(base_path())->env($env)->timeout(30)->command($laravelCommand);
            $pool->as('laravel-b')->path(base_path())->env($env)->timeout(30)->command($laravelCommand);

            if ($runOurs) {
                $pool->as('ours-a')->path(base_path())->env($env)->timeout(30)->command($oursCommand);
                $pool->as('ours-b')->path(base_path())->env($env)->timeout(30)->command($oursCommand);
            }
        })->start()->wait()->collect();

        $result = static fn (string $name): ProcessResult => $pool->get($name) ?? throw new RuntimeException("Process [{$name}] did not run.");

        return [
            'mode' => $mode,
            'minute' => $time->format('H:i'),
            'laravel' => [
                'store' => $laravelStore,
                'hosts' => [
                    'A' => $this->laravelHost($result('laravel-a')->output(), $result('laravel-a')->errorOutput()),
                    'B' => $this->laravelHost($result('laravel-b')->output(), $result('laravel-b')->errorOutput()),
                ],
            ],
            'ours' => $runOurs
                ? [
                    'store' => (string) config('locking.store'),
                    'hosts' => [
                        'A' => $this->ourHost($result('ours-a')->output(), $result('ours-a')->errorOutput(), $result('ours-a')->exitCode()),
                        'B' => $this->ourHost($result('ours-b')->output(), $result('ours-b')->errorOutput(), $result('ours-b')->exitCode()),
                    ],
                ]
                : ['store' => 'file', 'bootError' => $this->bootErrorFor('file')],
        ];
    }

    /**
     * @return array{result: string, lines: list<string>}
     */
    private function laravelHost(string $stdout, string $stderr): array
    {
        /** @var array{acquired?: bool, key?: string, store?: string}|null $decoded */
        $decoded = json_decode(trim($stdout), true);

        if (! is_array($decoded) || ! isset($decoded['acquired'], $decoded['key'], $decoded['store'])) {
            return ['result' => 'Failed', 'lines' => self::lines($stderr.$stdout)];
        }

        return [
            'result' => $decoded['acquired'] ? 'ran' : 'skipped',
            'lines' => [
                "onOneServer key {$decoded['key']}",
                $decoded['acquired']
                    ? "added to the {$decoded['store']} store: this host runs the task"
                    : "already in the {$decoded['store']} store: another host has it",
            ],
        ];
    }

    /**
     * @return array{result: string, lines: list<string>}
     */
    private function ourHost(string $stdout, string $stderr, ?int $exitCode): array
    {
        $result = match (true) {
            $exitCode !== 0 => 'Failed',
            str_contains($stdout, 'succeeded') => 'Succeeded',
            str_contains($stdout, 'Skipped') => 'Skipped',
            default => 'Failed',
        };

        return ['result' => $result, 'lines' => self::lines($stderr)];
    }

    /**
     * The exact error a misconfigured app gets when the lock store is per server.
     */
    private function bootErrorFor(string $store): string
    {
        try {
            LockingServiceProvider::mutexForStore($store);
        } catch (InvalidArgumentException $e) {
            return $e->getMessage();
        }

        return 'No error: the store was accepted.';
    }

    /**
     * Log lines without Monolog's date and environment prefix or the JSON context.
     *
     * @return list<string>
     */
    private static function lines(string $output): array
    {
        $lines = [];

        foreach (preg_split('/\R/', trim($output)) ?: [] as $line) {
            $line = (string) preg_replace('/^\[[^\]]+\]\s+\w+\.(\w+):\s*/', '$1 ', $line);
            $line = (string) preg_replace('/\s+\{.*\}\s*(\[\])?$/', '', $line);

            if (trim($line) !== '') {
                $lines[] = trim($line);
            }
        }

        return $lines;
    }
}
