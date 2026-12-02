<?php

declare(strict_types=1);

namespace App\Modules\Tickets\Support;

use App\Modules\Integrations\Models\Integration;
use App\Modules\Integrations\Support\Mail\FetchedEmail;
use App\Modules\Tickets\Models\Ticket;
use App\Modules\Tickets\Models\TicketAttachment;
use App\Modules\Tickets\Models\TicketMessage;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * One fetched email → a new ticket, or a reply on the ticket it belongs to.
 *
 * Finding the ticket, in order:
 *   1. In-Reply-To / References point to a message we already have (normal "Reply" in any mail app)
 *   2. The subject contains the ticket reference, e.g. "Re: Order late [TKT-00042]"
 * Skipped: emails already imported, our own sent mail, and automatic mail (out-of-office, bounces, bulk).
 */
class InboundProcessor
{
    /** @return TicketMessage|null the new message, null when skipped */
    public function process(Integration $integration, FetchedEmail $fetched): ?TicketMessage
    {
        if (TicketMessage::query()->where('integration_id', $integration->id)->where('external_id', $fetched->externalId)->exists()) {
            return null;
        }

        $email = ParsedEmail::fromRaw($fetched->raw);

        $ownAddress = strtolower((string) $integration->account);
        if ($email->fromEmail === '' || ($ownAddress !== '' && $email->fromEmail === $ownAddress)) {
            return null;   // nobody, or a copy of mail we sent
        }
        if ($email->messageId && TicketMessage::query()->where('message_id', $email->messageId)->exists()) {
            return null;   // same email arrived through another mailbox
        }
        if ($email->isAutomated()) {
            return null;
        }

        $ticket = $this->findTicket($email);
        $isNew = $ticket === null;

        [$ticket, $message] = DB::transaction(function () use ($integration, $fetched, $email, $ticket) {
            if ($ticket === null) {
                $ticket = Ticket::query()->create([
                    'subject' => Str::limit(self::stripReference($email->subject), 250, ''),
                    'status' => 'open',
                    'priority' => 'normal',
                    'channel' => 'email',
                    'integration_id' => $integration->id,
                    'requester_name' => $email->fromName ?: null,
                    'requester_email' => $email->replyTo ?: $email->fromEmail,
                    'assigned_to' => TicketAssigner::pick($integration),   // Integrations → mailbox → "New tickets go to"
                    'last_customer_reply_at' => now(),
                    'last_activity_at' => now(),
                ]);
            }

            $message = TicketMessage::query()->create([
                'ticket_id' => $ticket->id,
                'type' => 'customer',
                'from_name' => $email->fromName ?: null,
                'from_email' => $email->fromEmail,
                'to' => $email->to,
                'cc' => $email->cc,
                'subject' => Str::limit($email->subject, 250, ''),
                'message_id' => $email->messageId ? Str::limit($email->messageId, 490, '') : null,
                'in_reply_to' => $email->inReplyTo ? Str::limit($email->inReplyTo, 490, '') : null,
                'references' => $email->references ? implode(' ', array_slice($email->references, -20)) : null,
                'integration_id' => $integration->id,
                'external_id' => $fetched->externalId,
                'external_thread_id' => $fetched->threadId,
            ]);

            $cidUrls = $this->storeAttachments($message, $email);
            $body = EmailBody::prepare($email->html, $email->text, $cidUrls);
            $message->update(['body_html' => $body['html'], 'quoted_html' => $body['quoted'], 'body_text' => Str::limit($body['text'], 60000, '')]);

            $reopen = in_array($ticket->status, ['pending', 'resolved'], true) || ($ticket->status === 'closed' && TicketSettings::reopenClosed());
            $ticket->update([
                'status' => $reopen ? 'open' : $ticket->status,
                'resolved_at' => $reopen ? null : $ticket->resolved_at,
                'is_unread' => true,
                'last_customer_reply_at' => now(),
                'last_activity_at' => now(),
            ]);

            return [$ticket, $message];
        });

        TicketNotifier::customerMessage($ticket, $message, $isNew);
        if ($isNew && TicketSettings::autoAcknowledge()) {
            TicketMailer::acknowledge($ticket);
        }

        return $message;
    }

    public static function stripReference(string $subject): string
    {
        return trim((string) preg_replace('/\s*\[[A-Z]{1,8}-\d+\]\s*/', ' ', $subject)) ?: '(no subject)';
    }

    private function findTicket(ParsedEmail $email): ?Ticket
    {
        if ($ids = $email->threadIds()) {
            $ticketId = TicketMessage::query()->whereIn('message_id', $ids)->orderByDesc('id')->value('ticket_id');
            if ($ticketId) {
                return Ticket::query()->find($ticketId);
            }
        }
        if (preg_match('/\[('.preg_quote(TicketSettings::prefix(), '/').')-(\d+)\]/i', $email->subject, $m)) {
            $ticket = Ticket::query()->find((int) $m[2]);
            // Only when it's the same customer: stops strangers posting into tickets by guessing numbers.
            if ($ticket && strcasecmp($ticket->requester_email, $email->fromEmail) === 0) {
                return $ticket;
            }
        }

        return null;
    }

    /** @return array<string, string> content-id → URL for inline images */
    private function storeAttachments(TicketMessage $message, ParsedEmail $email): array
    {
        $max = (int) config('integrations.mail.max_attachment_mb', 20) * 1048576;
        $cidUrls = [];
        foreach ($email->attachments as $file) {
            if (strlen($file['content']) === 0 || strlen($file['content']) > $max) {
                continue;
            }
            $attachment = TicketAttachment::query()->create([
                'ticket_message_id' => $message->id,
                'path' => TicketFiles::put($file['content'], $file['name']),
                'name' => Str::limit($file['name'], 200, ''),
                'mime' => Str::limit($file['mime'], 140, ''),
                'size' => strlen($file['content']),
                'content_id' => $file['content_id'],
            ]);
            if ($file['content_id']) {
                $cidUrls[$file['content_id']] = route('admin.tickets.attachment', $attachment);
            }
        }

        return $cidUrls;
    }
}
