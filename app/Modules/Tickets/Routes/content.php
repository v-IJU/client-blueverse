<?php

use App\Modules\Tickets\Controllers\Content\ChatController;
use Illuminate\Support\Facades\Route;

// Website chat widget: /api/v1/content/chat/… (INTEGRATIONS.md, "Website chat")
Route::get('chat/config', [ChatController::class, 'config'])->name('chat.config');
Route::post('chat/start', [ChatController::class, 'start'])->middleware('throttle:forms')->name('chat.start');
Route::get('chat/messages', [ChatController::class, 'messages'])->name('chat.messages');
Route::post('chat/messages', [ChatController::class, 'send'])->middleware('throttle:30,1')->name('chat.send');
