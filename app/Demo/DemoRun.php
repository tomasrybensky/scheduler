<?php

namespace App\Demo;

/**
 * Identifies one click on the demo page. Bound in the container right before a demo task is
 * resolved, so the task knows which demo_runs row is its own and under which lock prefix it runs.
 */
final readonly class DemoRun
{
    public function __construct(
        public string $id,
        public string $lockPrefix,
    ) {}
}
