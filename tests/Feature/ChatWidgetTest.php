<?php

namespace Tests\Feature;

use App\Core\Settings\SettingsRepository;
use App\Modules\Tickets\Jobs\SendTicketMessage;
use App\Modules\Tickets\Models\Ticket;
use App\Notifications\AdminAlert;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class ChatWidgetTest extends TestCase
{
    private function enable(array $extra = []): void
    {
        app(SettingsRepository::class)->set($extra + ['chat_widget_enabled' => true]);
    }

    private function startChat(array $data = []): array
    {
        return $this->postJson('/api/v1/content/chat/start', $data + ['name' => 'Priya', 'email' => 'Priya@Example.com', 'message' => 'Do you deliver to Coimbatore?', 'page' => '/services'])
            ->assertCreated()->json();
    }

    public function test_off_by_default_and_script_is_served(): void
    {
        $this->getJson('/api/v1/content/chat/config')->assertOk()->assertJsonPath('data.enabled', false);
        $this->postJson('/api/v1/content/chat/start', ['name' => 'a', 'email' => 'a@b.c', 'message' => 'x'])->assertNotFound();
        $this->get('/')->assertDontSee('chat-widget.js');

        $this->get('/chat-widget.js')->assertOk()->assertHeader('Content-Type', 'application/javascript; charset=utf-8')->assertSee('/api/v1/content/chat', false);

        $this->enable(['chat_widget_title' => 'Talk to us', 'chat_widget_color' => '#ff0055']);
        $this->getJson('/api/v1/content/chat/config')->assertJsonPath('data.enabled', true)->assertJsonPath('data.title', 'Talk to us')->assertJsonPath('data.color', '#ff0055');
        $this->get('/')->assertSee(route('chat-widget.js'), false);
    }

    public function test_visitor_starts_chat_and_it_becomes_a_ticket(): void
    {
        Queue::fake();
        Notification::fake();
        $this->enable();
        $boss = $this->superAdmin();

        $res = $this->startChat();
        $this->assertSame(48, strlen($res['token']));
        $this->assertSame('visitor', $res['messages'][0]['from']);

        $ticket = Ticket::query()->sole();
        $this->assertSame('chat', $ticket->channel);
        $this->assertSame('priya@example.com', $ticket->requester_email);
        $this->assertSame('/services', $ticket->page);
        $this->assertStringStartsWith('Website chat: Do you deliver', $ticket->subject);
        $this->assertSame(hash('sha256', $res['token']), $ticket->chat_token);   // only the hash is stored
        Queue::assertNotPushed(SendTicketMessage::class);   // no email acknowledgement for chats
        Notification::assertSentTo($boss, AdminAlert::class);

        // Validation + honeypot
        $this->postJson('/api/v1/content/chat/start', ['name' => 'x', 'email' => 'bad', 'message' => ''])->assertUnprocessable()->assertJsonValidationErrors(['email', 'message']);
        $this->postJson('/api/v1/content/chat/start', ['name' => 'Bot', 'email' => 'b@spam.test', 'message' => 'spam', 'website' => 'x'])->assertCreated();
        $this->assertSame(1, Ticket::query()->count());
    }

    public function test_conversation_live_in_chat_and_email_when_visitor_left(): void
    {
        Queue::fake();
        $this->enable();
        $token = $this->startChat()['token'];
        $ticket = Ticket::query()->sole();
        $admin = $this->superAdmin();
        $headers = ['X-Chat-Token' => $token];

        // Visitor writes again
        $this->withHeaders($headers)->postJson('/api/v1/content/chat/messages', ['body' => 'Also, cash on delivery?'])->assertCreated();
        $this->assertSame(2, $ticket->messages()->where('type', 'customer')->count());

        // Agent replies while the visitor is in the chat → shown in the chat, not emailed
        $this->actingAs($admin)->post(route('admin.tickets.reply', $ticket), ['body' => '<div>Yes, we deliver there.</div>', 'status' => 'pending'])->assertRedirect();
        $reply = $ticket->messages()->where('type', 'reply')->sole();
        $this->assertSame('chat', $reply->delivery_status);
        Queue::assertNotPushed(SendTicketMessage::class);
        $this->actingAs($admin)->get(route('admin.tickets.show', $ticket))->assertOk()->assertSee('Shown in the chat');

        $live = $this->withHeaders($headers)->getJson('/api/v1/content/chat/messages?after=0')->assertOk();
        $this->assertStringContainsString('no-store', (string) $live->headers->get('Cache-Control'));   // browsers must never reuse it
        $msgs = $live->json('messages');
        $last = end($msgs);
        $this->assertSame('agent', $last['from']);
        $this->assertSame('Yes, we deliver there.', $last['text']);
        $this->assertSame($admin->name, $last['name']);

        // Notes and history lines are never shown to the visitor
        $this->actingAs($admin)->post(route('admin.tickets.note', $ticket), ['note' => 'VIP customer']);
        $this->actingAs($admin)->patch(route('admin.tickets.update', $ticket), ['priority' => 'high']);
        $after = $this->withHeaders($headers)->getJson('/api/v1/content/chat/messages?after='.$last['id'])->json('messages');
        $this->assertSame([], $after, json_encode($after));

        // Visitor left (no polling for minutes) → the next reply is emailed
        $ticket->forceFill(['visitor_last_seen_at' => now()->subMinutes(10)])->save();
        $this->actingAs($admin)->post(route('admin.tickets.reply', $ticket), ['body' => '<div>COD is available.</div>', 'status' => 'pending'])->assertRedirect();
        $emailed = $ticket->messages()->where('type', 'reply')->reorder('id', 'desc')->first();
        $this->assertSame('queued', $emailed->delivery_status);
        Queue::assertPushed(SendTicketMessage::class, fn ($job) => $job->messageId === $emailed->id);

        // Visitor writes again while it's waiting on them → same ticket, back to open; agent's page refreshes live
        $this->withHeaders($headers)->postJson('/api/v1/content/chat/messages', ['body' => 'Thanks!'])->assertCreated();
        $this->assertSame('open', $ticket->fresh()->status);
        $this->actingAs($admin)->getJson(route('admin.tickets.thread', $ticket))->assertOk()->assertJsonStructure(['key', 'html', 'online'])
            ->assertJsonPath('online', true)->assertSee('Thanks!');

        // Agent resolves it → the chat has ended for the visitor; the next question is a NEW ticket
        $ticket->update(['status' => 'resolved']);
        $this->withHeaders($headers)->getJson('/api/v1/content/chat/messages')->assertOk()->assertJsonPath('ended', true);
        $this->assertFalse($ticket->fresh()->visitorOnline());   // no "Live" badge on an ended chat
        $this->withHeaders($headers)->postJson('/api/v1/content/chat/messages', ['body' => 'One more question'])->assertStatus(409)->assertJsonPath('ended', true);
        $this->assertSame('resolved', $ticket->fresh()->status);   // old ticket untouched

        $this->startChat(['message' => 'Do you also do websites?']);
        $this->assertSame(2, Ticket::query()->where('requester_email', 'priya@example.com')->count());
    }

    public function test_tokens_are_private_and_rules_apply(): void
    {
        Queue::fake();
        $this->enable(['chat_widget_email_away' => false]);
        $this->startChat();
        $this->withHeaders(['X-Chat-Token' => 'wrong-token-wrong-token-wrong'])->getJson('/api/v1/content/chat/messages')->assertNotFound();
        $this->getJson('/api/v1/content/chat/messages')->assertNotFound();

        // Email-when-away off: replies always stay in the chat
        $ticket = Ticket::query()->sole();
        $ticket->forceFill(['visitor_last_seen_at' => now()->subHour()])->save();
        $this->actingAs($this->superAdmin())->post(route('admin.tickets.reply', $ticket), ['body' => '<div>Hello</div>', 'status' => 'pending']);
        $this->assertSame('chat', $ticket->messages()->where('type', 'reply')->sole()->delivery_status);

        // Widget switched off: API closed
        app(SettingsRepository::class)->set(['chat_widget_enabled' => false]);
        $this->getJson('/api/v1/content/chat/messages')->assertNotFound();
    }

    public function test_new_chats_follow_the_assignment_rule_and_card_saves(): void
    {
        Queue::fake();
        $role = Role::query()->firstOrCreate(['name' => 'ticket-agent', 'guard_name' => 'web']);
        $role->syncPermissions(['tickets.view', 'tickets.reply', 'tickets.manage']);
        $agent = $this->userWithRole('ticket-agent', ['name' => 'Anu']);
        $admin = $this->superAdmin();

        $this->actingAs($admin)->get(route('admin.integrations.index'))->assertOk()->assertSee('Website chat')->assertSee('Show the chat bubble on the website');
        $this->actingAs($admin)->patch(route('admin.tickets.chat-widget'), [
            'chat_widget_enabled' => 1, 'chat_widget_title' => 'Need help?', 'chat_widget_color' => '#112233',
            'chat_widget_assign_to' => 'role:ticket-agent', 'chat_widget_email_away' => 1,
        ])->assertSessionHasNoErrors()->assertRedirect();
        $this->actingAs($admin)->patch(route('admin.tickets.chat-widget'), ['chat_widget_color' => 'red'])->assertSessionHasErrors('chat_widget_color');
        $this->actingAs($agent)->patch(route('admin.tickets.chat-widget'), ['chat_widget_enabled' => 0])->assertForbidden();

        auth()->logout();
        $this->startChat();
        $this->assertSame($agent->id, Ticket::query()->sole()->assigned_to);
        $this->actingAs($admin)->get(route('admin.tickets.show', Ticket::query()->sole()))->assertOk()->assertSee('Website chat')->assertSee('Visitor is in the chat');
    }
}
