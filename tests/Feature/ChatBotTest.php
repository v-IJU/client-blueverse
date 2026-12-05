<?php

namespace Tests\Feature;

use App\Core\Settings\SettingsRepository;
use App\Modules\Faqs\Models\Faq;
use App\Modules\Tickets\Models\ChatBotEvent;
use App\Modules\Tickets\Models\ChatBotNode;
use App\Modules\Tickets\Models\Ticket;
use App\Modules\Tickets\Support\Bot\ChatBot;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

class ChatBotTest extends TestCase
{
    private const API = '/api/v1/content/chat';

    protected function setUp(): void
    {
        parent::setUp();
        app(SettingsRepository::class)->set(['chat_widget_enabled' => true]);
        Queue::fake();
        Notification::fake();
    }

    private function faqs(): void
    {
        Faq::query()->create(['question' => 'How long does a refund take?', 'answer' => '<p>Refunds reach your bank in 5–7 working days.</p>', 'group_name' => 'Returns']);
        Faq::query()->create(['question' => 'Can I return a sale item?', 'answer' => 'Yes, within 14 days.', 'group_name' => 'Returns']);
        Faq::query()->create(['question' => 'Do you deliver to Coimbatore?', 'answer' => 'Yes, in 2 days.', 'group_name' => 'Delivery']);
    }

    private function ids(array $reply): array
    {
        return array_column($reply['buttons'], 'id');
    }

    public function test_without_a_menu_faq_groups_are_the_buttons(): void
    {
        $this->getJson(self::API.'/config')->assertJsonPath('data.bot', false);   // nothing to offer yet
        $this->faqs();
        $this->getJson(self::API.'/config')->assertJsonPath('data.bot', true);

        $main = $this->getJson(self::API.'/bot')->assertOk()->assertHeader('Cache-Control', 'no-store, private')->json('data');
        $this->assertSame(['g:Delivery', 'g:Returns', 'search', 'handoff'], $this->ids($main));

        $group = $this->getJson(self::API.'/bot?node='.urlencode('g:Returns'))->json('data');
        $this->assertCount(2, array_filter($this->ids($group), fn ($id) => str_starts_with((string) $id, 'f:')));
        $this->assertContains('handoff', $this->ids($group));   // never a dead end

        $faq = Faq::query()->where('question', 'like', 'How long%')->value('id');
        $answer = $this->getJson(self::API.'/bot?node=f:'.$faq)->json('data');
        $this->assertSame('Refunds reach your bank in 5–7 working days.', $answer['text']);   // HTML stripped
        $this->assertSame(['yes:'.$faq, 'no:'.$faq, 'main', 'handoff'], $this->ids($answer));

        app(SettingsRepository::class)->set(['chat_bot_enabled' => false]);
        $this->getJson(self::API.'/config')->assertJsonPath('data.bot', false);
    }

    public function test_typed_questions_search_faqs_and_misses_are_logged(): void
    {
        $this->faqs();

        $hit = $this->postJson(self::API.'/bot/search', ['q' => 'refund how long?'])->assertOk()->json('data');
        $this->assertStringContainsString('5–7 working days', $hit['text']);
        $this->assertNotNull($hit['faq']);

        $hit = $this->postJson(self::API.'/bot/search', ['q' => 'delivering to coimbatore'])->json('data');
        $this->assertStringContainsString('2 days', $hit['text']);   // "delivering" ≈ "deliver"

        // Weak single match (only "return" matches): suggested, never answered as if it were the answer
        $weak = $this->postJson(self::API.'/bot/search', ['q' => 'return gift voucher'])->json('data');
        $this->assertSame('Is this what you mean?', $weak['text']);
        $this->assertNull($weak['faq']);
        $this->assertContains('f:'.Faq::query()->where('question', 'like', 'Can I return%')->value('id'), $this->ids($weak));
        $this->assertContains('handoff', $this->ids($weak));

        $miss = $this->postJson(self::API.'/bot/search', ['q' => 'Do you sell gift cards', 'context' => 'shop<1>'])->json('data');
        $this->assertSame(['handoff', 'main'], $this->ids($miss));
        $event = ChatBotEvent::query()->sole();
        $this->assertSame(['unanswered', 'Do you sell gift cards', 'shop1'], [$event->type, $event->query, $event->context]);

        // Feedback buttons
        $faq = (int) $hit['faq'];
        $this->getJson(self::API.'/bot?node=yes:'.$faq.'&q=delivering')->assertOk();
        $no = $this->getJson(self::API.'/bot?node=no:'.$faq)->json('data');
        $this->assertSame('handoff', $no['buttons'][0]['id']);
        $this->assertSame(1, ChatBotEvent::query()->where('type', 'helpful')->where('faq_id', $faq)->where('query', 'delivering')->count());
        $this->assertSame(1, ChatBotEvent::query()->where('type', 'not_helpful')->count());
    }

