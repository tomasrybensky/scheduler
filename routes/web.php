<?php

use App\Demo\Http\DemoController;
use Illuminate\Support\Facades\Route;

Route::get('/', [DemoController::class, 'index'])->name('home');

Route::prefix('demo')->name('demo.')->middleware('throttle:demo')->group(function () {
    Route::post('lab/{scenario}', [DemoController::class, 'lab'])->name('lab');
    Route::post('race', [DemoController::class, 'race'])->name('race');
    Route::post('slow', [DemoController::class, 'startSlow'])->name('slow.start');
    Route::get('slow/{runId}', [DemoController::class, 'showSlow'])->name('slow.show')->withoutMiddleware('throttle:demo');
});
