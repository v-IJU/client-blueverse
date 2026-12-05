<?php

declare(strict_types=1);

namespace App\Core\Console;

use App\Core\Settings\SettingsRepository;
use App\Models\User;
use App\Modules\Faqs\Models\Faq;
use App\Modules\Tickets\Models\ChatBotNode;
use App\Modules\Tickets\Models\Ticket;
use App\Modules\Tickets\Support\Bot\BotTemplates;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Hash;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;

/**
 * php artisan qa:seed: the same known test data on every staging / tester machine, so test cases
 * can say "log in as qa.agent1" or "ask the bot about refunds". Safe to run again (updates, never
 * duplicates). Used by the QA Lab (launchkit-qa-lab). Refuses to run in production without --force.
 */
class QaSeedCommand extends Command
{
    protected $signature = 'qa:seed {--password=QaTest#2026 : Password for all QA users} {--force : Allow in production}';

    protected $description = 'Create QA users, FAQs, a bot menu and sample tickets for testers';

    public function handle(SettingsRepository $settings): int
    {
        if (app()->isProduction() && ! $this->option('force')) {
            $this->error('This is production. QA data belongs on staging (use --force if you really mean it).');

            return self::FAILURE;
        }
        $password = (string) $this->option('password');

        $users = $this->users($password);
        $faqs = module_enabled('faqs') ? $this->faqs() : 0;
        [$bot, $tickets] = module_enabled('tickets') ? [$this->bot(), $this->tickets()] : [0, 0];

        if (module_enabled('tickets')) {
            $settings->set(['chat_widget_enabled' => true, 'chat_widget_assign_to' => 'role:qa-agent', 'chat_bot_enabled' => true]);
        }

        $this->components->info('QA data ready.');
        $this->table(['Login', 'Password', 'Role'], array_map(fn ($u) => [$u[0], $password, $u[1]], $users));
        $this->line("  FAQs: {$faqs} · bot buttons added: {$bot} · sample tickets added: {$tickets}");
        $this->line('  Website chat is on; new chats go to the "QA agent" role (round-robin).');

        return self::SUCCESS;
    }

    /** @return list<array{0: string, 1: string}> */
    private function users(string $password): array
    {
        $existing = Permission::query()->pluck('name');
        $roles = [
            'qa-agent' => ['QA agent', ['dashboard.view', 'tickets.view', 'tickets.reply']],
            'qa-supervisor' => ['QA supervisor', ['dashboard.view', 'tickets.view', 'tickets.reply', 'tickets.manage', 'faqs.view', 'faqs.create', 'faqs.edit']],
        ];
        foreach ($roles as $name => [$label, $permissions]) {
            $role = Role::findOrCreate($name, 'web');
            $role->update(['display_name' => $label, 'description' => 'Created by qa:seed for testers.']);
            $role->syncPermissions($existing->intersect($permissions)->values());
        }

        $people = [
            ['qa.admin@example.test', 'QA Admin', 'super-admin'],
            ['qa.supervisor@example.test', 'QA Supervisor', 'qa-supervisor'],
            ['qa.agent1@example.test', 'QA Agent One', 'qa-agent'],
            ['qa.agent2@example.test', 'QA Agent Two', 'qa-agent'],
            ['qa.agent3@example.test', 'QA Agent Three', 'qa-agent'],
            ['qa.editor@example.test', 'QA Editor', 'editor'],
        ];
        foreach ($people as [$email, $name, $role]) {
            $user = User::query()->firstOrNew(['email' => $email]);
            $user->forceFill(['name' => $name, 'password' => Hash::make($password), 'status' => 'active', 'email_verified_at' => now()])->save();
            if (Role::query()->where('name', $role)->exists()) {
                $user->syncRoles([$role]);
            }
        }

        return array_map(fn ($p) => [$p[0], $p[2]], $people);
    }

