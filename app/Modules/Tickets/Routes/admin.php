<?php

use App\Modules\Tickets\Controllers\Admin\ChatWidgetController;
use App\Modules\Tickets\Controllers\Admin\TicketController;
use Illuminate\Support\Facades\Route;

Route::get('tickets', [TicketController::class, 'index'])->name('tickets.index');
Route::get('tickets/create', [TicketController::class, 'create'])->name('tickets.create');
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
