<?php

declare(strict_types=1);

namespace App\Modules\Tickets\Support\Bot;

use App\Modules\Faqs\Models\Faq;
use App\Modules\Tickets\Models\ChatBotEvent;
use App\Modules\Tickets\Models\ChatBotNode;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Throwable;

/**
 * The website chat bot: answers before a person is needed.
 *
 *   1. Buttons (menu built in Integrations › Website chat › Bot; without one, FAQ groups become the buttons)
 *   2. Typed questions are searched in the FAQs
 *   3. Lookups: webhook to any API, or a project action class (config/chatbot.php)
 *   4. "Talk to a person" is always there → ticket with the bot conversation
 *
 * Every reply has the same shape, so the widget just draws it:
 *   ['text' => '…', 'buttons' => [['id' => 'n12', 'label' => 'Returns'], ['url' => '…', 'label' => 'Size chart'], …],
 *    'input' => null | ['type' => 'search'] | ['type' => 'form', 'node' => 'n5', 'fields' => [...], 'ticket' => bool],
 *    'handoff' => bool, 'faq' => int|null]
 *
 * Button ids: "main", "n{id}" (a node), "g:{group}" (FAQ group), "f:{faq id}", "search", "handoff".
 */
class ChatBot
{
    /** False in the admin preview, so trying the bot doesn't fill the insights. */
    public static bool $record = true;

    public static function enabled(): bool
    {
        return (bool) setting('chat_bot_enabled', true) && self::hasContent();
    }

    /** Nothing to offer (no menu, no FAQs): the widget goes straight to "talk to a person". */
    public static function hasContent(): bool
    {
        return ChatBotNode::query()->where('is_active', true)->exists()
            || (module_enabled('faqs') && Faq::query()->where('is_active', true)->exists());
    }

    /** @return array<string, mixed> */
    public static function open(string $id, ?string $context = null, ?string $query = null): array
    {
        $context = self::cleanContext($context);

        return match (true) {
            str_starts_with($id, 'yes:'), str_starts_with($id, 'no:') => self::rated($id, $query, $context),
            $id === 'main' || $id === '' => self::main($context),
            $id === 'search' => self::reply("Type your question below and I'll look for an answer 👇", self::footer(), input: ['type' => 'search']),
            $id === 'handoff' => self::reply('Sure! Leave your details and a member of our team will reply here, or by email if you leave.', [], handoff: true),
            str_starts_with($id, 'g:') => self::faqGroup(substr($id, 2)),
            str_starts_with($id, 'f:') => self::faq((int) substr($id, 2)),
            str_starts_with($id, 'n') => self::node((int) substr($id, 1), $context),
            default => self::main($context),
        };
    }

    /** A typed question. @return array<string, mixed> */
    public static function search(string $query, ?string $context = null): array
    {
        $query = Str::limit(trim($query), 300, '');
        $min = (float) config('chatbot.search.show_from', 0.3);
        $results = module_enabled('faqs')
            ? array_values(array_filter(FaqSearch::search($query, (int) config('chatbot.search.max_results', 3)), fn ($r) => $r['score'] >= $min))
            : [];

        if ($results === []) {
            self::$record && ChatBotEvent::query()->create(['type' => 'unanswered', 'query' => $query, 'context' => self::cleanContext($context)]);

            return self::reply("Sorry, I couldn't find an answer to that. You can rephrase it, or talk to a person.", [
                ['id' => 'handoff', 'label' => '💬 Talk to a person'],
                ['id' => 'main', 'label' => 'Main menu'],
            ], input: ['type' => 'search']);
        }

        $best = $results[0];
        // Only a confident match is answered directly. A weak one (e.g. "can I pay with bitcoin" matching
        // only "pay") is offered as a suggestion, so the bot never answers a different question.
        if ($best['score'] >= (float) config('chatbot.search.confident', 0.6)) {
            $reply = self::faq($best['faq']->id);
            $reply['text'] = $best['faq']->question."\n\n".$reply['text'];

            return $reply;
        }

        return self::reply(count($results) === 1 ? 'Is this what you mean?' : "Here's what I found. Which one matches your question?", [
            ...array_map(fn ($r) => ['id' => 'f:'.$r['faq']->id, 'label' => Str::limit($r['faq']->question, 70)], $results),
            ['id' => 'handoff', 'label' => '💬 None of these: talk to a person'],
        ], input: ['type' => 'search']);
    }

