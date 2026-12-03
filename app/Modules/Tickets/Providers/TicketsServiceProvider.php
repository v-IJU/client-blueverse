<?php

declare(strict_types=1);

namespace App\Modules\Tickets\Providers;

use App\Models\User;
use App\Modules\Tickets\Console\FetchTicketsCommand;
use App\Modules\Tickets\Console\MakeBotActionCommand;
use App\Modules\Tickets\Models\Ticket;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\View;
use Illuminate\Support\ServiceProvider;
use Throwable;

class TicketsServiceProvider extends ServiceProvider
{
    public function boot(): void
    {
        if ($this->app->runningInConsole()) {
            $this->commands([FetchTicketsCommand::class, MakeBotActionCommand::class]);
        }

        // The chat widget script: no session, no cookies, cacheable, embeddable on other domains.
        if (! $this->app->routesAreCached()) {
            Route::get('chat-widget.js', function () {
                $file = dirname(__DIR__).'/Resources/chat-widget.js';

                return response((string) file_get_contents($file), 200, [
                    'Content-Type' => 'application/javascript; charset=utf-8',
                    // 5 min, then revalidated by ETag (cheap 304): updates reach every site quickly.
                    'Cache-Control' => 'public, max-age=300, stale-while-revalidate=3600',
                    'ETag' => '"'.md5_file($file).'"',
                    'Access-Control-Allow-Origin' => '*',
                    'X-Content-Type-Options' => 'nosniff',
                ]);
            })->name('chat-widget.js');
        }

        // Unread tickets count next to "Tickets" in the sidebar.
        View::composer('layouts.admin', function ($view) {
            $user = auth()->user();
            if (! $user instanceof User || ! module_enabled('tickets') || ! $user->can('tickets.view')) {
                return;
            }
            try {
                $view->with('ticketsUnread', Ticket::query()->active()->where('is_unread', true)->count());
            } catch (Throwable) {
                // not migrated yet
            }
        });
    }
}
