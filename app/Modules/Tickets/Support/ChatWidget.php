<?php

declare(strict_types=1);

namespace App\Modules\Tickets\Support;

use App\Modules\Integrations\Models\Integration;
use App\Modules\Tickets\Models\ChatBotEvent;
use App\Modules\Tickets\Models\ChatBotNode;
use App\Modules\Tickets\Models\Ticket;
use App\Modules\Tickets\Models\TicketMessage;
use App\Modules\Tickets\Support\Bot\ChatBot;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Website chat: a chat bubble on the website (or a separate Next.js site). Every chat is a ticket
 * (channel "chat"). The visitor holds a random token (saved in their browser); we store only its hash.
 *
 * Settings (Integrations → Website chat card):
 *   chat_widget_enabled, chat_widget_title, chat_widget_greeting, chat_widget_color,
 *   chat_widget_assign_to (person id or role:name), chat_widget_mailbox (integration id: emails go
 *   out from it and replies come back into the ticket), chat_widget_email_away (email agent replies
 *   when the visitor has closed the chat).
 */
class ChatWidget
{
    /** A chat-only reply not fetched by the visitor's bubble within this time is emailed. */
    public const UNSEEN_EMAIL_MINUTES = 3;

    public static function enabled(): bool
    {
        return module_enabled('tickets') && (bool) setting('chat_widget_enabled', false);
    }

    /** @return array<string, mixed> what the widget needs to draw itself */
    public static function config(): array
    {
        return [
            'enabled' => self::enabled(),
            'title' => (string) (setting('chat_widget_title') ?: 'Chat with us'),
            'greeting' => (string) (setting('chat_widget_greeting') ?: "Hi! 👋 How can we help? Leave your message and email: we'll reply here, or by email if you've left."),
            'color' => (string) (setting('chat_widget_color') ?: setting('brand_color', '#2563eb')),
            'site' => (string) setting('site_name', config('app.name')),
            'bot_name' => (string) (setting('chat_bot_name') ?: 'Assistant'),
            // Shown on the "talk to a person" form, e.g. "We usually reply within an hour".
            'reply_time' => (string) setting('chat_widget_reply_time', ''),
            'realtime' => TicketRealtime::publicConfig(),
        ];
    }

    public static function mailbox(): ?Integration
    {
        $id = setting('chat_widget_mailbox');

        return $id ? Integration::query()->find((int) $id) : null;
    }

    public static function emailWhenAway(): bool
    {
        return (bool) setting('chat_widget_email_away', true);
    }

    /**
     * New chat → new ticket.
     *
     * @param  array{name: string, email: string, message: string, page?: string|null, subject?: string}  $data
     * @return array{0: Ticket, 1: string} the ticket and the visitor's token (only time it's shown)
     */
    public static function start(array $data, Request $request): array
    {
        $token = Str::random(48);

        $ticket = DB::transaction(function () use ($data, $request, $token) {
            $ticket = Ticket::query()->create([
                'subject' => isset($data['subject']) ? Str::limit((string) $data['subject'], 200, '')
                    : 'Website chat: '.Str::limit(trim(preg_replace('/\s+/', ' ', $data['message']) ?? ''), 70),
                'status' => 'open',
                'priority' => 'normal',
                'channel' => 'chat',
                'chat_token' => hash('sha256', $token),
                'visitor_last_seen_at' => now(),
                'page' => isset($data['page']) ? Str::limit((string) $data['page'], 250, '') : null,
                'integration_id' => self::mailbox()?->id,
                'requester_name' => $data['name'],
                'requester_email' => strtolower($data['email']),
                'assigned_to' => TicketAssigner::forTarget(setting('chat_widget_assign_to')),
                'last_customer_reply_at' => now(),
                'last_activity_at' => now(),
            ]);
            self::addVisitorMessage($ticket, $data['message'], $request);

            return $ticket;
        });

        TicketNotifier::customerMessage($ticket, $ticket->messages()->reorder('id', 'desc')->firstOrFail(), true);

        return [$ticket, $token];
    }

    /**
     * A chat ends when staff resolve or close its ticket. The visitor's next question starts a NEW
     * ticket (name and email already filled in), so old and new questions never mix.
     */
    public static function ended(Ticket $ticket): bool
    {
        return in_array($ticket->status, ['resolved', 'closed'], true);
    }

