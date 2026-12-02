<?php

use App\Demo\LockLab;
use App\Demo\LockRows;
use App\Locking\Mutex;
use Illuminate\Contracts\Cache\Factory as CacheFactory;
use Illuminate\Support\Carbon;

/**
 * The lab must show what the real classes do: Laravel's CacheEventMutex deletes the lock of the run
 * after it and blocks a crashed task for its whole lease; ours does neither. Time is moved on Carbon
 * (both sides read it) instead of sleeping.
 */
function lockLab(): LockLab
{
    Carbon::setTestNow(Carbon::now());

    return new LockLab(
        app(Mutex::class),
        app(CacheFactory::class),
        new LockRows,
        static fn (int $seconds) => Carbon::setTestNow(Carbon::now()->addSeconds($seconds)),
    );
}

test('the stolen lock: Laravel deletes B\'s lock and lets C in; bound and ours keep B\'s lock and skip C', function () {
    $trace = lockLab()->run('stolen', 'test1');
    [$aStarts, , $bTakesOver, $aReleases, $cTries] = $trace['steps'];

    expect($aStarts['laravel']['returned'])->toBeTrue()
        ->and($aStarts['ours']['returned'])->toBeTrue()
        ->and($bTakesOver['laravel']['returned'])->toBeTrue()
        ->and($bTakesOver['ours']['returned'])->toBeTrue()
        // A's release: Laravel removes the row (B's), ours refuses
        ->and($aReleases['laravel']['row'])->toBeNull()
        ->and($aReleases['ours']['returned'])->toBeFalse()
        ->and($aReleases['ours']['row']['owner'])->toBe($bTakesOver['ours']['row']['owner'])
        // C: Laravel lets it in next to B, ours says no
        ->and($cTries['laravel']['returned'])->toBeTrue()
        ->and($cTries['laravel']['tone'])->toBe('bad')
        ->and($cTries['ours']['returned'])->toBeFalse()
        ->and($cTries['ours']['tone'])->toBe('good')
        // the light option, bound into Laravel's scheduler: A's own handle can't delete B's lock either
        ->and($aReleases['bound']['row']['owner'])->toBe($bTakesOver['bound']['row']['owner'])
        ->and($cTries['bound']['returned'])->toBeFalse();
});

test('the crashed task: Laravel and the binding stay blocked on the 24 h lease; ours recovers after one short lease', function () {
    $trace = lockLab()->run('crashed', 'test2');
    $bIsDue = $trace['steps'][2];

    expect($trace['steps'][0]['laravel']['row']['expiresIn'])->toBeGreaterThan(86_000)
        ->and($bIsDue['laravel']['returned'])->toBeFalse()
        ->and($bIsDue['bound']['returned'])->toBeFalse()   // no renewal: the binding keeps Laravel's lease
        ->and($bIsDue['ours']['returned'])->toBeTrue();
});

test('the lab leaves no locks behind', function () {
    lockLab()->run('stolen', 'test3');

    expect(DB::table('cache_locks')->where('key', 'like', '%demo:test3:%')->count())->toBe(0);
});

test('the lab endpoint returns the trace and rejects unknown scenarios', function () {
    $this->app->instance(LockLab::class, lockLab());

    $this->postJson('/demo/lab/stolen')
        ->assertOk()
        ->assertJsonPath('scenario', 'stolen')
        ->assertJsonCount(5, 'steps');

    $this->postJson('/demo/lab/nope')->assertNotFound();
});
