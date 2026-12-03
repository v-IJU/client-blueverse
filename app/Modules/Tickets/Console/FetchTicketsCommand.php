<?php

declare(strict_types=1);

namespace App\Modules\Tickets\Console;

use App\Modules\Integrations\Models\Integration;
use App\Modules\Tickets\Jobs\FetchMailbox;
use App\Modules\Tickets\Support\InboundProcessor;
use Illuminate\Console\Command;

/**
 * Queue a fetch for every connected mailbox that has "Create tickets" on. Scheduled every minute.
 *   php artisan tickets:fetch            queue them (workers / Horizon do the work)
 *   php artisan tickets:fetch --now      run here and print what happened (testing)
 */
class FetchTicketsCommand extends Command
{
    protected $signature = 'tickets:fetch {--now : Run immediately instead of queueing} {--id= : Only this integration}';

    protected $description = 'Fetch new emails from connected mailboxes into Tickets';

    public function handle(): int
    {
        if (! module_enabled('tickets') || ! module_enabled('integrations')) {
            return self::SUCCESS;
        }

        $integrations = Integration::query()
            ->whereIn('provider', ['microsoft', 'google', 'imap'])
            // Refused IMAP logins stay in (FetchMailbox retries them hourly); removed OAuth access doesn't.
            ->where(fn ($q) => $q->where('status', '!=', Integration::RECONNECT)->orWhere('provider', 'imap'))
            ->when($this->option('id'), fn ($q, $id) => $q->whereKey($id))
            ->get()
            ->filter(fn (Integration $i) => (bool) $i->setting('tickets', true));

        foreach ($integrations as $integration) {
            if ($this->option('now')) {
                $created = (new FetchMailbox($integration->id, force: true))->handle(app(InboundProcessor::class));
                $integration->refresh();
                $this->line("{$integration->name} ({$integration->account}): {$created} new, status {$integration->status}".($integration->last_error ? " — {$integration->last_error}" : ''));
            } else {
                FetchMailbox::dispatch($integration->id);
            }
        }

        return self::SUCCESS;
    }
}
