<?php

namespace App\Demo\Tasks;

use App\Demo\DemoRun;
use App\Demo\LockRows;
use App\Scheduling\Task;
use App\Scheduling\TaskContext;
use Illuminate\Support\Facades\DB;

/**
 * Demo task for "run it twice": ten seconds of work on a three-second lease, renewed every second.
 * Writes its progress and the lock row's current expiry, so the page can draw the lease moving.
 */
final class SlowTask implements Task
{
    public const SECONDS = 10;

    public function __construct(
        private readonly DemoRun $run,
        private readonly LockRows $rows,
    ) {}

    public function run(TaskContext $context): void
    {
        for ($second = 1; $second <= self::SECONDS; $second++) {
            sleep(1);
            $context->refreshLock();

            DB::table('demo_runs')->where('run_id', $this->run->id)->update([
                'progress' => $second,
                'lease_expires_at' => $this->rows->find($this->run->lockPrefix.'task:'.$context->taskId())['expiresAt'] ?? null,
                'updated_at' => now(),
            ]);
        }
    }
}
