<?php

use App\Modules\Integrations\Controllers\Admin\IntegrationController;
use Illuminate\Support\Facades\Route;

Route::get('integrations', [IntegrationController::class, 'index'])->name('integrations.index');
Route::get('integrations/callback', [IntegrationController::class, 'callback'])->name('integrations.callback');
Route::post('integrations/imap', [IntegrationController::class, 'storeImap'])->name('integrations.imap.store');
Route::put('integrations/{integration}/imap', [IntegrationController::class, 'updateImap'])->name('integrations.imap.update');
Route::post('integrations/connect/{provider}', [IntegrationController::class, 'connect'])->whereIn('provider', ['google', 'microsoft'])->name('integrations.connect');
Route::patch('integrations/{integration}', [IntegrationController::class, 'update'])->name('integrations.update');
Route::post('integrations/{integration}/test', [IntegrationController::class, 'test'])->name('integrations.test');
Route::post('integrations/{integration}/sync', [IntegrationController::class, 'sync'])->name('integrations.sync');
Route::delete('integrations/{integration}', [IntegrationController::class, 'destroy'])->name('integrations.destroy');
