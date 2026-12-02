<?php

use App\Modules\Faqs\Controllers\Content\FaqController;
use Illuminate\Support\Facades\Route;

// Public Content API: /api/v1/content/faqs (HEADLESS.md)
Route::get('faqs', [FaqController::class, 'index'])->name('faqs');
