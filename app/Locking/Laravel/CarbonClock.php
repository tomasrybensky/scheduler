<?php

namespace App\Locking\Laravel;

use DateTimeImmutable;
use Illuminate\Support\Facades\Date;
use Psr\Clock\ClockInterface;

/**
 * PSR-20 clock backed by Laravel's date factory, so travelTo()/freezeTime() apply in tests.
 */
final class CarbonClock implements ClockInterface
{
    public function now(): DateTimeImmutable
    {
        return Date::now()->toDateTimeImmutable();
    }
}
