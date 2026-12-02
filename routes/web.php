<?php

use App\Http\Controllers\SolutionPageController;
use Illuminate\Support\Facades\Route;

Route::get('/', SolutionPageController::class)->name('home');
