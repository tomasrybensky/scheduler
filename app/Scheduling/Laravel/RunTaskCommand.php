<?php

namespace App\Scheduling\Laravel;

use App\Scheduling\Exceptions\UnknownTask;
use App\Scheduling\TaskResult;
use App\Scheduling\TaskRunner;
use Illuminate\Console\Command;

class RunTaskCommand extends Command
{
    public const NAME = 'scheduler:run-task';

    /**
     * @var string
     */
    protected $signature = self::NAME.'
        {id : The id of a registered task}
        {--scheduled : Triggered by the scheduler: also claims the one-server slot}';

    /**
     * @var string
     */
    protected $description = 'Run one registered task under its locks (manual runs skip the one-server slot lock)';

    public function handle(TaskRunner $runner): int
    {
        $taskId = (string) $this->argument('id');

        try {
            $result = $this->option('scheduled')
                ? $runner->runScheduled($taskId)
                : $runner->runManually($taskId);
        } catch (UnknownTask $exception) {
            $this->components->error($exception->getMessage());

            return self::FAILURE;
        }

        return match ($result) {
            TaskResult::Succeeded => $this->report('info', "Task [{$taskId}] succeeded.", self::SUCCESS),
            TaskResult::Skipped => $this->report('warn', "Skipped task [{$taskId}]: see the log for the reason.", self::SUCCESS),
            TaskResult::Failed => $this->report('error', "Task [{$taskId}] failed: see the log for details.", self::FAILURE),
        };
    }

    private function report(string $style, string $message, int $exitCode): int
    {
        $this->components->{$style}($message);

        return $exitCode;
    }
}
