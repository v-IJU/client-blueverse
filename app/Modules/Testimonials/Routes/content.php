<?php

use App\Modules\Testimonials\Controllers\Content\TestimonialController;
use Illuminate\Support\Facades\Route;

// Public Content API: /api/v1/content/testimonials (HEADLESS.md)
Route::get('testimonials', [TestimonialController::class, 'index'])->name('testimonials');