    public static function feedback(int $faqId, bool $helpful, ?string $query, ?string $context): void
    {
        if (! self::$record) {
            return;
        }
        ChatBotEvent::query()->create([
            'type' => $helpful ? 'helpful' : 'not_helpful',
            'faq_id' => Faq::query()->whereKey($faqId)->exists() ? $faqId : null,
            'query' => $query ? Str::limit($query, 490, '') : null,
            'context' => self::cleanContext($context),
        ]);
    }

    /**
     * A webhook / project action button was submitted.
     *
     * @param  array<string, mixed>  $fields
     * @return array<string, mixed>
     */
    public static function run(int $nodeId, array $fields, ?string $context = null): array
    {
        $node = ChatBotNode::query()->where('is_active', true)->whereIn('type', ['webhook', 'action'])->findOrFail($nodeId);
        $values = self::cleanFields(self::fieldsOf($node), $fields);

        $text = $node->type === 'webhook' ? self::callWebhook($node, $values, self::cleanContext($context)) : self::callAction($node, $values);

        return self::reply($text, [
            ['id' => 'n'.$node->id, 'label' => 'Check again'],
            ...self::footer(),
        ]);
    }

    /**
     * Fields a form / webhook / action node asks for.
     *
     * @return list<array{name: string, label: string, type: string, required: bool}>
     */
    public static function fieldsOf(ChatBotNode $node): array
    {
        if ($node->type === 'action') {
            $action = self::actions()[(string) $node->setting('action')] ?? null;
            $fields = $action?->fields() ?? [];
        } else {
            // Builder format, one per line:  name | Label | type | required     e.g. "order | Order number | text | required"
            $fields = [];
            foreach (preg_split('/\r\n|\r|\n/', (string) $node->setting('fields', '')) ?: [] as $line) {
                $parts = array_map('trim', explode('|', $line));
                if (($parts[0] ?? '') === '') {
                    continue;
                }
                $fields[] = [
                    'name' => Str::snake(Str::limit($parts[0], 40, '')),
                    'label' => $parts[1] ?? Str::headline($parts[0]),
                    'type' => in_array($parts[2] ?? 'text', ['text', 'email', 'tel', 'number', 'textarea'], true) ? ($parts[2] ?? 'text') : 'text',
                    'required' => strtolower($parts[3] ?? '') === 'required',
                ];
            }
        }

        return array_map(fn ($f) => [
            'name' => (string) $f['name'],
            'label' => (string) $f['label'],
            'type' => (string) ($f['type'] ?? 'text'),
            'required' => (bool) ($f['required'] ?? false),
        ], array_slice($fields, 0, 10));
    }

    /**
     * Project actions by key: every app/Bot/*Action.php (made with `php artisan make:bot-action`)
     * plus the classes listed in config/chatbot.php → actions.
     *
     * @return array<string, ChatBotAction>
     */
    public static function actions(): array
    {
        $actions = [];
        $discovered = array_map(fn ($file) => 'App\\Bot\\'.basename($file, '.php'), glob(app_path('Bot/*Action.php')) ?: []);
        foreach ([...(array) config('chatbot.actions', []), ...$discovered] as $class) {
            if (is_string($class) && class_exists($class) && is_subclass_of($class, ChatBotAction::class)) {
                $action = app($class);
                $actions[$action->key()] = $action;
            }
        }

        return $actions;
    }