    public function test_built_menu_with_contexts_links_and_answers(): void
    {
        $menu = ChatBotNode::query()->create(['label' => 'Fees', 'type' => 'menu', 'content' => 'About fees:', 'sort_order' => 1]);
        ChatBotNode::query()->create(['parent_id' => $menu->id, 'label' => 'Due dates', 'type' => 'answer', 'content' => 'Fees are due on the 10th.']);
        ChatBotNode::query()->create(['parent_id' => $menu->id, 'label' => 'Pay online', 'type' => 'link', 'config' => ['url' => 'https://pay.example.com']]);
        ChatBotNode::query()->create(['parent_id' => $menu->id, 'label' => 'Bad', 'type' => 'link', 'config' => ['url' => 'javascript:alert(1)']]);
        ChatBotNode::query()->create(['label' => 'Hidden', 'type' => 'answer', 'is_active' => false]);
        ChatBotNode::query()->create(['label' => 'Uniforms', 'type' => 'answer', 'content' => 'School 12 uniforms', 'context' => 'school-12']);

        $main = $this->getJson(self::API.'/bot')->json('data');
        $this->assertSame(['n'.$menu->id, 'handoff'], $this->ids($main));

        $fees = $this->getJson(self::API.'/bot?node=n'.$menu->id)->json('data');
        $this->assertSame('About fees:', $fees['text']);
        $this->assertSame('https://pay.example.com', $fees['buttons'][1]['url']);
        $this->assertNotContains('javascript:alert(1)', array_column($fees['buttons'], 'url'));   // unsafe links dropped

        $school = $this->getJson(self::API.'/bot?context=school-12')->json('data');
        $this->assertSame('Uniforms', $school['buttons'][0]['label']);
        $this->assertSame('Fees', $this->getJson(self::API.'/bot?context=unknown')->json('data.buttons.0.label'));   // falls back to the default
    }

    public function test_project_action_and_webhook_lookups(): void
    {
        $ticket = Ticket::query()->create(['subject' => 'Late order', 'requester_email' => 'priya@example.com', 'status' => 'pending', 'channel' => 'email', 'last_activity_at' => now()]);
        $action = ChatBotNode::query()->create(['label' => 'My request', 'type' => 'action', 'config' => ['action' => 'ticket-status']]);

        $form = $this->getJson(self::API.'/bot?node=n'.$action->id)->json('data');
        $this->assertSame(['reference', 'email'], array_column($form['input']['fields'], 'name'));
        $this->assertFalse($form['input']['ticket']);

        $this->postJson(self::API.'/bot/run', ['node' => 'n'.$action->id, 'fields' => ['reference' => '']])->assertStatus(422);
        $wrong = $this->postJson(self::API.'/bot/run', ['node' => 'n'.$action->id, 'fields' => ['reference' => $ticket->reference(), 'email' => 'other@example.com']])->json('data.text');
        $this->assertStringContainsString("couldn't find", $wrong);
        $right = $this->postJson(self::API.'/bot/run', ['node' => 'n'.$action->id, 'fields' => ['reference' => $ticket->reference(), 'email' => 'Priya@example.com']])->json('data.text');
        $this->assertStringContainsString('waiting for your reply', $right);

        Http::fake(['hooks.example.com/*' => Http::response(['text' => 'Order 55 is out for delivery <b>today</b>.'])]);
        $hook = ChatBotNode::query()->create(['label' => 'Order status', 'type' => 'webhook', 'config' => [
            'url' => 'https://hooks.example.com/order', 'fields' => 'order | Order number | text | required', 'secret' => Crypt::encryptString('s3cret'),
        ]]);
        $text = $this->postJson(self::API.'/bot/run', ['node' => 'n'.$hook->id, 'fields' => ['order' => '55'], 'context' => 'shop'])->json('data.text');
        $this->assertSame('Order 55 is out for delivery today.', $text);
        Http::assertSent(fn (HttpRequest $r) => $r['fields'] === ['order' => '55'] && $r['context'] === 'shop'
            && $r->header('X-Chatbot-Signature')[0] === 'sha256='.hash_hmac('sha256', $r->body(), 's3cret'));

        // Other node types can't be "run"
        $answer = ChatBotNode::query()->create(['label' => 'x', 'type' => 'answer']);
        $this->postJson(self::API.'/bot/run', ['node' => 'n'.$answer->id])->assertNotFound();
    }

