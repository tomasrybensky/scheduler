<?php

namespace Tests\Support;

use Psr\Log\AbstractLogger;
use Stringable;

final class RecordingLogger extends AbstractLogger
{
    /** @var list<array{level: string, message: string, context: array<mixed>}> */
    public array $records = [];

    /**
     * @param  array<mixed>  $context
     */
    public function log($level, string|Stringable $message, array $context = []): void
    {
        $this->records[] = ['level' => (string) $level, 'message' => (string) $message, 'context' => $context];
    }

    public function hasRecordFor(string $level, string $taskId): bool
    {
        foreach ($this->records as $record) {
            if ($record['level'] === $level && ($record['context']['task'] ?? null) === $taskId) {
                return true;
            }
        }

        return false;
    }
}
