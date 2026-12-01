<?php

namespace App\Scheduling;

use InvalidArgumentException;

/**
 * Runs an external command. Arguments are passed to the process directly, without a shell,
 * so nothing needs escaping.
 */
final readonly class CommandTarget implements Target
{
    /**
     * @var non-empty-list<non-empty-string>
     */
    public array $argv;

    /**
     * @param  array<mixed>  $argv  program and arguments, e.g. [PHP_BINARY, 'artisan', 'backup:run']
     *
     * @throws InvalidArgumentException
     */
    public function __construct(array $argv)
    {
        $arguments = [];

        foreach ($argv as $argument) {
            if (! is_string($argument) || $argument === '') {
                throw new InvalidArgumentException('Command arguments must be non-empty strings.');
            }

            $arguments[] = $argument;
        }

        if ($arguments === []) {
            throw new InvalidArgumentException('A command needs at least the program to run.');
        }

        $this->argv = $arguments;
    }
}
