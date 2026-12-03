<?php

namespace App\Tasks;

use App\Scheduling\Task;
use App\Scheduling\TaskContext;
use DateTimeZone;
use Illuminate\Support\Facades\DB;
use Psr\Clock\ClockInterface;

/**
 * Example task, and proof that the real scheduler runs where the app is deployed: every run leaves
 * a row the solution page lists. Every 15 minutes, so a scale-to-zero environment can sleep between.
 */
final class Heartbeat implements Task
{
    public const ID = 'heartbeat';

    public const CRON = '*/15 * * * *';

    public function __construct(private readonly ClockInterface $clock) {}

    public function run(TaskContext $context): void
    {
        $now = $this->clock->now();

        DB::table('heartbeats')->insert([
            'host' => (string) gethostname(),
            'slot' => ($context->scheduledFor() ?? $now)->setTimezone(new DateTimeZone('UTC')),   // a manual run records when it ran
            'created_at' => $now,
        ]);
    }
}
