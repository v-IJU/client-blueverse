<?php

declare(strict_types=1);

namespace App\Modules\Tickets\Jobs;

use App\Modules\Integrations\Models\Integration;
use App\Modules\Integrations\Support\Hub\ReconnectRequired;
use App\Modules\Integrations\Support\Mail\LoginRejected;
use App\Modules\Integrations\Support\Mail\Mailboxes;
use App\Modules\Tickets\Support\InboundProcessor;
use App\Notifications\AdminAlert;
use Carbon\CarbonInterface;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Carbon;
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

    /** @param bool $force "Fetch now" / tickets:fetch --now: ignore the waiting time */
    public function __construct(public int $integrationId, public bool $force = false) {}

    public function uniqueId(): string
    {
        return (string) $this->integrationId;
    }

    public function handle(InboundProcessor $processor): int
    {
        $integration = Integration::query()->find($this->integrationId);
        if (! $integration || ! $integration->isEmail()) {
            return 0;
        }
        // OAuth access removed (Microsoft / Gmail API): only "Reconnect" fixes it. A refused IMAP login
        // is retried hourly, since the server, not the password, may have been the problem.
        if ($integration->status === Integration::RECONNECT && $integration->provider !== 'imap') {
            return 0;
        }
        if (! $this->force && $integration->waitingUntil()?->isFuture()) {
            return 0;   // back-off after an error, or the IMAP interval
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
            if ($integration->provider === 'imap') {
                $integration->putSetting('retry_after', now()->addMinutes(max(1, (int) config('integrations.mail.imap_interval', 2)))->subSeconds(20)->toIso8601String());
                $integration->save();
            }
        } catch (LoginRejected $e) {
            $this->loginRejected($integration, $e);
        } catch (ReconnectRequired $e) {
            $integration->forceFill(['status' => Integration::RECONNECT, 'last_error' => $e->getMessage()])->save();
            AdminAlert::toAdmins("{$integration->name}: {$e->getMessage()}", route('admin.integrations.index'), 'integrations.manage', 'bi-plug');
        } catch (Throwable $e) {
            report($e);
            $integration->forceFill([
                'status' => Integration::ERROR,
                'last_error' => str($e->getMessage())->limit(1000)->toString(),
                'error_count' => $integration->error_count + 1,
            ]);
            $integration->putSetting('retry_after', now()->addMinutes(self::backoff($integration->error_count))->toIso8601String());
            $integration->save();
            if ($integration->error_count === 3) {   // once, not every minute
                AdminAlert::toAdmins("{$integration->name} can't be read: ".str($e->getMessage())->limit(100), route('admin.integrations.index'), 'integrations.manage', 'bi-exclamation-triangle');
            }
        }

        return $created;
    }

    /**
     * Gmail & co. sometimes refuse a valid app password. Retry with back-off; only after several refusals
     * in a row over 30+ minutes say "Reconnect needed" (and alert admins once). Even then it tries hourly,
     * and goes back to Connected by itself if the login works again.
     */
    private function loginRejected(Integration $integration, LoginRejected $e): void
    {
        $failures = (int) $integration->setting('login_failures', 0) + 1;
        $since = $integration->setting('login_failing_since') ? Carbon::parse($integration->setting('login_failing_since')) : now();
        $giveUp = $failures >= (int) config('integrations.mail.login_failures_before_reconnect', 5)
            && $since->lte(now()->subMinutes((int) config('integrations.mail.login_failing_minutes_before_reconnect', 30)));
        $wasReconnect = $integration->status === Integration::RECONNECT;

        $integration->putSetting('login_failures', $failures);
        $integration->putSetting('login_failing_since', $since->toIso8601String());
        $integration->putSetting('retry_after', now()->addMinutes($giveUp ? 60 : self::backoff($failures))->toIso8601String());
        $integration->forceFill([
            'status' => $giveUp ? Integration::RECONNECT : Integration::ERROR,
            'last_error' => $giveUp
                ? $e->getMessage().' It kept refusing for '.$since->diffForHumans(now(), CarbonInterface::DIFF_ABSOLUTE).': check the username / app password and click Mailbox settings. Still retrying hourly.'
                : $e->getMessage()." Retrying automatically (try {$failures}). If you changed the password, update it in Mailbox settings.",
            'error_count' => $integration->error_count + 1,
        ])->save();

        if ($giveUp && ! $wasReconnect) {   // once, not every hour
            AdminAlert::toAdmins("{$integration->name}: the mail server keeps refusing the login. Check the password.", route('admin.integrations.index'), 'integrations.manage', 'bi-plug');
        }
    }

    /** Minutes to wait after the nth error in a row: 2, 4, 8, 15, 15… */
    private static function backoff(int $errors): int
    {
        return min(15, 2 ** max(1, min($errors, 4)));
    }
}