    private function faqs(): int
    {
        $faqs = [
            'Orders' => [
                ['How do I place an order?', 'Add items to your cart and click <strong>Checkout</strong>. You get an email confirmation with your order number.'],
                ['Can I change my order after placing it?', 'Yes, within 2 hours. Talk to us in the chat with your order number.'],
                ['Where can I see my order number?', 'In the confirmation email, and under <em>My account › Orders</em>.'],
            ],
            'Delivery' => [
                ['How long does delivery take?', '<p>Metro cities: 2–3 working days.</p><p>Other places: 4–7 working days.</p>'],
                ['Do you deliver to Coimbatore?', 'Yes, we deliver across Tamil Nadu, usually in 2–4 days.'],
                ['How much is the delivery charge?', 'Free above ₹999. Below that, ₹60 per order.'],
            ],
            'Returns' => [
                ['How do I return an item?', '<ul><li>Open <em>My account › Orders</em></li><li>Click <strong>Return</strong></li><li>Pack it; our courier picks it up</li></ul>'],
                ['How long does a refund take?', 'Refunds reach your bank in 5–7 working days, UPI in 1–2 days. See our <a href="/refund-policy">refund policy</a>.'],
                ['Can I return a sale item?', 'Sale items can be exchanged within 7 days, not refunded.'],
            ],
            'Payments' => [
                ['Which payment methods do you accept?', 'UPI, cards, net banking and cash on delivery (up to ₹5,000).'],
                ['My payment failed but money was deducted', 'It is returned by your bank automatically within 5 working days. If not, talk to us with the transaction ID.'],
                ['Do you send a GST invoice?', 'Yes, the GST invoice is attached to the delivery email.'],
            ],
            'Account' => [
                ['How do I reset my password?', 'Click <strong>Forgot password</strong> on the sign-in page and follow the email.'],
                ['How do I delete my account?', 'Write to us in the chat; we delete it within 7 days.'],
            ],
        ];
        $count = 0;
        foreach ($faqs as $group => $items) {
            foreach ($items as $i => [$question, $answer]) {
                Faq::query()->updateOrCreate(['question' => $question], ['answer' => $answer, 'group_name' => $group, 'is_active' => true, 'sort_order' => $i + 1]);
                $count++;
            }
        }

        return $count;
    }

    private function bot(): int
    {
        if (ChatBotNode::query()->whereNull('context')->exists()) {
            return 0;   // keep the menu someone built
        }
        $added = BotTemplates::apply('faqs', null);
        $order = (int) ChatBotNode::query()->whereNull('parent_id')->max('sort_order');
        ChatBotNode::query()->create(['label' => 'Request a callback', 'type' => 'form', 'content' => "Leave your number and we'll call you back.",
            'config' => ['fields' => "phone | Phone number | tel | required\ntime | Best time to call"], 'sort_order' => $order + 1, 'is_active' => true]);
        ChatBotNode::query()->create(['label' => 'Check my request', 'type' => 'action', 'content' => 'I can check that for you.',
            'config' => ['action' => 'ticket-status'], 'sort_order' => $order + 2, 'is_active' => true]);

        return $added + 2;
    }

    private function tickets(): int
    {
        $samples = [
            ['Order not delivered yet', 'My order #1055 was due yesterday. Where is it?', 'open', 'high'],
            ['Refund status', 'I returned the shoes last week. When will I get the refund?', 'open', 'normal'],
            ['Wrong size received', 'I ordered M but got L. Please exchange.', 'pending', 'normal'],
            ['Invoice needed', 'Please send the GST invoice for order #1042.', 'open', 'low'],
            ['Payment failed', 'Money was deducted but the order shows failed.', 'open', 'urgent'],
            ['Thank you!', 'Got my order, great packing.', 'resolved', 'low'],
        ];
        $added = 0;
        foreach ($samples as $i => [$subject, $body, $status, $priority]) {
            $email = 'customer'.($i + 1).'@example.test';
            if (Ticket::query()->where('requester_email', $email)->where('subject', $subject)->exists()) {
                continue;
            }
            $ticket = Ticket::query()->create(['subject' => $subject, 'requester_name' => 'Customer '.($i + 1), 'requester_email' => $email,
                'status' => $status, 'priority' => $priority, 'channel' => 'email', 'is_unread' => $status === 'open', 'last_activity_at' => now()->subHours($i * 3)]);
            $ticket->messages()->create(['type' => 'customer', 'from_name' => 'Customer '.($i + 1), 'from_email' => $email, 'body_text' => $body, 'body_html' => '<p>'.e($body).'</p>']);
            $added++;
        }

        return $added;
    }
}
