<?php

namespace Tests\Feature;

use App\Core\Settings\SettingsRepository;
use App\Modules\Faqs\Models\Faq;
use App\Modules\Tickets\Events\TicketUpdated;
use App\Modules\Tickets\Jobs\EmailUnseenChatReply;
use App\Modules\Tickets\Jobs\SendTicketMessage;
use App\Modules\Tickets\Models\ChatBotNode;
use App\Modules\Tickets\Models\Ticket;
use App\Modules\Tickets\Support\TicketRealtime;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

/** Review fixes: unseen replies, WebSockets, efficiency, FAQ formatting. */
class ChatRealtimeTest extends TestCase
{
    private const API = '/api/v1/content/chat';

    protected function setUp(): void
    {
        parent::setUp();
        app(SettingsRepository::class)->set(['chat_widget_enabled' => true]);
        Notification::fake();
    }

    private function chat(): array
    {
        return $this->postJson(self::API.'/start', ['name' => 'Priya', 'email' => 'priya@example.com', 'message' => 'Hi'])->assertCreated()->json();
    }

    private function reverb(): void
    {
        config(['broadcasting.default' => 'reverb', 'broadcasting.connections.reverb.key' => 'k1', 'starter.reverb_public' => ['host' => 'ws.example.com', 'port' => 443, 'scheme' => 'https']]);
    }

    public function test_reply_the_visitor_never_fetched_is_emailed_later(): void
    {
        config(['queue.default' => 'redis']);   // a real queue (the "sync" one ignores delays)
        Queue::fake();
        $this->actingAs($this->superAdmin());
        $res = $this->chat();
        $ticket = Ticket::query()->sole();

        // Visitor is there → shown in the chat, and a check is scheduled
        $this->post(route('admin.tickets.reply', $ticket), ['body' => '<p>Yes we deliver</p>', 'status' => 'pending']);
        $reply = $ticket->messages()->where('type', 'reply')->sole();
        $this->assertSame('chat', $reply->delivery_status);
        Queue::assertPushed(EmailUnseenChatReply::class, fn ($job) => $job->messageId === $reply->id && $job->delay !== null);

        // Run too early (queue ignoring the delay) → nothing happens
        (new EmailUnseenChatReply($reply->id))->handle();
        $this->assertSame('chat', $reply->fresh()->delivery_status);

        // They left before fetching it → emailed, with a history line
        $this->travel(4)->minutes();
        (new EmailUnseenChatReply($reply->id))->handle();
        $this->assertSame('queued', $reply->fresh()->delivery_status);
        Queue::assertPushed(SendTicketMessage::class, fn ($job) => $job->messageId === $reply->id);
        $this->assertStringContainsString('left before seeing', $ticket->messages()->where('type', 'event')->reorder('id', 'desc')->value('body_text'));

        // Fetched in time → not emailed
        $this->getJson(self::API.'/messages?after=0', ['X-Chat-Token' => $res['token']])->assertOk();   // back in the chat
        $this->post(route('admin.tickets.reply', $ticket), ['body' => '<p>Anything else?</p>', 'status' => 'pending']);
        $second = $ticket->messages()->where('type', 'reply')->reorder('id', 'desc')->first();
        $this->getJson(self::API.'/messages?after=0', ['X-Chat-Token' => $res['token']])->assertOk();   // fetched, but tab hidden / panel closed
        $this->assertNull($second->fresh()->sent_at);
        $this->getJson(self::API.'/messages?after='.$second->id.'&seen='.$second->id, ['X-Chat-Token' => $res['token']])->assertOk();   // looked at it
        $this->assertNotNull($second->fresh()->sent_at);
        (new EmailUnseenChatReply($second->id))->handle();
        $this->assertSame('chat', $second->fresh()->delivery_status);

        // "Email when left" off → never emailed
        app(SettingsRepository::class)->set(['chat_widget_email_away' => false]);
        $third = $ticket->messages()->create(['type' => 'reply', 'body_text' => 'x', 'body_html' => 'x', 'delivery_status' => 'chat']);
        $this->travel(5)->minutes();
        (new EmailUnseenChatReply($third->id))->handle();
        $this->assertSame('chat', $third->fresh()->delivery_status);
    }

    public function test_websocket_nudges_when_reverb_is_on(): void
    {
        Queue::fake();
        $this->getJson(self::API.'/config')->assertJsonPath('data.realtime', null);   // polling only

        $this->reverb();
        Event::fake([TicketUpdated::class]);
        $this->getJson(self::API.'/config')->assertJsonPath('data.realtime', ['key' => 'k1', 'host' => 'ws.example.com', 'port' => 443, 'tls' => true]);

        $res = $this->chat();
        $ticket = Ticket::query()->sole();
        $channel = TicketRealtime::visitorChannel($ticket);
        $this->assertSame($channel, $res['channel']);
        $this->assertStringStartsWith('lkchat.', $channel);
        $this->assertStringNotContainsString($ticket->chat_token, $channel);   // not the stored hash either
        $this->getJson(self::API.'/messages', ['X-Chat-Token' => $res['token']])->assertJsonPath('channel', $channel);

        Event::assertDispatched(TicketUpdated::class, function (TicketUpdated $e) use ($channel, $ticket) {
            $names = array_map(fn ($c) => $c->name, $e->broadcastOn());

            return $e->what === 'message' && $names === [$channel, 'private-tickets.'.$ticket->id, 'private-tickets'] && $e->broadcastWith() === ['what' => 'message'];
        });

        // Internal note: agents only. Resolve: visitor too (their chat ends at once).
        Event::fake([TicketUpdated::class]);
        $this->actingAs($this->superAdmin())->post(route('admin.tickets.note', $ticket), ['note' => 'secret']);
        Event::assertDispatched(TicketUpdated::class, fn (TicketUpdated $e) => count($e->broadcastOn()) === 2);   // ticket page + list, not the visitor
        $ticket->update(['status' => 'resolved']);
        Event::assertDispatched(TicketUpdated::class, fn (TicketUpdated $e) => $e->what === 'status' && count($e->broadcastOn()) === 3);

        // Reverb down → paused for a minute, chat keeps working
        Event::fake([TicketUpdated::class]);
        Cache::put('tickets.realtime.down', true, 60);
        $this->chat();
        Event::assertNotDispatched(TicketUpdated::class);
    }

