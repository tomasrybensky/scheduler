<?php

namespace App\Scheduling;

use App\Locking\Lock;
use App\Locking\Mutex;
use App\Scheduling\Exceptions\UnknownTask;
use Psr\Clock\ClockInterface;
use Psr\Container\ContainerInterface;
use Psr\Log\LoggerInterface;
use RuntimeException;
use Throwable;

/**
 * Executes one registered task: takes the slot lock (scheduled runs with onOneServer) and the run lock
 * (preventOverlap), runs the target, and releases the run lock. Engine-independent.
 */
final class TaskRunner
{
    /** How long a slot stays claimed; hosts that trigger the same slot later than this would run it again. */
    public const SLOT_LOCK_TTL_SECONDS = 3600;

    public function __construct(
        private readonly TaskRegistry $registry,
        private readonly Mutex $mutex,
        private readonly ContainerInterface $container,
        private readonly LoggerInterface $logger,
        private readonly ClockInterface $clock,
    ) {}

    /**
     * A run triggered by the scheduling engine: at most one per scheduled slot across hosts (if onOneServer).
     *
     * @throws UnknownTask
     */
    public function runScheduled(string $taskId): TaskResult
    {
        $task = $this->registry->get($taskId);

        return $this->run($task, $task->dueTimeAt($this->clock->now()));
    }

    /**
     * A run started by hand: never claims the slot, still respects the run lock.
     *
     * @throws UnknownTask
     */
    public function runManually(string $taskId): TaskResult
    {
        return $this->run($this->registry->get($taskId), null);
    }

    private function run(ScheduledTask $task, ?\DateTimeImmutable $slot): TaskResult
    {
        $context = ['task' => $task->id];

        try {
            if ($slot !== null && $task->options->onOneServer && ! $this->claimSlot($task, $slot)) {
                $this->logger->warning('Skipped: this scheduled slot was already claimed (by this or another host).', $context);

                return TaskResult::Skipped;
            }

            $lock = $task->options->preventOverlap
                ? $this->mutex->acquire("task:{$task->id}", $task->options->lockTtlSeconds)
                : null;
        } catch (Throwable $exception) {
            $this->logger->error('Failed: the lock store is unavailable, task not started.', $context + ['exception' => $exception]);

            return TaskResult::Failed;
        }

        if ($task->options->preventOverlap && $lock === null) {
            $this->logger->warning('Skipped: the previous run is still in progress.', $context);

            return TaskResult::Skipped;
        }

        try {
            return $this->execute($task, $lock, $slot);
        } finally {
            $this->release($lock, $context);
        }
    }

    private function claimSlot(ScheduledTask $task, \DateTimeImmutable $slot): bool
    {
        $slotKey = sprintf('task:%s:slot:%s', $task->id, $slot->setTimezone(new \DateTimeZone('UTC'))->format('YmdHi'));

        return $this->mutex->acquire($slotKey, self::SLOT_LOCK_TTL_SECONDS) !== null;
    }

    private function execute(ScheduledTask $task, ?Lock $lock, ?\DateTimeImmutable $slot): TaskResult
    {
        $context = ['task' => $task->id];

        try {
            match (true) {
                $task->target instanceof TaskTarget => $this->runTask($task, $task->target, $lock, $slot),
                $task->target instanceof CommandTarget => $this->runCommand($task->target),
                default => throw new RuntimeException('Unsupported target ['.$task->target::class.'].'),
            };
        } catch (Throwable $exception) {
            $this->logger->error('Failed: '.$exception->getMessage(), $context + ['exception' => $exception]);

            return TaskResult::Failed;
        }

        $this->logger->info('Succeeded.', $context);

        return TaskResult::Succeeded;
    }

    private function runTask(ScheduledTask $task, TaskTarget $target, ?Lock $lock, ?\DateTimeImmutable $slot): void
    {
        /** @var Task $instance */
        $instance = $this->container->get($target->taskClass);

        $instance->run(new TaskContext($task->id, $lock, $task->options->lockTtlSeconds, $slot));
    }

    /**
     * Runs the command without a shell and forwards its output to this process's stdout/stderr.
     *
     * @throws RuntimeException when the process cannot start or exits non-zero
     */
    private function runCommand(CommandTarget $target): void
    {
        $startError = null;
        set_error_handler(function (int $severity, string $message) use (&$startError): bool {
            $startError = $message;

            return true;
        });

        try {
            $process = proc_open($target->argv, [['pipe', 'r'], ['pipe', 'w'], ['pipe', 'w']], $pipes);
        } finally {
            restore_error_handler();
        }

        if ($process === false) {
            throw new RuntimeException('Command could not be started: '.($startError ?? 'unknown error'));
        }

        fclose($pipes[0]);
        $this->forwardOutput([$pipes[1], $pipes[2]]);
        $exitCode = proc_close($process);

        if ($exitCode !== 0) {
            throw new RuntimeException("Command exited with code {$exitCode}.");
        }
    }

    /**
     * Copies the child's stdout and stderr until both close, reading whichever has data so neither pipe fills up.
     *
     * @param  array{resource, resource}  $pipes
     */
    private function forwardOutput(array $pipes): void
    {
        $targets = [(int) $pipes[0] => STDOUT, (int) $pipes[1] => STDERR];
        $open = $pipes;

        while ($open !== []) {
            $readable = $open;
            $write = $except = null;

            if (stream_select($readable, $write, $except, null) === false) {
                break;
            }

            foreach ($readable as $pipe) {
                $chunk = fread($pipe, 8192);

                if ($chunk === false || ($chunk === '' && feof($pipe))) {
                    fclose($pipe);
                    $open = array_filter($open, fn ($candidate) => $candidate !== $pipe);

                    continue;
                }

                fwrite($targets[(int) $pipe], $chunk);
            }
        }
    }

    /**
     * @param  array<string, string>  $context
     */
    private function release(?Lock $lock, array $context): void
    {
        try {
            $lock?->release();
        } catch (Throwable $exception) {
            $this->logger->warning('Could not release the run lock; it will expire with its TTL.', $context + ['exception' => $exception]);
        }
    }
}
