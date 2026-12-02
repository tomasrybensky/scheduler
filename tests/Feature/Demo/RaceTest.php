<?php

use App\Demo\Race;
use Illuminate\Support\Facades\Process;

use function Illuminate\Support\php_binary;

/**
 * Real child processes, so they need a database they can all see: a migrated SQLite file
 * instead of the in-memory database of the other feature tests.
 */
function raceWithSharedDatabase(): Race
{
    $database = tempnam(sys_get_temp_dir(), 'race').'.sqlite';
    touch($database);
    $env = ['DB_CONNECTION' => 'sqlite', 'DB_DATABASE' => $database, 'LOCK_STORE' => 'locks', 'LOCK_DB_CONNECTION' => ''];

    Process::path(base_path())->env($env)->run([php_binary(), 'artisan', 'migrate', '--force'])->throw();

    return new Race($env);
}

test('with a shared store, Laravel and our runner each run once', function () {
    $result = raceWithSharedDatabase()->run('shared', 'shared1');

    $laravel = array_column($result['laravel']['hosts'], 'result');
    $ours = array_column($result['ours']['hosts'], 'result');
    sort($laravel);
    sort($ours);

    expect($laravel)->toBe(['ran', 'skipped'])
        ->and($ours)->toBe(['Skipped', 'Succeeded']);
});

test('with a store per server, Laravel runs on both hosts and ours refuses to boot', function () {
    $result = raceWithSharedDatabase()->run('per-server', 'perserver1');

    expect(array_column($result['laravel']['hosts'], 'result'))->toBe(['ran', 'ran'])
        ->and($result['laravel']['store'])->toBe('array')
        ->and($result['ours']['bootError'])->toStartWith('Unsupported lock store [file]');
});

test('the race endpoint validates the mode', function () {
    $this->postJson('/demo/race', ['mode' => 'nope'])->assertStatus(422);
});
