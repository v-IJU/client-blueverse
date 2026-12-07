<?php

namespace Tests\Feature;

use App\Core\Settings\SettingsRepository;
use App\Models\User;
use App\Modules\Integrations\Models\HubConnection;
use App\Modules\Integrations\Models\HubInstall;
use App\Modules\Integrations\Models\Integration;
use App\Modules\Integrations\Support\Hub\HubServer;
use App\Modules\Integrations\Support\Hub\ReconnectRequired;
use App\Modules\Integrations\Support\Hub\Signer;
use App\Modules\Integrations\Support\HubClient;
use App\Modules\Integrations\Support\Mail\FetchedEmail;
use App\Modules\Tickets\Jobs\FetchMailbox;
use App\Modules\Tickets\Jobs\SendTicketMessage;
use App\Modules\Tickets\Models\Ticket;
use App\Modules\Tickets\Models\TicketMessage;
use App\Modules\Tickets\Support\InboundProcessor;
use App\Modules\Tickets\Support\TicketMailer;
use App\Notifications\AdminAlert;
use Carbon\CarbonImmutable;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class IntegrationsTicketsTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('tickets');
    }

    private function microsoftKeys(): void
    {
        config(['integrations.providers.microsoft' => ['client_id' => 'ms-client', 'client_secret' => 'ms-secret', 'tenant' => 'common']]);
    }

    private function mailbox(string $provider = 'microsoft', array $attributes = []): Integration
    {
        return Integration::query()->create($attributes + [
            'provider' => $provider, 'name' => 'Support', 'account' => 'support@acme.test',
            'connection_ref' => $provider === 'imap' ? null : 'conn-1', 'status' => Integration::CONNECTED, 'settings' => ['tickets' => true],
        ]);
    }

    private function raw(string $subject, string $body, array $headers = [], string $from = 'Priya <priya@example.com>'): string
    {
        $lines = ['From: '.$from, 'To: support@acme.test', 'Subject: '.$subject, 'Message-ID: <'.uniqid('m', true).'@example.com>', 'Date: '.now()->toRfc2822String()];
        foreach ($headers as $name => $value) {
            $lines[] = "{$name}: {$value}";
        }

        return implode("\r\n", $lines)."\r\n\r\n".$body."\r\n";
    }

    private function inbound(Integration $integration, string $raw, ?string $id = null): ?TicketMessage
    {
        return app(InboundProcessor::class)->process($integration, new FetchedEmail($id ?? uniqid(), $raw, CarbonImmutable::now()));
    }

    // ---------------------------------------------------------------- Integrations page + OAuth via the hub

    public function test_integrations_page_shows_providers_and_hub_state(): void
    {
        $admin = $this->superAdmin();
        $this->actingAs($admin)->get(route('admin.integrations.index'))->assertOk()
            ->assertDontSee('Connect Gmail')->assertDontSee('Connect Outlook')   // no keys, no hub
            ->assertSee('How to set up')->assertSee('Add mailbox')->assertSee('Why the Connect Hub?')
            ->assertSee(route('integrations.hub.callback', 'google'))   // exact redirect URL for Google Cloud
            ->assertSee(route('integrations.hub.consented'));

        $this->microsoftKeys();
        $this->actingAs($admin)->get(route('admin.integrations.index'))->assertSeeText('Connect Outlook / Microsoft 365')->assertSeeText('IT admin approval link');
    }

    public function test_one_click_microsoft_connect_end_to_end_standalone(): void
    {
        $this->microsoftKeys();
        $admin = $this->superAdmin();

        // 1. Admin clicks Connect → signed hand-off to the hub (this app, standalone mode)
        $toHub = $this->actingAs($admin)->post(route('admin.integrations.connect', 'microsoft'))->assertRedirect()->headers->get('Location');
        $this->assertStringContainsString('/integrations-hub/connect?t=', $toHub);

        // 2. Hub checks it and sends the browser to Microsoft with PKCE + state
        $toMicrosoft = $this->get($toHub)->assertRedirect()->headers->get('Location');
        $this->assertStringStartsWith('https://login.microsoftonline.com/common/oauth2/v2.0/authorize?', $toMicrosoft);
        parse_str((string) parse_url($toMicrosoft, PHP_URL_QUERY), $query);
        $this->assertSame('ms-client', $query['client_id']);
        $this->assertSame('S256', $query['code_challenge_method']);
        $this->assertStringContainsString('Mail.ReadWrite', $query['scope']);

        // 3. Microsoft sends the user back; the hub swaps the code and reads the address
        Http::fake([
            'login.microsoftonline.com/*' => Http::response(['access_token' => 'AT-1', 'refresh_token' => 'RT-1', 'expires_in' => 3600, 'scope' => 'Mail.ReadWrite']),
            'graph.microsoft.com/v1.0/me*' => Http::response(['mail' => 'help@acme.test']),
        ]);
        $back = $this->get(route('integrations.hub.callback', ['provider' => 'microsoft', 'code' => 'abc', 'state' => $query['state']]))->assertRedirect()->headers->get('Location');
        $this->assertStringContainsString(route('admin.integrations.callback'), $back);

        Http::assertSent(fn (HttpRequest $r) => str_contains($r->url(), '/token') && $r['grant_type'] === 'authorization_code' && $r['code_verifier'] !== null);

        // 4. Back in the admin: the integration exists, the refresh token stays (encrypted) in the hub table
        $this->actingAs($admin)->get($back)->assertRedirect(route('admin.integrations.index'))->assertSessionHas('success');
        $integration = Integration::query()->sole();
        $this->assertSame('help@acme.test', $integration->account);
        $connection = HubConnection::query()->findOrFail($integration->connection_ref);
        $this->assertSame('RT-1', $connection->refresh_token);
        $this->assertStringNotContainsString('RT-1', (string) \DB::table('hub_connections')->value('refresh_token'));

        // Token for the drivers: cached access token from the hub
        $this->assertSame('AT-1', HubClient::accessToken($integration));
    }

    public function test_connect_callback_rejects_wrong_nonce_and_expired_state(): void
    {
        $this->microsoftKeys();
        $admin = $this->superAdmin();
        $forged = Signer::token(['nonce' => 'not-mine', 'connection' => 'x', 'provider' => 'microsoft'], HubServer::localSecret());
        $this->actingAs($admin)->withSession(['integrations.nonce' => 'mine'])->get(route('admin.integrations.callback', ['hub' => $forged]))
            ->assertRedirect(route('admin.integrations.index'))->assertSessionHas('error');
        $this->assertSame(0, Integration::query()->count());

        $this->get(route('integrations.hub.callback', ['provider' => 'microsoft', 'code' => 'x', 'state' => 'unknown']))->assertStatus(400)->assertSee('expired');
    }

    public function test_hub_refuses_return_address_of_another_site(): void
    {
        $this->microsoftKeys();
        config(['integrations.hub_server' => true]);
        HubInstall::query()->create(['install_id' => 'acme-1', 'name' => 'Acme', 'secret' => 's3cret', 'allowed_hosts' => ['acme.test']]);

        $evil = Signer::token(['install' => 'acme-1', 'provider' => 'microsoft', 'return' => 'https://evil.test/steal', 'nonce' => 'n'], 's3cret');
        $this->get(route('integrations.hub.connect', ['t' => $evil]))->assertStatus(400)->assertSee('not registered');

        $badSignature = Signer::token(['install' => 'acme-1', 'provider' => 'microsoft', 'return' => 'https://acme.test/admin', 'nonce' => 'n'], 'wrong');
        $this->get(route('integrations.hub.connect', ['t' => $badSignature]))->assertStatus(400);

        $ok = Signer::token(['install' => 'acme-1', 'provider' => 'microsoft', 'return' => 'https://acme.test/admin/integrations/callback', 'nonce' => 'n'], 's3cret');
        $this->get(route('integrations.hub.connect', ['t' => $ok]))->assertRedirect();
    }

    public function test_hub_token_endpoint_signed_refresh_and_revoked(): void
    {
        $this->microsoftKeys();
        config(['integrations.hub_server' => true]);
        $install = HubInstall::query()->create(['install_id' => 'acme-1', 'name' => 'Acme', 'secret' => 's3cret', 'allowed_hosts' => ['acme.test']]);
        $connection = HubConnection::query()->create(['hub_install_id' => $install->id, 'provider' => 'microsoft', 'account' => 'a@acme.test', 'refresh_token' => 'RT', 'access_token' => 'old', 'expires_at' => now()->subMinute()]);

        $body = json_encode(['connection' => $connection->id]);
        $call = fn (string $secret) => $this->call('POST', '/api/integrations-hub/token', [], [], [], $this->transformHeadersToServerVars(
            Signer::headers('acme-1', $secret, 'POST', '/api/integrations-hub/token', $body) + ['Content-Type' => 'application/json', 'Accept' => 'application/json']
        ), $body);

        $call('wrong')->assertStatus(401);

        Http::fake(['login.microsoftonline.com/*' => Http::sequence()
            ->push(['access_token' => 'fresh', 'refresh_token' => 'RT2', 'expires_in' => 3600])
            ->push(['error' => 'invalid_grant'], 400)]);
        $call('s3cret')->assertOk()->assertJson(['access_token' => 'fresh', 'account' => 'a@acme.test']);
        $this->assertSame('RT2', $connection->fresh()->refresh_token);   // Microsoft rotates refresh tokens

        // Another install can't use this connection
        HubInstall::query()->create(['install_id' => 'other', 'name' => 'Other', 'secret' => 'x', 'allowed_hosts' => ['o.test']]);
        $this->call('POST', '/api/integrations-hub/token', [], [], [], $this->transformHeadersToServerVars(
            Signer::headers('other', 'x', 'POST', '/api/integrations-hub/token', $body) + ['Content-Type' => 'application/json']
        ), $body)->assertNotFound();

        // User removed access at Microsoft → 410, install shows "Reconnect"
        $connection->fresh()->forceFill(['expires_at' => now()->subMinute()])->save();
        $call('s3cret')->assertStatus(410);
    }

    public function test_install_side_uses_remote_hub_with_signed_calls(): void
    {
        config(['integrations.hub' => ['url' => 'https://connect.example.test', 'install_id' => 'acme-1', 'secret' => 's3cret', 'timeout' => 5]]);
        $integration = $this->mailbox();

        Http::fake(['connect.example.test/api/integrations-hub/token' => Http::sequence()
            ->push(['access_token' => 'from-hub', 'expires_in' => 3500])
            ->push(['message' => 'Access removed'], 410)]);
        $this->assertSame('from-hub', HubClient::accessToken($integration));
        $this->assertSame('from-hub', HubClient::accessToken($integration));   // cached
        Http::assertSentCount(1);
        Http::assertSent(fn (HttpRequest $r) => $r->hasHeader('X-Hub-Signature') && $r->header('X-Hub-Install')[0] === 'acme-1');

        $url = HubClient::connectUrl('google', 'https://acme.test/admin/integrations/callback', 'n1');
        $this->assertStringStartsWith('https://connect.example.test/integrations-hub/connect?t=', $url);

        Cache::flush();
        $this->expectException(ReconnectRequired::class);
        HubClient::accessToken($integration);
    }

    public function test_hub_install_command_prints_env_lines(): void
    {
        config(['integrations.hub_server' => true, 'app.url' => 'https://connect.example.test']);
        Artisan::call('integrations:hub-install', ['name' => 'Acme Pvt Ltd', 'urls' => ['https://acme.test']]);
        $out = Artisan::output();
        $this->assertStringContainsString('INTEGRATIONS_HUB_URL=https://connect.example.test', $out);
        $this->assertMatchesRegularExpression('/INTEGRATIONS_HUB_INSTALL_ID=acme-pvt-ltd-\w{6}/', $out);
        $this->assertSame(['acme.test'], HubInstall::query()->sole()->allowed_hosts);
    }

    // ---------------------------------------------------------------- Drivers

    public function test_outlook_driver_fetches_mime_and_sends_with_threading_headers(): void
    {
        $this->travelTo('2026-12-02 12:00:00');   // the fake email is from 09:00 that day (first sync = last 24 h)
        $integration = $this->mailbox('microsoft');
        Cache::put("integrations:token:{$integration->id}", 'AT', 600);
        $raw = $this->raw('Printer broken', 'It shows error 42.');
        Http::fake([
            'graph.microsoft.com/v1.0/me/mailFolders/inbox/messages*' => Http::response(['value' => [['id' => 'AAA=', 'receivedDateTime' => '2026-12-02T09:00:00Z', 'conversationId' => 'c1']]]),
            'graph.microsoft.com/v1.0/me/messages/AAA%3D/$value' => Http::response($raw),
            'graph.microsoft.com/v1.0/me/messages/AAA%3D' => Http::response([], 200),
            'graph.microsoft.com/v1.0/me/sendMail' => Http::response(null, 202),
        ]);
        Queue::fake();

        $this->assertSame(1, (new FetchMailbox($integration->id))->handle(app(InboundProcessor::class)));
        $ticket = Ticket::query()->sole();
        $this->assertSame('Printer broken', $ticket->subject);
        $this->assertSame('2026-12-02T09:00:00+00:00', $integration->fresh()->setting('cursor'));
        Http::assertSent(fn (HttpRequest $r) => $r->method() === 'PATCH' && $r['isRead'] === true);   // marked read

        // Reply: MIME, base64, to Graph sendMail
        $message = TicketMailer::queueReply($ticket, '<p>Restart it please.</p>', $this->superAdmin());
        TicketMailer::send($message->fresh());
        Http::assertSent(function (HttpRequest $r) use ($message, $ticket) {
            if (! str_ends_with($r->url(), '/sendMail')) {
                return false;
            }
            $mime = base64_decode($r->body());

            return str_contains($mime, 'Message-ID: <'.$message->message_id.'>') && str_contains($mime, 'In-Reply-To:')
                && str_contains($mime, '['.$ticket->reference().']') && str_contains($mime, 'Restart it please');
        });
        $this->assertSame('sent', $message->fresh()->delivery_status);
    }

    public function test_gmail_driver_fetches_and_replies_in_thread(): void
    {
        $this->travelTo('2026-12-02 12:00:00');
        $integration = $this->mailbox('google');
        Cache::put("integrations:token:{$integration->id}", 'AT', 600);
        $raw = $this->raw('Refund', 'Please refund order 9.');
        Http::fake([
            'gmail.googleapis.com/gmail/v1/users/me/messages?*' => Http::response(['messages' => [['id' => 'g1', 'threadId' => 't1']]]),
            'gmail.googleapis.com/gmail/v1/users/me/messages/g1?*' => Http::response(['id' => 'g1', 'threadId' => 't1', 'internalDate' => '1796200000000', 'raw' => rtrim(strtr(base64_encode($raw), '+/', '-_'), '=')]),
            'gmail.googleapis.com/gmail/v1/users/me/messages/g1/modify' => Http::response([]),
            'gmail.googleapis.com/gmail/v1/users/me/messages/send' => Http::response(['id' => 'sent-1']),
        ]);
        Queue::fake();

        (new FetchMailbox($integration->id))->handle(app(InboundProcessor::class));
        $ticket = Ticket::query()->sole();
        $this->assertSame(1796200000, $integration->fresh()->setting('cursor'));
        Http::assertSent(fn (HttpRequest $r) => str_contains($r->url(), 'messages?') && str_contains((string) $r['q'], 'in:inbox -from:me after:'));

        $message = TicketMailer::queueReply($ticket, '<p>Done.</p>', null);
        TicketMailer::send($message->fresh());
        Http::assertSent(fn (HttpRequest $r) => str_ends_with($r->url(), '/messages/send') && $r['threadId'] === 't1' && $r['raw'] !== '');
        $this->assertSame('sent-1', $message->fresh()->external_id);
    }

    public function test_fetch_errors_mark_the_mailbox(): void
    {
        $integration = $this->mailbox('microsoft');
        Cache::put("integrations:token:{$integration->id}", 'AT', 600);
        Http::fake(['graph.microsoft.com/*' => Http::response(['error' => ['message' => 'Server busy']], 503)]);
        (new FetchMailbox($integration->id))->handle(app(InboundProcessor::class));
        $this->assertSame(Integration::ERROR, $integration->fresh()->status);
        $this->assertSame(1, $integration->fresh()->error_count);

        // Back-off: the next scheduled run waits 2 min after an error
        (new FetchMailbox($integration->id))->handle(app(InboundProcessor::class));
        $this->assertSame(1, $integration->fresh()->error_count);
        $this->travel(3)->minutes();

        // Token gone at the hub → "Reconnect needed", and no more fetching until then
        Cache::flush();
        config(['integrations.hub' => ['url' => 'https://connect.example.test', 'install_id' => 'a', 'secret' => 's', 'timeout' => 5]]);
        Http::fake(['connect.example.test/*' => Http::response(['message' => 'Access removed'], 410)]);
        (new FetchMailbox($integration->id))->handle(app(InboundProcessor::class));
        $this->assertSame(Integration::RECONNECT, $integration->fresh()->status);

        Queue::fake();
        Artisan::call('tickets:fetch');
        Queue::assertNothingPushed();
    }

    // ---------------------------------------------------------------- Inbound rules

    public function test_new_email_creates_ticket_with_safe_html_attachment_and_acknowledgement(): void
    {
        Queue::fake();
        $integration = $this->mailbox('imap', ['settings' => ['tickets' => true, 'assign_to' => null]]);
        $raw = "From: \"Ravi K\" <Ravi@Example.com>\r\nTo: support@acme.test\r\nSubject: =?UTF-8?B?SW52b2ljZSDinJQ=?=\r\nMessage-ID: <x1@example.com>\r\nMIME-Version: 1.0\r\nContent-Type: multipart/mixed; boundary=\"b\"\r\n\r\n--b\r\nContent-Type: text/html; charset=utf-8\r\n\r\n<p>Need <b>invoice</b></p><script>alert(1)</script><img src=\"x\" onerror=\"alert(2)\">\r\n--b\r\nContent-Type: application/pdf; name=\"po.pdf\"\r\nContent-Disposition: attachment; filename=\"po.pdf\"\r\nContent-Transfer-Encoding: base64\r\n\r\nJVBERi0xLjQK\r\n--b--\r\n";

        $message = $this->inbound($integration, $raw, 'uid-1');
        $ticket = $message->ticket;
        $this->assertSame('Invoice ✔', $ticket->subject);
        $this->assertSame('ravi@example.com', $ticket->requester_email);
        $this->assertSame('Ravi K', $ticket->requester_name);
        $this->assertStringContainsString('<b>invoice</b>', $message->body_html);
        $this->assertStringNotContainsString('script', $message->body_html);
        $this->assertStringNotContainsString('onerror', $message->body_html);
        $this->assertSame('po.pdf', $message->attachments->sole()->name);
        Storage::disk('tickets')->assertExists($message->attachments->sole()->path);

        $ack = $ticket->messages()->where('type', 'auto')->sole();
        $this->assertStringContainsString($ticket->reference(), $ack->body_html);
        Queue::assertPushed(SendTicketMessage::class, fn ($job) => $job->messageId === $ack->id);

        // Same email again (next run): ignored
        $this->assertNull($this->inbound($integration, $raw, 'uid-1'));
        $this->assertSame(1, Ticket::query()->count());
    }

    public function test_replies_thread_onto_the_ticket_and_reopen_it(): void
    {
        Queue::fake();
        $integration = $this->mailbox('imap');
        $first = $this->inbound($integration, $this->raw('Login issue', 'Cannot log in.'));
        $ticket = $first->ticket;
        $agentReply = TicketMailer::queueReply($ticket, '<p>Try resetting.</p>', $this->superAdmin());
        $ticket->update(['status' => 'resolved', 'resolved_at' => now()]);

        // Normal "Reply" in a mail app: In-Reply-To = our Message-ID
        $reply = $this->inbound($integration, $this->raw('Re: Login issue', "Still broken.\r\n\r\nOn Mon, 1 Dec 2026 at 10:00, Support wrote:\r\n> Try resetting.", ['In-Reply-To' => '<'.$agentReply->message_id.'>']));
        $this->assertSame($ticket->id, $reply->ticket_id);
        $this->assertSame('open', $ticket->fresh()->status);   // reopened
        $this->assertTrue($ticket->fresh()->is_unread);
        $this->assertStringContainsString('Still broken.', $reply->body_html);
        $this->assertStringNotContainsString('Try resetting', $reply->body_html);
        $this->assertStringContainsString('Try resetting', (string) $reply->quoted_html);

        // Subject reference from the same customer works too (headers lost by their mail app)
        $bySubject = $this->inbound($integration, $this->raw('Re: Login issue ['.$ticket->reference().']', 'Any update?'));
        $this->assertSame($ticket->id, $bySubject->ticket_id);

        // …but a stranger guessing the number gets a new ticket
        $stranger = $this->inbound($integration, $this->raw('Re: ['.$ticket->reference().']', 'hi', [], 'x@evil.test'));
        $this->assertNotSame($ticket->id, $stranger->ticket_id);
    }

    public function test_automatic_and_own_emails_are_skipped(): void
    {
        Queue::fake();
        $integration = $this->mailbox('imap');
        $this->assertNull($this->inbound($integration, $this->raw('Out of office', 'Away', ['Auto-Submitted' => 'auto-replied'])));
        $this->assertNull($this->inbound($integration, $this->raw('Weekly news', 'Deals', ['Precedence' => 'bulk'])));
        $this->assertNull($this->inbound($integration, $this->raw('Undelivered', 'Bounce', [], 'MAILER-DAEMON@mx.example.com')));
        $this->assertNull($this->inbound($integration, $this->raw('Copy', 'Our own', [], 'Support <support@acme.test>')));
        $this->assertSame(0, Ticket::query()->count());
    }

    public function test_default_assignee_and_closed_ticket_setting(): void
    {
        Queue::fake();
        $agent = $this->superAdmin();
        $integration = $this->mailbox('imap', ['settings' => ['tickets' => true, 'assign_to' => $agent->id]]);
        $ticket = $this->inbound($integration, $this->raw('Hello', 'Question'))->ticket;
        $this->assertSame($agent->id, $ticket->assigned_to);

        app(SettingsRepository::class)->set(['ticket_reopen_closed' => false]);
        $ticket->update(['status' => 'closed']);
        $reply = $this->inbound($integration, $this->raw('Re: Hello', 'Thanks', ['In-Reply-To' => '<'.$ticket->messages()->first()->message_id.'>']));
        $this->assertSame($ticket->id, $reply->ticket_id);
        $this->assertSame('closed', $ticket->fresh()->status);
    }

    // ---------------------------------------------------------------- Admin screens

    public function test_staff_reply_note_assign_and_attachments(): void
    {
        Queue::fake();
        $admin = $this->superAdmin();
        $integration = $this->mailbox('imap');
        $ticket = $this->inbound($integration, $this->raw('Broken chair', 'The chair arrived broken.'))->ticket;

        $this->actingAs($admin)->get(route('admin.tickets.index'))->assertOk()->assertSee('Broken chair')->assertSee($ticket->reference());
        $this->actingAs($admin)->get(route('admin.tickets.show', $ticket))->assertOk()->assertSee('The chair arrived broken.')->assertSee('Reply to customer');
        $this->assertFalse($ticket->fresh()->is_unread);

        $this->actingAs($admin)->post(route('admin.tickets.reply', $ticket), [
            'body' => '<div>We will send a new one.<script>x</script></div>',
            'cc' => 'boss@acme.test, not-an-email',
            'status' => 'pending',
            'attachments' => [UploadedFile::fake()->create('label.pdf', 20, 'application/pdf')],
        ])->assertRedirect();

        $reply = $ticket->messages()->where('type', 'reply')->sole();
        $this->assertStringContainsString('We will send a new one.', $reply->body_html);
        $this->assertStringNotContainsString('script', $reply->body_html);
        $this->assertSame(['boss@acme.test'], $reply->cc);
        $this->assertSame('queued', $reply->delivery_status);
        $this->assertSame('label.pdf', $reply->attachments->sole()->name);
        Queue::assertPushed(SendTicketMessage::class, fn ($job) => $job->messageId === $reply->id);
        $fresh = $ticket->fresh();
        $this->assertSame('pending', $fresh->status);
        $this->assertSame($admin->id, $fresh->assigned_to);   // first responder owns it
        $this->assertNotNull($fresh->first_response_at);

        $this->actingAs($admin)->post(route('admin.tickets.note', $ticket), ['note' => 'Courier is DHL'])->assertRedirect();
        $this->assertSame(1, $ticket->messages()->where('type', 'note')->count());
        Queue::assertPushed(SendTicketMessage::class, 2);   // ack + reply; notes are never emailed

        $this->actingAs($admin)->patch(route('admin.tickets.update', $ticket), ['priority' => 'urgent', 'status' => 'resolved'])->assertRedirect();
        $this->assertSame('urgent', $ticket->fresh()->priority);
        $this->assertNotNull($ticket->fresh()->resolved_at);

        $file = $reply->attachments->sole();
        $this->actingAs($admin)->get(route('admin.tickets.attachment', $file))->assertOk()->assertHeader('X-Content-Type-Options', 'nosniff');
        $this->actingAs($this->userWithRole('editor'))->get(route('admin.tickets.attachment', $file))->assertForbidden();
        $this->actingAs($this->userWithRole('editor'))->get(route('admin.tickets.index'))->assertForbidden();
    }

    public function test_manual_ticket_and_failed_reply_retry(): void
    {
        Queue::fake();
        $admin = $this->superAdmin();
        $this->actingAs($admin)->post(route('admin.tickets.store'), [
            'requester_email' => 'walkin@example.com', 'requester_name' => 'Walk In', 'subject' => 'Called about warranty',
            'body' => '<div>Your warranty runs till 2027.</div>', 'priority' => 'normal', 'send_email' => '1',
        ])->assertRedirect();
        $ticket = Ticket::query()->sole();
        $this->assertSame('manual', $ticket->channel);
        $this->assertSame('pending', $ticket->status);
        $message = $ticket->messages()->sole();

        // Sending fails for good → marked, then "Try again" re-queues it
        (new SendTicketMessage($message->id))->failed(new \RuntimeException('SMTP down'));
        $this->assertSame('failed', $message->fresh()->delivery_status);
        $this->actingAs($admin)->get(route('admin.tickets.show', $ticket))->assertSeeText('Not sent: SMTP down');
        $this->actingAs($admin)->post(route('admin.tickets.retry', [$ticket, $message]))->assertRedirect();
        $this->assertSame('queued', $message->fresh()->delivery_status);
    }

    public function test_imap_mailbox_form_tests_before_saving(): void
    {
        $this->actingAs($this->superAdmin())->post(route('admin.integrations.imap.store'), [
            'email' => 'help@acme.test', 'imap_host' => '127.0.0.1', 'imap_port' => 9, 'imap_encryption' => 'none',
            'username' => 'help@acme.test', 'password' => 'x', 'smtp_host' => '127.0.0.1', 'smtp_port' => 9, 'smtp_encryption' => 'none',
        ])->assertSessionHasErrors('imap_host');
        $this->assertSame(0, Integration::query()->count());
    }

    /** Real IMAP + SMTP round trip when a local test server runs (Dovecot on 1143, SMTP catcher on 1025). */
    public function test_real_imap_mailbox_round_trip(): void
    {
        $socket = @fsockopen('127.0.0.1', 1143, $errno, $errstr, 1);
        if (! $socket) {
            $this->markTestSkipped('No local IMAP test server.');
        }
        fclose($socket);
        Queue::fake();

        $this->actingAs($this->superAdmin())->post(route('admin.integrations.imap.store'), [
            'email' => 'support@acme.test', 'imap_host' => '127.0.0.1', 'imap_port' => 1143, 'imap_encryption' => 'none',
            'username' => 'support@acme.test', 'password' => 'secret123', 'smtp_host' => '127.0.0.1', 'smtp_port' => 1025, 'smtp_encryption' => 'none',
        ])->assertSessionHasNoErrors()->assertRedirect();
        $integration = Integration::query()->sole();
        $this->assertSame('secret123', $integration->credentials['password']);
        $this->assertStringNotContainsString('secret123', (string) \DB::table('integrations')->value('credentials'));

        (new FetchMailbox($integration->id))->handle(app(InboundProcessor::class));
        $this->assertSame(Integration::CONNECTED, $integration->fresh()->status);
        $this->assertNotNull($integration->fresh()->setting('last_uid'));
    }

    // ---------------------------------------------------------------- Assignment rules

    private function agentRole(): void
    {
        $role = Role::query()->firstOrCreate(['name' => 'ticket-agent', 'guard_name' => 'web']);
        $role->syncPermissions(['tickets.view', 'tickets.reply', 'tickets.manage']);
    }

    public function test_mailbox_shares_new_tickets_between_a_role(): void
    {
        Queue::fake();
        Notification::fake();
        $this->agentRole();
        $anu = $this->userWithRole('ticket-agent', ['name' => 'Anu']);
        $ravi = $this->userWithRole('ticket-agent', ['name' => 'Ravi']);
        $this->userWithRole('ticket-agent', ['name' => 'Gone', 'status' => 'inactive']);   // never picked
        $integration = $this->mailbox('imap', ['settings' => ['tickets' => true, 'assign_to' => 'role:ticket-agent']]);

        $first = $this->inbound($integration, $this->raw('One', 'x'))->ticket;
        $second = $this->inbound($integration, $this->raw('Two', 'x'))->ticket;
        $this->assertEqualsCanonicalizing([$anu->id, $ravi->id], [$first->assigned_to, $second->assigned_to]);   // one each

        $first->update(['status' => 'resolved']);   // whoever had "One" now has fewer open tickets
        $third = $this->inbound($integration, $this->raw('Three', 'x'))->ticket;
        $this->assertSame($first->assigned_to, $third->assigned_to);

        // Only the assignee is notified about an assigned new ticket, not every admin
        Notification::assertSentTo(User::find($third->assigned_to), AdminAlert::class, fn ($n) => str_contains($n->message, $third->reference()));
        Notification::assertNotSentTo($this->superAdmin(), AdminAlert::class);
    }

    public function test_agent_can_reassign_and_the_history_shows_it(): void
    {
        Queue::fake();
        Notification::fake();
        $this->agentRole();
        $anu = $this->userWithRole('ticket-agent', ['name' => 'Anu']);
        $ravi = $this->userWithRole('ticket-agent', ['name' => 'Ravi']);
        $integration = $this->mailbox('imap', ['settings' => ['tickets' => true, 'assign_to' => $anu->id]]);
        $ticket = $this->inbound($integration, $this->raw('Help', 'x'))->ticket;
        $this->assertSame($anu->id, $ticket->assigned_to);

        // Anu (agent, tickets.manage) hands it to Ravi
        $this->actingAs($anu)->patch(route('admin.tickets.update', $ticket), ['assigned_to' => $ravi->id])->assertRedirect();
        $this->assertSame($ravi->id, $ticket->fresh()->assigned_to);
        $this->assertSame('Anu assigned this to Ravi', $ticket->messages()->where('type', 'event')->value('body_text'));
        Notification::assertSentTo($ravi, AdminAlert::class, fn ($n) => str_contains($n->message, 'Anu assigned'));
        $this->actingAs($ravi)->get(route('admin.tickets.show', $ticket))->assertOk()->assertSee('Anu assigned this to Ravi');

        // The mailbox setting form accepts roles and people, nothing else
        $admin = $this->superAdmin();
        $this->actingAs($admin)->patch(route('admin.integrations.update', $integration), ['name' => 'Support', 'tickets' => 1, 'assign_to' => 'role:ticket-agent'])->assertSessionHasNoErrors();
        $this->assertSame('role:ticket-agent', $integration->fresh()->setting('assign_to'));
        $this->actingAs($admin)->patch(route('admin.integrations.update', $integration), ['name' => 'Support', 'assign_to' => 'role:nope'])->assertSessionHasErrors('assign_to');
        $this->actingAs($admin)->get(route('admin.integrations.index'))->assertSeeText('Role: Ticket Agent (2 people)');
    }

    public function test_settings_switch_hides_a_provider_and_blocks_connecting(): void
    {
        $this->microsoftKeys();
        $admin = $this->superAdmin();
        app(SettingsRepository::class)->set(['integrations_microsoft' => false]);

        $this->actingAs($admin)->get(route('admin.integrations.index'))->assertOk()
            ->assertDontSee('Outlook / Microsoft 365')->assertSee('Gmail')->assertSee('Other email (IMAP)');
        $this->actingAs($admin)->post(route('admin.integrations.connect', 'microsoft'))->assertNotFound();

        app(SettingsRepository::class)->set(['integrations_microsoft' => true]);
        $this->actingAs($admin)->post(route('admin.integrations.connect', 'microsoft'))->assertRedirect();
    }
}