    /**
     * After "talk to a person": the bot conversation becomes an internal note on the ticket, so the
     * agent sees what the visitor already read and chose, and a "handoff" insight is logged.
     *
     * @param  list<array{from: string, text: string}>  $transcript
     */
    public static function attachBotContext(Ticket $ticket, array $transcript, ?string $context, ?ChatBotNode $form = null): void
    {
        if ($transcript !== []) {
            $text = "Conversation with the bot before this chat:\n\n".collect($transcript)->take(-40)
                ->map(fn ($line) => ($line['from'] === 'visitor' ? 'Visitor: ' : 'Bot: ').Str::limit(trim((string) $line['text']), 400))
                ->implode("\n");
            if ($context) {
                $text .= "\n\nContext: {$context}";
            }
            $ticket->messages()->create(['type' => 'note', 'body_text' => $text, 'body_html' => EmailBody::textToHtml($text)]);
        }
        ChatBotEvent::query()->create([
            'type' => 'handoff', 'ticket_id' => $ticket->id, 'node_id' => $form?->id,
            'context' => ChatBot::cleanContext($context),
            'query' => collect($transcript)->where('from', 'visitor')->last()['text'] ?? null,
        ]);
    }

    /**
     * The widget reports the last message the visitor has really seen (panel open, tab visible).
     * Chat replies up to there show "Seen in the chat" and are never emailed (EmailUnseenChatReply).
     */
    public static function markSeen(Ticket $ticket, int $upToId): void
    {
        if ($upToId > 0) {
            $ticket->messages()->where('delivery_status', 'chat')->whereNull('sent_at')->where('id', '<=', $upToId)->update(['sent_at' => now()]);
        }
    }

    public static function findByToken(?string $token): ?Ticket
    {
        if (! is_string($token) || strlen($token) < 20) {
            return null;
        }

        return Ticket::query()->where('channel', 'chat')->where('chat_token', hash('sha256', $token))->first();
    }

    public static function post(Ticket $ticket, string $body, Request $request): TicketMessage
    {
        $message = DB::transaction(function () use ($ticket, $body, $request) {
            $message = self::addVisitorMessage($ticket, $body, $request);
            // Only active chats get messages (ended ones are refused before this), so "waiting" → open.
            $ticket->update([
                'status' => 'open',
                'is_unread' => true,
                'visitor_last_seen_at' => now(),
                'last_customer_reply_at' => now(),
                'last_activity_at' => now(),
            ]);

            return $message;
        });
        TicketNotifier::customerMessage($ticket->fresh() ?? $ticket, $message, false);

        return $message;
    }

    /**
     * What the visitor sees: their messages and staff replies (never notes or history lines).
     *
     * @return list<array<string, mixed>>
     */
    public static function messagesFor(Ticket $ticket, int $afterId = 0): array
    {
        $messages = $ticket->messages()->with('user:id,name')
            ->whereIn('type', ['customer', 'reply', 'auto'])
            ->where('id', '>', $afterId)
            ->get();

        // "I'm still here": remembered at most every 30 s, so polling doesn't write on every call.
        if (! $ticket->visitor_last_seen_at || $ticket->visitor_last_seen_at->isBefore(now()->subSeconds(30))) {
            $ticket->forceFill(['visitor_last_seen_at' => now()])->saveQuietly();
        }

        return $messages
            ->map(fn (TicketMessage $m) => [
                'id' => $m->id,
                'from' => $m->type === 'customer' ? 'visitor' : 'agent',
                'name' => $m->type === 'customer' ? ($m->from_name ?: 'You') : ($m->type === 'auto' ? self::config()['site'] : ($m->user->name ?? self::config()['site'])),
                'text' => (string) $m->body_text,
                'at' => $m->created_at?->toIso8601String(),
            ])->values()->all();
    }

    private static function addVisitorMessage(Ticket $ticket, string $body, Request $request): TicketMessage
    {
        $body = Str::limit(trim($body), 5000, '');

        return $ticket->messages()->create([
            'type' => 'customer',
            'from_name' => $ticket->requester_name,
            'from_email' => $ticket->requester_email,
            'body_html' => EmailBody::textToHtml($body),
            'body_text' => $body,
            // Unique id so an emailed agent reply can thread back to this conversation.
            'message_id' => 'chat'.$ticket->id.'.'.Str::lower(Str::random(16)).'@'.((string) parse_url((string) config('app.url'), PHP_URL_HOST) ?: 'localhost'),
            'subject' => $ticket->subject,
        ]);
    }
}
