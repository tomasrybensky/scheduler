<?php

namespace App\Demo;

use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * Reads lock rows straight from the lock table, so the demo shows what is really stored.
 * Works for the database lock store (the default "locks" store); other stores show no rows.
 */
final class LockRows
{
    /**
     * @return array{key: string, owner: string, expiresAt: string, expiresIn: int}|null
     */
    public function find(string $name): ?array
    {
        $store = config('cache.stores.'.config('locking.store'));

        if (! is_array($store) || ($store['driver'] ?? null) !== 'database') {
            return null;
        }

        $key = ($store['prefix'] ?? '').$name;

        $row = DB::connection($store['lock_connection'] ?? $store['connection'] ?? null)
            ->table($store['lock_table'] ?? 'cache_locks')
            ->where('key', $key)
            ->first();

        if ($row === null) {
            return null;
        }

        $expiration = (int) $row->expiration;

        return [
            'key' => $key,
            'owner' => (string) $row->owner,
            'expiresAt' => CarbonImmutable::createFromTimestamp($expiration)->toIso8601String(),
            'expiresIn' => $expiration - CarbonImmutable::now()->getTimestamp(),
        ];
    }
}
