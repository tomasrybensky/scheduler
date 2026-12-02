<?php

namespace App\Demo\Tasks;

use App\Scheduling\Task;
use App\Scheduling\TaskContext;
use App\Scheduling\TaskRegistry;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Psr\Clock\ClockInterface;

/**
 * Proves the real scheduler runs on Laravel Cloud: every run leaves a row the demo page shows.
 * Scheduled every 15 minutes, so a scale-to-zero environment can still go to sleep in between.
 */
final class Heartbeat implements Task
{
    public const ID = 'demo.heartbeat';

    public const CRON = '*/15 * * * *';

    public function __construct(
        private readonly TaskRegistry $registry,
        private readonly ClockInterface $clock,
    ) {}

    public function run(TaskContext $context): void
    {
        $now = $this->clock->now();

        DB::table('demo_runs')->insert([
            'kind' => 'heartbeat',
            'run_id' => (string) Str::uuid(),
            'host' => (string) gethostname(),
            'slot' => $this->registry->get($context->taskId())->dueTimeAt($now)->setTimezone(new \DateTimeZone('UTC')),
            'result' => 'Succeeded',
            'created_at' => $now,
            'updated_at' => $now,
        ]);
    }
}
