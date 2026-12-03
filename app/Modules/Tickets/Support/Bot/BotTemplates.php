<?php

declare(strict_types=1);

namespace App\Modules\Tickets\Support\Bot;

use App\Modules\Faqs\Models\Faq;
use App\Modules\Tickets\Models\ChatBotNode;

/**
 * "Quick start" menus on the Bot page. They add normal buttons: the client edits the texts after.
 * "Talk to a person" is not added: the bot shows it under every menu anyway.
 */
class BotTemplates
{
    /** @return array<string, array{title: string, text: string, icon: string}> */
    public static function list(): array
    {
        return [
            'faqs' => ['title' => 'From my FAQs', 'icon' => 'question-circle', 'text' => 'One button per FAQ group + "Ask a question". Answers stay in FAQs.'],
            'services' => ['title' => 'Service business', 'icon' => 'briefcase', 'text' => 'Services, prices, opening hours, request a callback.'],
            'shop' => ['title' => 'Online shop', 'icon' => 'bag', 'text' => 'Delivery, returns, check my request, ask a question.'],
            'school' => ['title' => 'School / institute', 'icon' => 'mortarboard', 'text' => 'Admissions (with campus-visit form), fees, transport.'],
        ];
    }

    public static function apply(string $key, ?string $context): int
    {
        $tree = match ($key) {
            'faqs' => self::faqs(),
            'services' => [
                ['label' => 'Our services', 'type' => 'answer', 'content' => "Edit this answer: list your main services in 2-3 lines.\nExample: We build websites, mobile apps and business software."],
                ['label' => 'Prices', 'type' => 'answer', 'content' => 'Edit this answer: how pricing works, e.g. "Projects start from ₹25,000. Ask for a free quote."'],
                ['label' => 'Opening hours', 'type' => 'answer', 'content' => 'Edit this answer: e.g. "Mon–Sat, 9:30am–6:30pm."'],
                ['label' => 'Request a callback', 'type' => 'form', 'content' => "Leave your number and we'll call you back.", 'config' => ['fields' => "phone | Phone number | tel | required\ntime | Best time to call | text"]],
                ['label' => '🔎 Ask a question', 'type' => 'faq_search'],
            ],
            'shop' => [
                ['label' => 'Delivery', 'type' => 'answer', 'content' => 'Edit this answer: e.g. "We deliver across India in 3–5 days. Free delivery above ₹999."'],
                ['label' => 'Returns & refunds', 'type' => 'answer', 'content' => 'Edit this answer: e.g. "Return within 7 days. Refunds reach your bank in 5–7 working days."'],
                ['label' => 'Check my request', 'type' => 'action', 'content' => 'I can check that for you.', 'config' => ['action' => 'ticket-status']],
                ['label' => '🔎 Ask a question', 'type' => 'faq_search'],
            ],
            'school' => [
                ['label' => 'Admissions', 'type' => 'menu', 'content' => 'What would you like to know about admissions?', 'children' => [
                    ['label' => 'How to apply', 'type' => 'answer', 'content' => 'Edit this answer: the admission steps and dates.'],
                    ['label' => 'Book a campus visit', 'type' => 'form', 'content' => "Tell us when you'd like to visit.", 'config' => ['fields' => "student | Student name | text | required\nclass | Class applying for | text | required\nphone | Parent phone | tel | required\ndate | Preferred date | text"]],
                ]],
                ['label' => 'Fees', 'type' => 'answer', 'content' => 'Edit this answer: fee structure or "Fees are due on the 10th of each term."'],
                ['label' => 'Transport', 'type' => 'answer', 'content' => 'Edit this answer: bus routes and timings.'],
                ['label' => '🔎 Ask a question', 'type' => 'faq_search'],
            ],
            default => [],
        };
        if ($key === 'shop' && ! isset(ChatBot::actions()['ticket-status'])) {
            $tree = array_values(array_filter($tree, fn ($n) => $n['type'] !== 'action'));
        }

        $start = (int) ChatBotNode::query()->forContext($context)->whereNull('parent_id')->max('sort_order');

        return self::create($tree, null, $context, $start);
    }

    /** @return list<array<string, mixed>> */
    private static function faqs(): array
    {
        if (! module_enabled('faqs')) {
            return [];
        }
        $groups = Faq::query()->where('is_active', true)->whereNotNull('group_name')->where('group_name', '!=', '')->distinct()->orderBy('group_name')->pluck('group_name');

        return [
            ...$groups->take(8)->map(fn ($g) => ['label' => (string) $g, 'type' => 'faq_group', 'config' => ['group' => (string) $g]])->all(),
            ['label' => '🔎 Ask a question', 'type' => 'faq_search'],
        ];
    }

    /** @param list<array<string, mixed>> $nodes */
    private static function create(array $nodes, ?int $parent, ?string $context, int $start = 0): int
    {
        $count = 0;
        foreach ($nodes as $i => $data) {
            $node = ChatBotNode::query()->create([
                'parent_id' => $parent, 'context' => $context, 'label' => $data['label'], 'type' => $data['type'],
                'content' => $data['content'] ?? null, 'config' => $data['config'] ?? [], 'sort_order' => $start + $i + 1, 'is_active' => true,
            ]);
            $count += 1 + self::create($data['children'] ?? [], $node->id, $context);
        }

        return $count;
    }
}