    public function test_admin_thread_skips_rendering_when_nothing_changed(): void
    {
        Queue::fake();
        $this->actingAs($this->superAdmin());
        $res = $this->chat();
        $ticket = Ticket::query()->sole();

        $first = $this->getJson(route('admin.tickets.thread', $ticket))->assertOk()->json();
        $this->assertNotNull($first['html']);
        $this->getJson(route('admin.tickets.thread', [$ticket, 'key' => $first['key']]))->assertJsonPath('html', null)->assertJsonPath('key', $first['key']);

        $this->postJson(self::API.'/messages', ['body' => 'Hello again'], ['X-Chat-Token' => $res['token']])->assertCreated();
        $next = $this->getJson(route('admin.tickets.thread', [$ticket, 'key' => $first['key']]))->json();
        $this->assertNotSame($first['key'], $next['key']);
        $this->assertStringContainsString('Hello again', $next['html']);
    }

    public function test_polling_limit_is_per_chat_not_per_office_ip(): void
    {
        Queue::fake();
        $tokens = [$this->chat()['token'], $this->chat()['token'], $this->chat()['token']];

        // 3 chats × 45 polls = 135 from one IP: over the old 120/min-per-IP limit, fine now.
        for ($i = 0; $i < 45; $i++) {
            foreach ($tokens as $token) {
                $this->getJson(self::API.'/messages', ['X-Chat-Token' => $token])->assertOk();
            }
        }
        // One chat polling far too often is still limited (the widget polls at most 15/min).
        for ($i = 0; $i < 16; $i++) {
            $last = $this->getJson(self::API.'/messages', ['X-Chat-Token' => $tokens[0]]);
        }
        $last->assertStatus(429);
    }

    public function test_faq_answers_keep_paragraphs_and_links_and_forms_get_a_clear_subject(): void
    {
        Queue::fake();
        $faq = Faq::query()->create(['question' => 'How do refunds work?', 'group_name' => 'Returns',
            'answer' => '<div>Refunds take 5&ndash;7 days.</div><ul><li>Bank: 5 days</li><li>UPI: 1 day</li></ul><p>Read the <a href="https://shop.example.com/refunds">refund policy</a>.</p>']);

        $reply = $this->getJson(self::API.'/bot?node=f:'.$faq->id)->json('data');
        $this->assertSame("Refunds take 5–7 days.\n• Bank: 5 days\n• UPI: 1 day\nRead the refund policy.", $reply['text']);
        $this->assertSame(['url' => 'https://shop.example.com/refunds', 'label' => 'refund policy ↗'], $reply['buttons'][0]);

        $this->assertStringContainsString('5–7 days', $this->postJson(self::API.'/bot/search', ['q' => 'upi refund'])->json('data.text'));   // tags don't glue words

        $form = ChatBotNode::query()->create(['label' => 'Request a callback', 'type' => 'form', 'config' => ['fields' => 'phone | Phone | tel | required']]);
        $this->postJson(self::API.'/start', ['name' => 'Ravi', 'email' => 'ravi@example.com', 'node' => 'n'.$form->id, 'fields' => ['phone' => '98765']])->assertCreated();
        $this->assertSame('Request a callback · Ravi', Ticket::query()->latest('id')->value('subject'));
    }

    public function test_reply_time_setting_reaches_the_widget(): void
    {
        $this->actingAs($this->superAdmin())->patch(route('admin.tickets.chat-widget'), ['chat_widget_enabled' => 1, 'chat_widget_reply_time' => 'We usually reply within an hour']);
        $this->getJson(self::API.'/config')->assertJsonPath('data.reply_time', 'We usually reply within an hour');
    }

    public function test_sync_queue_never_emails_chat_replies_straight_away(): void
    {
        config(['queue.default' => 'sync']);
        Queue::fake();
        $this->actingAs($this->superAdmin());
        $this->chat();
        $ticket = Ticket::query()->sole();

        $this->post(route('admin.tickets.reply', $ticket), ['body' => '<p>Hi!</p>', 'status' => 'pending']);
        $this->assertSame('chat', $ticket->messages()->where('type', 'reply')->value('delivery_status'));
        Queue::assertNotPushed(EmailUnseenChatReply::class);
    }
}