    public function test_handoff_and_collect_details_create_tickets_with_the_transcript(): void
    {
        $this->faqs();
        $res = $this->postJson(self::API.'/start', [
            'name' => 'Priya', 'email' => 'priya@example.com', 'message' => 'I still need help with my refund', 'context' => 'shop',
            'transcript' => [['from' => 'visitor', 'text' => 'refund how long?'], ['from' => 'bot', 'text' => 'Refunds reach your bank in 5–7 working days.']],
        ])->assertCreated();
        $ticket = Ticket::query()->latest('id')->first();
        $note = $ticket->messages()->where('type', 'note')->sole();
        $this->assertStringContainsString("Visitor: refund how long?\nBot: Refunds reach", $note->body_text);
        $this->assertStringContainsString('Context: shop', $note->body_text);
        $this->assertSame(1, ChatBotEvent::query()->where('type', 'handoff')->where('ticket_id', $ticket->id)->count());

        // "Collect details" form → ticket whose first message lists the answers
        $form = ChatBotNode::query()->create(['label' => 'Request a callback', 'type' => 'form', 'config' => ['fields' => "phone | Phone | tel | required\ntime | Best time"]]);
        $this->postJson(self::API.'/start', ['name' => 'Ravi', 'email' => 'ravi@example.com', 'node' => 'n'.$form->id, 'fields' => []])->assertStatus(422)->assertJsonValidationErrors('phone');
        $this->postJson(self::API.'/start', ['name' => 'Ravi', 'email' => 'ravi@example.com', 'node' => 'n'.$form->id, 'fields' => ['phone' => '98765 43210']])->assertCreated();
        $ticket = Ticket::query()->latest('id')->first();
        $this->assertSame("Request a callback\nPhone: 98765 43210\nBest time: -", $ticket->messages()->where('type', 'customer')->value('body_text'));
        $this->assertSame($form->id, ChatBotEvent::query()->where('ticket_id', $ticket->id)->value('node_id'));
    }

    public function test_admin_builder_and_insights(): void
    {
        $this->faqs();
        $this->actingAs($this->superAdmin());
        ChatBotEvent::query()->create(['type' => 'unanswered', 'query' => 'gift cards?']);

        $this->get(route('admin.tickets.bot'))->assertOk()->assertSee('gift cards?')->assertSee(route('admin.faqs.create', ['question' => 'gift cards?']), false);
        $this->get(route('admin.faqs.create', ['question' => 'gift cards?', 'group' => 'Shop']))->assertOk()->assertSee('value="gift cards?"', false);

        $this->post(route('admin.tickets.bot.store'), ['label' => 'Fees', 'type' => 'menu', 'is_active' => 1])->assertRedirect();
        $menu = ChatBotNode::query()->sole();
        $this->post(route('admin.tickets.bot.store'), ['label' => 'Returns FAQs', 'type' => 'faq_group', 'group' => 'Returns', 'parent_id' => $menu->id, 'is_active' => 1]);
        $this->post(route('admin.tickets.bot.store'), ['label' => 'Pay', 'type' => 'link', 'url' => 'javascript:x', 'parent_id' => $menu->id])->assertSessionHasErrors('url');
        $this->post(route('admin.tickets.bot.store'), ['label' => 'Hook', 'type' => 'webhook', 'url' => 'https://h.example.com', 'secret' => 'abc', 'is_active' => 1]);
        $hook = ChatBotNode::query()->where('type', 'webhook')->sole();
        $this->assertSame('abc', Crypt::decryptString($hook->setting('secret')));
        $this->put(route('admin.tickets.bot.update', $hook), ['label' => 'Hook 2', 'type' => 'webhook', 'url' => 'https://h.example.com', 'secret' => '', 'is_active' => 1]);
        $this->assertSame('abc', Crypt::decryptString($hook->fresh()->setting('secret')));   // blank keeps it

        $this->put(route('admin.tickets.bot.update', $menu), ['label' => 'Fees', 'type' => 'menu', 'parent_id' => $menu->id, 'is_active' => 1])->assertStatus(422);

        $this->post(route('admin.tickets.bot.move', $hook), ['direction' => 'up']);
        $this->assertSame(['Hook 2', 'Fees'], ChatBotNode::query()->whereNull('parent_id')->orderBy('sort_order')->pluck('label')->all());

        $this->get(route('admin.tickets.bot', ['edit' => $menu->id]))->assertOk()->assertSee('Returns FAQs')->assertSee('Edit button');
        $this->delete(route('admin.tickets.bot.destroy', $menu));
        $this->assertSame(1, ChatBotNode::query()->count());   // sub-button deleted with it

        $this->post(route('admin.tickets.bot.dismiss'), ['query' => 'gift cards?']);
        $this->assertSame(0, ChatBotEvent::query()->count());

        $this->patch(route('admin.tickets.bot.settings'), ['chat_bot_name' => 'Ask Dhina']);
        $this->getJson(self::API.'/config')->assertJsonPath('data.bot_name', 'Ask Dhina')->assertJsonPath('data.bot', false);   // unticked = off
    }

