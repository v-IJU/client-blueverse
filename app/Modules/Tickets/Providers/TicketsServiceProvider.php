<?php

declare(strict_types=1);

namespace App\Modules\Tickets\Providers;

use App\Models\User;
use App\Modules\Tickets\Console\FetchTicketsCommand;
use App\Modules\Tickets\Models\Ticket;
use Illuminate\Support\Facades\View;
use Illuminate\Support\ServiceProvider;
use Throwable;

class TicketsServiceProvider extends ServiceProvider
{
    public function boot(): void
    {
        if ($this->app->runningInConsole()) {
            $this->commands([FetchTicketsCommand::class]);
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
