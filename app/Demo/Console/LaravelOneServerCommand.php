<?php

namespace App\Demo\Console;

use Carbon\CarbonImmutable;
use Illuminate\Console\Command;
use Illuminate\Console\Scheduling\CacheEventMutex;
use Illuminate\Console\Scheduling\CacheSchedulingMutex;
use Illuminate\Console\Scheduling\Event;
use Illuminate\Contracts\Cache\Factory as CacheFactory;

/**
 * One "host" of the race on Laravel's side: exactly the check schedule:run makes for an
 * onOneServer() event, through Laravel's own CacheSchedulingMutex, then prints the outcome.
 */
class LaravelOneServerCommand extends Command
{
    /**
     * @var string
     */
    protected $signature = 'demo:laravel-one-server
        {--store= : Cache store the scheduling mutex uses}
        {--time= : Unix time of the scheduler tick, shared by every host}
        {--name= : Mutex name of the event}';

    /**
     * @var string
     */
    protected $description = 'Demo: claim an onOneServer() slot with Laravel\'s CacheSchedulingMutex';

    /**
     * @var bool
     */
    protected $hidden = true;

    public function handle(CacheFactory $cache): int
    {
        $store = (string) $this->option('store');
        $time = CarbonImmutable::createFromTimestamp((int) $this->option('time'), config('app.timezone'));
        $name = (string) $this->option('name');

        $event = (new Event(new CacheEventMutex($cache), 'demo:race'))
            ->onOneServer()
            ->createMutexNameUsing($name);

        $acquired = (new CacheSchedulingMutex($cache))->useStore($store)->create($event, $time);

        $this->line((string) json_encode([
            'acquired' => $acquired,
            'key' => $name.$time->format('Hi'),
            'store' => $store,
        ]));

        return self::SUCCESS;
    }
}
