<?php

namespace App\Scheduling;

enum TaskResult
{
    case Succeeded;
    case Failed;
    case Skipped;
}
