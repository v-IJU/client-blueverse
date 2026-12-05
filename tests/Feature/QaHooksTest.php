<?php

namespace Tests\Feature;

use App\Models\User;
use App\Modules\Faqs\Models\Faq;
use App\Modules\Tickets\Models\ChatBotNode;
use App\Modules\Tickets\Models\Ticket;
use Tests\TestCase;

/** QA Lab hooks: the load-test key (skips rate limits on staging) and qa:seed. */
class QaHooksTest extends TestCase
{
    private const KEY = 'qa-key-0123456789abcdef0123456789abcdef';

    private function hammer(array $headers = []): int
    {
        $status = 200;
        for ($i = 0; $i < 7; $i++) {   // contact form: 5 a minute per IP
            $status = $this->postJson('/api/v1/content/contact', ['name' => 'Load', 'email' => 'l@example.com', 'message' => 'Load test message'], $headers)->status();
        }

        return $status;
    }

    public function test_load_test_key_skips_rate_limits_only_when_set_up_and_not_in_production(): void
    {
        $this->assertSame(429, $this->hammer(['X-Load-Test-Key' => self::KEY]));   // no key configured

        config(['starter.load_test.key' => self::KEY]);
        $this->travel(2)->minutes();
        $this->assertNotSame(429, $this->hammer(['X-Load-Test-Key' => self::KEY]));
        $this->travel(2)->minutes();
        $this->assertSame(429, $this->hammer(['X-Load-Test-Key' => 'wrong']));
        $this->travel(2)->minutes();
        $this->assertSame(429, $this->hammer());

        config(['starter.load_test.key' => 'short']);   // under 32 characters: ignored
        $this->travel(2)->minutes();
        $this->assertSame(429, $this->hammer(['X-Load-Test-Key' => 'short']));

        config(['starter.load_test.key' => self::KEY]);
        $this->app['env'] = 'production';
        $this->travel(2)->minutes();
        $this->assertSame(429, $this->hammer(['X-Load-Test-Key' => self::KEY]));
        config(['starter.load_test.allow_production' => true]);
        $this->travel(2)->minutes();
        $this->assertNotSame(429, $this->hammer(['X-Load-Test-Key' => self::KEY]));
    }

    public function test_qa_seed_creates_known_data_and_can_run_twice(): void
    {
        $this->artisan('qa:seed')->assertSuccessful()->expectsOutputToContain('qa.agent1@example.test');
        $this->artisan('qa:seed', ['--password' => 'Other#Pass1'])->assertSuccessful();

        $this->assertSame(6, User::query()->where('email', 'like', 'qa.%@example.test')->count());
        $agent = User::query()->where('email', 'qa.agent1@example.test')->sole();
        $this->assertTrue($agent->hasRole('qa-agent') && $agent->can('tickets.reply') && ! $agent->can('tickets.manage'));
        $this->assertTrue(\Hash::check('Other#Pass1', $agent->password));
        $this->assertSame(14, Faq::query()->where('group_name', 'Returns')->count() + Faq::query()->whereIn('group_name', ['Orders', 'Delivery', 'Payments', 'Account'])->count());
        $this->assertTrue(ChatBotNode::query()->where('label', 'Request a callback')->exists());
        $this->assertSame(1, ChatBotNode::query()->where('label', 'Request a callback')->count());   // not duplicated
        $this->assertSame(6, Ticket::query()->where('requester_email', 'like', 'customer%@example.test')->count());
        $this->assertTrue((bool) setting('chat_widget_enabled'));

        // The seeded bot answers
        $this->postJson('/api/v1/content/chat/bot/search', ['q' => 'how long does a refund take'])->assertJsonPath('data.text', fn ($t) => str_contains($t, '5–7 working days'));

        $this->app['env'] = 'production';
        $this->artisan('qa:seed')->assertFailed();
    }
}
