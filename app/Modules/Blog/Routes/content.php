<?php

use App\Modules\Blog\Controllers\Content\BlogController;
use Illuminate\Support\Facades\Route;

// Public Content API: /api/v1/content/blog/… (HEADLESS.md)
Route::get('blog/posts', [BlogController::class, 'posts'])->name('blog.posts');
Route::get('blog/posts/{slug}', [BlogController::class, 'post'])->name('blog.post');
Route::get('blog/categories', [BlogController::class, 'categories'])->name('blog.categories');
