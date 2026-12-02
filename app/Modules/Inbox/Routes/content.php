<?php

use App\Modules\Inbox\Controllers\Content\FormController;
use Illuminate\Support\Facades\Route;

// Public Content API forms: POST /api/v1/content/contact and /newsletter (HEADLESS.md)
Route::middleware('throttle:forms')->group(function () {
    Route::post('contact', [FormController::class, 'contact'])->name('contact');
    Route::post('newsletter', [FormController::class, 'subscribe'])->name('newsletter');
});
