<?php

namespace Tests\Feature;

use App\Modules\Integrations\Models\Integration;
use App\Modules\Integrations\Support\Mail\ImapDriver;
use App\Modules\Integrations\Support\Mail\LoginRejected;
use App\Modules\Tickets\Jobs\FetchMailbox;
use App\Modules\Tickets\Support\InboundProcessor;
use App\Notifications\AdminAlert;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

/** A refused IMAP login (Gmail does this now and then) is retried, not parked as "Reconnect needed". */
class MailboxLoginRetryTest extends TestCase
{
    /** @var list<bool> next login results: true = works, false = refused */
    public array $logins = [];

    public int $attempts = 0;

    protected function setUp(): void
    {
        parent::setUp();
        Queue::fake();
        Notification::fake();
        $this->superAdmin();
        $test = $this;
        app()->instance(ImapDriver::class, new class($test) extends ImapDriver
        {
            public function __construct(private MailboxLoginRetryTest $test) {}

            public function fetch(Integration $integration, int $limit): array
            {
                $this->test->attempts++;
                if (! array_shift($this->test->logins)) {
                    throw new LoginRejected('The mail server refused the login ([AUTHENTICATIONFAILED] Invalid credentials (Failure)).');
                }

                return [];
            }
        });
    }

    private function mailbox(array $attributes = []): Integration
    {
        return Integration::query()->create($attributes + ['provider' => 'imap', 'name' => 'Gmail', 'account' => 'vijujk.aws@gmail.com', 'status' => 'connected', 'credentials' => ['imap_host' => 'imap.gmail.com'], 'settings' => ['last_uid' => 10]]);
    }

    private function check(Integration $integration, bool $force = false): Integration
    {
        (new FetchMailbox($integration->id, $force))->handle(app(InboundProcessor::class));

        return $integration->fresh();
    }

    public function test_one_refused_login_is_retried_and_heals_by_itself(): void
    {
        $mailbox = $this->mailbox();
        $this->logins = [false, true];

        $mailbox = $this->check($mailbox);
        $this->assertSame('error', $mailbox->status);   // not "Reconnect needed"
        $this->assertStringContainsString('Retrying automatically (try 1)', $mailbox->last_error);
        $this->assertStringContainsString('AUTHENTICATIONFAILED', $mailbox->last_error);
        Notification::assertNothingSent();

        $this->check($mailbox);   // the next minute: still waiting (back-off 2 min)
        $this->assertSame(1, $this->attempts);

        $this->travel(3)->minutes();
        $mailbox = $this->check($mailbox);
        $this->assertSame('connected', $mailbox->status);
        $this->assertNull($mailbox->last_error);
        $this->assertNull($mailbox->setting('login_failures'));
        $this->assertSame(10, $mailbox->setting('last_uid'));   // other settings kept
    }

    public function test_reconnect_only_after_refusals_for_30_minutes_and_it_still_heals(): void
    {
        $mailbox = $this->mailbox();
        $this->logins = array_fill(0, 7, false);

        // Back-off 2, 4, 8, 15 min: the 5th try comes at ~29 min, still under 30 → keeps retrying
        foreach ([0, 2, 4, 8, 15] as $wait) {
            $this->travel($wait)->minutes();
            $mailbox = $this->check($mailbox);
        }
        $this->assertSame(5, $this->attempts);
        $this->assertSame('error', $mailbox->status);

        $this->travel(15)->minutes();   // 6th refusal, 44 min after the first
        $mailbox = $this->check($mailbox);
        $this->assertSame('reconnect', $mailbox->status);
        $this->assertStringContainsString('Still retrying hourly', $mailbox->last_error);
        Notification::assertSentTimes(AdminAlert::class, 1);

        $this->travel(20)->minutes();
        $this->check($mailbox);   // now waits an hour between tries
        $this->assertSame(6, $this->attempts);

        $this->travel(45)->minutes();
        $this->check($mailbox);   // refused again: no second alert
        $this->assertSame(7, $this->attempts);
        Notification::assertSentTimes(AdminAlert::class, 1);

        $this->logins = [true];
        $this->travel(61)->minutes();
        $this->assertSame('connected', $this->check($mailbox)->status);   // healed without clicking anything
    }

    public function test_mailbox_parked_by_the_old_version_is_retried(): void
    {
        $mailbox = $this->mailbox(['status' => 'reconnect', 'last_error' => 'The mailbox rejected the username or password. Update them in Integrations.']);
        $this->logins = [true];

        $this->artisan('tickets:fetch')->assertSuccessful();   // dispatches it (queue faked)
        Queue::assertPushed(FetchMailbox::class, fn ($job) => $job->integrationId === $mailbox->id);
        $this->assertSame('connected', $this->check($mailbox)->status);
    }

    public function test_removed_oauth_access_still_waits_for_reconnect(): void
    {
        $google = Integration::query()->create(['provider' => 'google', 'name' => 'G', 'account' => 'a@b.com', 'status' => 'reconnect', 'credentials' => []]);
        $this->artisan('tickets:fetch')->assertSuccessful();
        Queue::assertNotPushed(FetchMailbox::class, fn ($job) => $job->integrationId === $google->id);
        $this->assertSame(0, (new FetchMailbox($google->id, true))->handle(app(InboundProcessor::class)));
    }

    public function test_imap_is_checked_every_2_minutes_and_fetch_now_skips_the_wait(): void
    {
        $mailbox = $this->mailbox();
        $this->logins = [true, true, true];

        $this->check($mailbox);
        $this->travel(1)->minutes();
        $this->check($mailbox);   // scheduler, 1 min later: skipped
        $this->assertSame(1, $this->attempts);
        $this->check($mailbox, force: true);   // "Fetch now"
        $this->assertSame(2, $this->attempts);
        $this->travel(2)->minutes();
        $this->check($mailbox);
        $this->assertSame(3, $this->attempts);
    }
}