    /** The node a "Collect details" form belongs to, for the ticket. */
    public static function formNode(?string $id): ?ChatBotNode
    {
        return $id && str_starts_with($id, 'n')
            ? ChatBotNode::query()->where('type', 'form')->where('is_active', true)->find((int) substr($id, 1))
            : null;
    }

    /**
     * @param  list<array{name: string, label: string, type: string, required: bool}>  $definition
     * @param  array<string, mixed>  $input
     * @return array<string, string>
     */
    public static function cleanFields(array $definition, array $input): array
    {
        $values = [];
        $errors = [];
        foreach ($definition as $field) {
            $value = trim((string) ($input[$field['name']] ?? ''));
            if ($field['required'] && $value === '') {
                $errors[$field['name']] = [$field['label'].' is required.'];
            } elseif ($field['type'] === 'email' && $value !== '' && ! filter_var($value, FILTER_VALIDATE_EMAIL)) {
                $errors[$field['name']] = [$field['label'].' must be a valid email.'];
            }
            $values[$field['name']] = Str::limit($value, 500, '');
        }
        if ($errors !== []) {
            throw ValidationException::withMessages($errors);
        }

        return $values;
    }

    public static function cleanContext(?string $context): ?string
    {
        $context = Str::limit(preg_replace('/[^A-Za-z0-9_\-.]/', '', (string) $context) ?? '', 60, '');

        return $context === '' ? null : $context;
    }

    // ------------------------------------------------------------------ replies

    /** @return array<string, mixed> */
    private static function main(?string $context): array
    {
        $nodes = self::roots($context);
        $greeting = 'What can I help you with?';

        if ($nodes->isNotEmpty()) {
            $buttons = $nodes->map(fn (ChatBotNode $n) => self::button($n))->all();
        } else {
            // No menu built: the FAQ groups are the menu.
            $groups = module_enabled('faqs')
                ? Faq::query()->where('is_active', true)->whereNotNull('group_name')->where('group_name', '!=', '')->distinct()->orderBy('group_name')->pluck('group_name')
                : collect();
            $buttons = $groups->take(8)->map(fn ($g) => ['id' => 'g:'.$g, 'label' => (string) $g])->values()->all();
            if (module_enabled('faqs') && Faq::query()->where('is_active', true)->exists()) {
                $buttons[] = ['id' => 'search', 'label' => '🔎 Ask a question'];
            }
        }
        $buttons[] = ['id' => 'handoff', 'label' => '💬 Talk to a person'];

        return self::reply($greeting, self::unique($buttons), input: ['type' => 'search'], main: true);
    }

    /** @return array<string, mixed> */
    private static function node(int $id, ?string $context): array
    {
        $node = ChatBotNode::query()->where('is_active', true)->find($id);
        if (! $node) {
            return self::main($context);
        }
        $children = $node->children()->where('is_active', true)->get()->map(fn (ChatBotNode $n) => self::button($n))->all();
        $text = trim((string) $node->content);

        return match ($node->type) {
            'answer' => self::reply($text ?: $node->label, [...$children, ...self::footer()]),
            'menu' => self::reply($text ?: 'Choose one:', [...$children, ...self::footer()]),
            'faq_group' => self::faqGroup((string) $node->setting('group'), $text),
            'faq_search' => self::reply($text ?: "Type your question below and I'll look for an answer 👇", self::footer(), input: ['type' => 'search']),
            'link' => self::reply($text ?: $node->label, [
                ['url' => (string) $node->setting('url'), 'label' => (string) ($node->setting('button') ?: 'Open ↗')],
                ...$children, ...self::footer(),
            ]),
            'form' => self::reply($text ?: 'Please fill in these details:', [['id' => 'main', 'label' => 'Cancel']],
                input: ['type' => 'form', 'node' => 'n'.$node->id, 'fields' => self::fieldsOf($node), 'ticket' => true]),
            'webhook', 'action' => self::fieldsOf($node) === []
                ? self::run($node->id, [], $context)
                : self::reply($text ?: 'Please enter:', [['id' => 'main', 'label' => 'Cancel']],
                    input: ['type' => 'form', 'node' => 'n'.$node->id, 'fields' => self::fieldsOf($node), 'ticket' => false]),
            'handoff' => self::reply($text ?: 'Sure! Leave your details and a member of our team will reply.', [], handoff: true),
            default => self::main($context),
        };
    }

