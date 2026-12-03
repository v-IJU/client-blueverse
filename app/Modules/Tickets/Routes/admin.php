<?php

use App\Modules\Tickets\Controllers\Admin\ChatBotController;
use App\Modules\Tickets\Controllers\Admin\ChatWidgetController;
use App\Modules\Tickets\Controllers\Admin\TicketController;
use Illuminate\Support\Facades\Route;

Route::get('tickets', [TicketController::class, 'index'])->name('tickets.index');
Route::get('tickets/create', [TicketController::class, 'create'])->name('tickets.create');
Route::get('tickets/live/list', [TicketController::class, 'list'])->name('tickets.list');
Route::get('tickets/live/unread', [TicketController::class, 'unread'])->name('tickets.unread');
Route::post('tickets', [TicketController::class, 'store'])->name('tickets.store');
Route::get('tickets/attachments/{attachment}', [TicketController::class, 'attachment'])->name('tickets.attachment');
Route::get('tickets/{ticket}', [TicketController::class, 'show'])->name('tickets.show');
Route::get('tickets/{ticket}/thread', [TicketController::class, 'thread'])->name('tickets.thread');
Route::post('tickets/{ticket}/reply', [TicketController::class, 'reply'])->name('tickets.reply');
Route::post('tickets/{ticket}/note', [TicketController::class, 'note'])->name('tickets.note');
Route::patch('tickets/{ticket}', [TicketController::class, 'update'])->name('tickets.update');
Route::post('tickets/{ticket}/messages/{message}/retry', [TicketController::class, 'retry'])->name('tickets.retry');
Route::delete('tickets/{ticket}', [TicketController::class, 'destroy'])->name('tickets.destroy');
Route::patch('chat-widget', [ChatWidgetController::class, 'update'])->name('tickets.chat-widget');
Route::get('chat-bot', [ChatBotController::class, 'index'])->name('tickets.bot');
Route::post('chat-bot', [ChatBotController::class, 'store'])->name('tickets.bot.store');
Route::patch('chat-bot/settings', [ChatBotController::class, 'settings'])->name('tickets.bot.settings');
Route::match(['get', 'post'], 'chat-bot/preview', [ChatBotController::class, 'preview'])->name('tickets.bot.preview');
Route::post('chat-bot/template', [ChatBotController::class, 'template'])->name('tickets.bot.template');
Route::post('chat-bot/insights/dismiss', [ChatBotController::class, 'dismiss'])->name('tickets.bot.dismiss');
Route::put('chat-bot/{node}', [ChatBotController::class, 'update'])->name('tickets.bot.update');
Route::post('chat-bot/{node}/move', [ChatBotController::class, 'move'])->name('tickets.bot.move');
Route::delete('chat-bot/{node}', [ChatBotController::class, 'destroy'])->name('tickets.bot.destroy');
