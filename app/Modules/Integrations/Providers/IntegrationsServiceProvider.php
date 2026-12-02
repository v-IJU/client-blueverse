<?php

declare(strict_types=1);

namespace App\Modules\Integrations\Providers;

use App\Modules\Integrations\Console\HubInstallCommand;
use App\Modules\Integrations\Controllers\Hub\HubController;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\ServiceProvider;

/**
 * Connect Hub routes. Plain "web" / "api" middleware on purpose: not the website group (no headless
 * redirect, no maintenance page) and not the admin group (Google / Microsoft call the callback).
 */
class IntegrationsServiceProvider extends ServiceProvider
{
    public function boot(): void
    {
        if ($this->app->runningInConsole()) {
            $this->commands([HubInstallCommand::class]);
        }

        if ($this->app->routesAreCached()) {
            return;
        }

        Route::middleware('web')->prefix('integrations-hub')->name('integrations.hub.')->group(function () {
            Route::get('connect', [HubController::class, 'connect'])->middleware('throttle:30,1')->name('connect');
            Route::get('microsoft/admin-consent', [HubController::class, 'adminConsent'])->name('admin-consent');
            Route::get('microsoft/consented', [HubController::class, 'consented'])->name('consented');
            Route::get('callback/{provider}', [HubController::class, 'callback'])->whereIn('provider', ['google', 'microsoft'])->middleware('throttle:30,1')->name('callback');
        });

        Route::middleware(['api', 'throttle:240,1'])->prefix('api/integrations-hub')->name('integrations.hub.api.')->group(function () {
            Route::post('token', [HubController::class, 'token'])->name('token');
            Route::post('revoke', [HubController::class, 'revoke'])->name('revoke');
            Route::get('ping', [HubController::class, 'ping'])->name('ping');
        });
    }
}
