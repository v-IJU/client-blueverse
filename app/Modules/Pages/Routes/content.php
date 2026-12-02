<?php

use App\Modules\Pages\Controllers\Content\PageController;
use Illuminate\Support\Facades\Route;

// Public Content API: /api/v1/content/pages… (HEADLESS.md)
Route::get('pages', [PageController::class, 'index'])->name('pages.index');
Route::get('pages/home', [PageController::class, 'home'])->name('pages.home');
Route::get('pages/{slug}', [PageController::class, 'show'])->where('slug', '[A-Za-z0-9\-_/]+')->name('pages.show');
