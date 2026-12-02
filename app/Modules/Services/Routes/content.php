<?php

use App\Modules\Services\Controllers\Content\ServiceController;
use Illuminate\Support\Facades\Route;

// Public Content API: /api/v1/content/services (HEADLESS.md)
Route::get('services', [ServiceController::class, 'index'])->name('services');