    /** "👍 That helped" / "👎 Not really" under an answer. @return array<string, mixed> */
    private static function rated(string $id, ?string $query, ?string $context): array
    {
        [$verdict, $faqId] = explode(':', $id, 2) + [1 => '0'];
        self::feedback((int) $faqId, $verdict === 'yes', $query, $context);

        return $verdict === 'yes'
            ? self::reply('Glad that helped! 😊 Anything else?', [['id' => 'main', 'label' => '↩ Main menu']], input: ['type' => 'search'])
            : self::reply('Sorry about that. A member of our team can help you directly.', [
                ['id' => 'handoff', 'label' => '💬 Talk to a person'],
                ['id' => 'main', 'label' => '↩ Main menu'],
            ], input: ['type' => 'search']);
    }

    /** @return array<string, mixed> */
    private static function faqGroup(string $group, string $intro = ''): array
    {
        $faqs = module_enabled('faqs')
            ? Faq::query()->where('is_active', true)->where('group_name', $group)->orderBy('sort_order')->limit(12)->get(['id', 'question'])
            : collect();

        return self::reply($intro ?: ($faqs->isEmpty() ? 'Nothing here yet.' : "Common questions about {$group}:"), [
            ...$faqs->map(fn ($f) => ['id' => 'f:'.$f->id, 'label' => Str::limit((string) $f->question, 70)])->all(),
            ...self::footer(),
        ], input: ['type' => 'search']);
    }

    /** @return array<string, mixed> */
    private static function faq(int $id): array
    {
        $faq = module_enabled('faqs') ? Faq::query()->where('is_active', true)->find($id) : null;
        if (! $faq) {
            return self::reply("That answer isn't available any more.", self::footer());
        }

        [$text, $links] = self::htmlToText((string) $faq->answer);
        $reply = self::reply($text, [
            ...$links,   // links inside the answer become buttons (the chat shows plain text)
            ['id' => 'yes:'.$faq->id, 'label' => '👍 That helped'],
            ['id' => 'no:'.$faq->id, 'label' => '👎 Not really'],
            ...self::footer(),
        ], input: ['type' => 'search']);
        $reply['faq'] = $faq->id;

        return $reply;
    }

    /**
     * FAQ answers are HTML (editor). The chat shows text: keep paragraphs, line breaks and list
     * bullets, and return the links (max 3) to show as buttons.
     *
     * @return array{0: string, 1: list<array{url: string, label: string}>}
     */
    public static function htmlToText(string $html): array
    {
        $links = [];
        if (preg_match_all('#<a\s[^>]*href=["\']([^"\']+)["\'][^>]*>(.*?)</a>#is', $html, $found, PREG_SET_ORDER)) {
            foreach (array_slice($found, 0, 3) as [, $url, $label]) {
                $label = trim(html_entity_decode(strip_tags($label)));
                $links[] = ['url' => html_entity_decode($url), 'label' => Str::limit($label !== '' ? $label : 'Open link', 40).' ↗'];
            }
        }
        $text = preg_replace(['#<li[^>]*>#i', '#<br\s*/?>#i', '#</(p|div|li|h[1-6]|blockquote|tr)>#i'], ['• ', "\n", "\n"], $html) ?? $html;
        $text = html_entity_decode(strip_tags($text), ENT_QUOTES | ENT_HTML5);
        $text = preg_replace(["/[ \t]+\n/", "/\n{3,}/"], ["\n", "\n\n"], $text) ?? $text;

        return [trim($text), $links];
    }

