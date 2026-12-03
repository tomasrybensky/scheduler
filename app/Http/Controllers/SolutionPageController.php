<?php

namespace App\Http\Controllers;

use App\Models\HeartbeatRecord;
use App\Tasks\Heartbeat;
use Carbon\CarbonImmutable;
use Cron\CronExpression;
use Illuminate\Contracts\View\View;

class SolutionPageController extends Controller
{
    public function __invoke(): View
    {
        $heartbeats = HeartbeatRecord::query()
            ->latest('id')
            ->limit(8)
            ->get(['host', 'slot'])
            ->reverse()
            ->values();

        return view('solution', [
            'heartbeats' => $heartbeats,
            'nextHeartbeat' => CarbonImmutable::instance((new CronExpression(Heartbeat::CRON))->getNextRunDate('now', 0, false, config('app.timezone'))),
            'repoUrl' => 'https://github.com/tomasrybensky/scheduler',
        ]);
    }
}
