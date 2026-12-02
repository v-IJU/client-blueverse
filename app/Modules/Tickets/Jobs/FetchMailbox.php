<?php

declare(strict_types=1);

namespace App\Modules\Tickets\Jobs;

use App\Modules\Integrations\Models\Integration;
use App\Modules\Integrations\Support\Hub\ReconnectRequired;
use App\Modules\Integrations\Support\Mail\Mailboxes;
use App\Modules\Tickets\Support\InboundProcessor;
use App\Notifications\AdminAlert;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Throwable;

/**
 * Fetch new emails from one connected mailbox and turn them into tickets / replies.
 * Runs every minute (tickets:fetch). Unique: a slow mailbox never runs twice at the same time.
 */
class FetchMailbox implements ShouldBeUnique, ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    public int $timeout = 300;

    public int $uniqueFor = 600;

    public function __construct(public int $integrationId) {}

    public function uniqueId(): string
    {
        return (string) $this->integrationId;
    }

    public function handle(InboundProcessor $processor): int
    {
        $integration = Integration::query()->find($this->integrationId);
        if (! $integration || $integration->status === Integration::RECONNECT || ! $integration->isEmail()) {
            return 0;
        }

        $driver = Mailboxes::driver($integration);
        $created = 0;
        try {
            foreach ($driver->fetch($integration, (int) config('integrations.mail.fetch_batch', 50)) as $email) {
                if ($processor->process($integration, $email)) {
                    $created++;
                }
                try {
                    $driver->markProcessed($integration, $email);
                } catch (Throwable $e) {
                    report($e);   // not worth failing the run for
                }
            }
            $integration->markHealthy();   // also saves the cursor the driver moved
        } catch (ReconnectRequired $e) {
            $integration->forceFill(['status' => Integration::RECONNECT, 'last_error' => $e->getMessage()])->save();
            AdminAlert::toAdmins("{$integration->name}: {$e->getMessage()}", route('admin.integrations.index'), 'integrations.manage', 'bi-plug');
        } catch (Throwable $e) {
            report($e);
            $integration->forceFill([
                'status' => Integration::ERROR,
                'last_error' => str($e->getMessage())->limit(1000)->toString(),
                'error_count' => $integration->error_count + 1,
            ])->save();
            if ($integration->error_count === 3) {   // once, not every minute
                AdminAlert::toAdmins("{$integration->name} can't be read: ".str($e->getMessage())->limit(100), route('admin.integrations.index'), 'integrations.manage', 'bi-exclamation-triangle');
            }
        }

        return $created;
    }
}
