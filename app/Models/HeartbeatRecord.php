<?php

namespace App\Models;

use App\Tasks\Heartbeat;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Model;

/**
 * One run of the heartbeat task ({@see Heartbeat}), listed on the solution page.
 * Named "Record" so it doesn't clash with the task class.
 *
 * @property int $id
 * @property string $host
 * @property CarbonImmutable $slot the scheduled slot in UTC, or the run time for a manual run
 * @property CarbonImmutable $created_at
 */
#[Table('heartbeats')]
#[Fillable(['host', 'slot', 'created_at'])]
class HeartbeatRecord extends Model
{
    public const UPDATED_AT = null;

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'slot' => 'datetime',
        ];
    }
}