    /** @return Collection<int, ChatBotNode> roots of this context's menu, or the default menu */
    private static function roots(?string $context): Collection
    {
        if ($context !== null) {
            $own = ChatBotNode::query()->forContext($context)->whereNull('parent_id')->where('is_active', true)->orderBy('sort_order')->orderBy('id')->get();
            if ($own->isNotEmpty()) {
                return $own;
            }
        }

        return ChatBotNode::query()->forContext(null)->whereNull('parent_id')->where('is_active', true)->orderBy('sort_order')->orderBy('id')->get();
    }

    /** @return array<string, string> */
    private static function button(ChatBotNode $node): array
    {
        return $node->type === 'link' && ! $node->content
            ? ['url' => (string) $node->setting('url'), 'label' => $node->label]
            : ['id' => 'n'.$node->id, 'label' => $node->label];
    }

    /** "Main menu" + "Talk to a person": never trap the visitor. @return list<array<string, string>> */
    private static function footer(): array
    {
        return [['id' => 'main', 'label' => '↩ Main menu'], ['id' => 'handoff', 'label' => '💬 Talk to a person']];
    }

    /**
     * @param  list<array<string, string>>  $buttons
     * @param  array<string, mixed>|null  $input
     * @return array<string, mixed>
     */
    private static function reply(string $text, array $buttons, ?array $input = null, bool $handoff = false, bool $main = false): array
    {
        return ['text' => $text, 'buttons' => self::unique($buttons), 'input' => $input, 'handoff' => $handoff, 'main' => $main, 'faq' => null];
    }

    /**
     * @param  list<array<string, string>>  $buttons
     * @return list<array<string, string>>
     */
    private static function unique(array $buttons): array
    {
        $seen = [];

        return array_values(array_filter($buttons, function ($b) use (&$seen) {
            $key = ($b['id'] ?? '').'|'.($b['url'] ?? '');
            if (isset($seen[$key]) || (isset($b['url']) && ! preg_match('#^(https?://|mailto:|tel:|/)#i', $b['url']))) {
                return false;   // duplicates, and links that aren't web / mail / phone links
            }

            return $seen[$key] = true;
        }));
    }

    /** @param array<string, string> $values */
    private static function callWebhook(ChatBotNode $node, array $values, ?string $context): string
    {
        $url = (string) $node->setting('url');
        $body = (string) json_encode(['node' => $node->id, 'label' => $node->label, 'fields' => $values, 'context' => $context]);
        $secret = '';
        try {
            $secret = $node->setting('secret') ? Crypt::decryptString((string) $node->setting('secret')) : '';
        } catch (Throwable) {
        }

        try {
            $response = Http::timeout((int) config('chatbot.webhook_timeout', 8))
                ->withHeaders(['X-Chatbot-Signature' => 'sha256='.hash_hmac('sha256', $body, $secret), 'Accept' => 'application/json'])
                ->withBody($body, 'application/json')
                ->post($url);
            $text = $response->successful() ? (string) $response->json('text', '') : '';
        } catch (Throwable $e) {
            report($e);
            $text = '';
        }

        return $text !== '' ? Str::limit(strip_tags($text), 2000) : "Sorry, I can't check that right now. Please try again later or talk to a person.";
    }

    /** @param array<string, string> $values */
    private static function callAction(ChatBotNode $node, array $values): string
    {
        $action = self::actions()[(string) $node->setting('action')] ?? null;
        if (! $action) {
            return "Sorry, I can't check that right now. Please talk to a person.";
        }
        try {
            return Str::limit(strip_tags($action->handle($values)), 2000);
        } catch (Throwable $e) {
            report($e);

            return "Sorry, I can't check that right now. Please try again later or talk to a person.";
        }
    }
}