    public function test_admin_preview_and_quick_start_templates(): void
    {
        $this->faqs();
        $this->actingAs($this->superAdmin());

        $this->post(route('admin.tickets.bot.template'), ['template' => 'services'])->assertRedirect()->assertSessionHas('success');
        $this->assertSame(['Our services', 'Prices', 'Opening hours', 'Request a callback', '🔎 Ask a question'], ChatBotNode::query()->orderBy('sort_order')->pluck('label')->all());

        $this->post(route('admin.tickets.bot.template'), ['template' => 'school', 'context' => 'school-12']);
        $admissions = ChatBotNode::query()->where('context', 'school-12')->where('label', 'Admissions')->sole();
        $this->assertSame(2, $admissions->children()->count());
        $this->assertSame('school-12', $admissions->children()->first()->context);

        $this->post(route('admin.tickets.bot.template'), ['template' => 'faqs', 'context' => 'shop']);
        $this->assertSame(['Delivery', 'Returns', '🔎 Ask a question'], ChatBotNode::query()->where('context', 'shop')->orderBy('sort_order')->pluck('label')->all());
        $this->post(route('admin.tickets.bot.template'), ['template' => 'nope'])->assertSessionHasErrors('template');

        // Preview = the real bot, without filling the insights (works even while the bubble is off)
        app(SettingsRepository::class)->set(['chat_widget_enabled' => false]);
        $this->getJson(route('admin.tickets.bot.preview', ['node' => 'main', 'context' => 'school-12']))->assertOk()->assertJsonPath('data.buttons.0.label', 'Admissions');
        $this->postJson(route('admin.tickets.bot.preview'), ['q' => 'gift cards please'])->assertOk()->assertJsonPath('data.faq', null);
        $faq = Faq::query()->value('id');
        $this->getJson(route('admin.tickets.bot.preview', ['node' => 'no:'.$faq]))->assertOk();
        $this->assertSame(0, ChatBotEvent::query()->count());

        $this->get(route('admin.tickets.bot'))->assertOk()->assertSee('How the chat bot works')->assertSee('data-bot-preview', false);

        auth()->logout();
        $this->getJson(route('admin.tickets.bot.preview'))->assertUnauthorized();
    }

    public function test_make_bot_action_creates_an_auto_discovered_lookup(): void
    {
        $file = app_path('Bot/DeliverySlotAction.php');
        @unlink($file);

        try {
            $this->artisan('make:bot-action', ['name' => 'DeliverySlot'])->assertSuccessful();
            $this->assertFileExists($file);
            $this->artisan('make:bot-action', ['name' => 'DeliverySlotAction'])->assertFailed();   // already there

            require_once $file;
            $actions = ChatBot::actions();
            $this->assertSame('Delivery Slot', $actions['delivery-slot']->label());   // found without registering

            $node = ChatBotNode::query()->create(['label' => 'Slot', 'type' => 'action', 'config' => ['action' => 'delivery-slot']]);
            $this->postJson(self::API.'/bot/run', ['node' => 'n'.$node->id, 'fields' => ['number' => '5', 'phone' => '9']])
                ->assertOk()->assertJsonPath('data.text', 'This lookup is not set up yet: fill in handle() in app/Bot/DeliverySlotAction.php.');
        } finally {
            @unlink($file);
            @rmdir(dirname($file));
        }
    }
}
