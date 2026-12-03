<?php

declare(strict_types=1);

namespace App\Modules\Tickets\Jobs;

use App\Modules\Tickets\Models\TicketMessage;
use App\Modules\Tickets\Support\ChatWidget;
use App\Modules\Tickets\Support\TicketMailer;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;

/**
 * Safety net for website chat: a reply was shown in the chat because the visitor was there, but they
 * left before their bubble fetched it. A few minutes later, if it still wasn't fetched, email it, so
 * no answer is ever lost. (Only when "Email our replies when the visitor has left" is on.)
 */
class EmailUnseenChatReply implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public function __construct(public int $messageId) {}

    public function handle(): void
    {
        $message = TicketMessage::query()->with('ticket', 'user')->find($this->messageId);
        $ticket = $message?->ticket;

        if (! $message || ! $ticket || $message->delivery_status !== 'chat' || ! ChatWidget::emailWhenAway() || ! $ticket->requester_email) {
            return;
        }
        if ($message->sent_at !== null) {
            return;   // the visitor saw it (ChatWidget::markSeen)
        }
        // Run too early (a queue that ignores delays): never email a reply the visitor may still fetch.
        if ($message->created_at && $message->created_at->isAfter(now()->subMinutes(ChatWidget::UNSEEN_EMAIL_MINUTES)->addSeconds(10))) {
            return;
        }

        $message->forceFill([
            'delivery_status' => 'queued',
            'body_html' => $message->body_html.TicketMailer::signature($message->user),
        ])->save();
        SendTicketMessage::dispatch($message->id);
        $ticket->logEvent(null, 'The visitor left before seeing a chat reply, so it was emailed to '.$ticket->requester_email);
    }
}
