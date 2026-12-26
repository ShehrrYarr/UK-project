<?php

use App\Http\Controllers\DashboardController;
use Illuminate\Support\Facades\Route;

// Herozi demo pages, kept as a developer reference. Never available outside local.
if (app()->environment('local')) {
    Route::redirect('/', '/_template/index');
    Route::redirect('/_template', '/_template/index');
    Route::get('/_template/{page}', [DashboardController::class, 'index'])->where('page', '[A-Za-z0-9\-]+');
}
