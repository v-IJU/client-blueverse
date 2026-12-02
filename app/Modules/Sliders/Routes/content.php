<?php

use App\Modules\Sliders\Controllers\Content\SliderController;
use Illuminate\Support\Facades\Route;

// Public Content API: /api/v1/content/sliders (HEADLESS.md)
Route::get('sliders', [SliderController::class, 'index'])->name('sliders');
