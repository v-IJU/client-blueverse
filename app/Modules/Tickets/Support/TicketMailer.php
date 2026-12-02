<?php

declare(strict_types=1);

namespace App\Modules\Tickets\Support;

use App\Models\User;
use App\Modules\Integrations\Support\Mail\Mailboxes;
use App\Modules\Tickets\Jobs\SendTicketMessage;
use App\Modules\Tickets\Models\Ticket;
use App\Modules\Tickets\Models\TicketMessage;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use Symfony\Component\Mime\Address;
use Symfony\Component\Mime\Email;

/**
 * Staff replies and acknowledgements go out from the ticket's connected mailbox (Gmail / Outlook / IMAP),
 * so the customer sees a normal conversation with the company's own address. Threading headers
 * (Message-ID, In-Reply-To, References) keep it in the same thread in their mail app, and the
 * [TKT-00042] tag in the subject is the fallback.
 */
class TicketMailer
{
    /**
     * Save a staff reply (or an automatic one) on the ticket and queue the email.
     * $chatOnly: website chat and the visitor is online → delivered in the chat window, not emailed.
     *
     * @param  list<string>  $cc
     */
    public static function queueReply(Ticket $ticket, string $html, ?User $agent, array $cc = [], string $type = 'reply', bool $chatOnly = false): TicketMessage
    {
        $thread = $ticket->messages()->whereNotNull('message_id')->get(['type', 'message_id', 'external_thread_id']);
        $lastCustomer = $thread->where('type', 'customer')->last();

        $message = TicketMessage::query()->create([
            'ticket_id' => $ticket->id,
            'type' => $type,
            'user_id' => $agent?->id,
            'from_email' => $ticket->integration?->account,
            'to' => [$ticket->requester_email],
            'cc' => array_values(array_filter($cc)),
            'subject' => self::subject($ticket),
            'body_html' => $html,
            'body_text' => self::toText($html),
            'message_id' => self::newMessageId($ticket),
            'in_reply_to' => $lastCustomer->message_id ?? $thread->last()?->message_id,
            'references' => $thread->pluck('message_id')->take(-20)->implode(' ') ?: null,
            'integration_id' => $ticket->integration_id,
            'external_thread_id' => $thread->whereNotNull('external_thread_id')->last()?->external_thread_id,
            // Website chat with the visitor still there: shown in their chat window, no email.
            'delivery_status' => $chatOnly ? 'chat' : 'queued',
        ]);

        if (! $chatOnly) {
            SendTicketMessage::dispatch($message->id)->afterCommit();
        }

        return $message;
    }

    /** Automatic "we received your request" on a new ticket. */
    public static function acknowledge(Ticket $ticket): void
    {
        $text = TicketSettings::fill(TicketSettings::acknowledgeMessage(), [
            'name' => $ticket->requester_name ?: 'there',
            'ticket' => $ticket->reference(),
            'subject' => $ticket->subject,
            'site' => (string) setting('site_name', config('app.name')),
        ]);
        self::queueReply($ticket, EmailBody::textToHtml($text), null, [], 'auto');
    }

    /** Called by the queued job: build and send. */
    public static function send(TicketMessage $message): void
    {
        $ticket = $message->ticket;
        $email = self::build($message);

        $integration = $ticket->integration;
        if ($integration) {
            $externalId = Mailboxes::driver($integration)->send($integration, $email, $message->external_thread_id);
        } else {
            // Manual ticket without a mailbox: the app's normal mailer (MAIL_* in .env).
            Mail::mailer()->getSymfonyTransport()->send($email);
            $externalId = null;
        }

        $message->forceFill(['delivery_status' => 'sent', 'delivery_error' => null, 'sent_at' => now(), 'external_id' => $externalId])->save();
    }

    public static function build(TicketMessage $message): Email
    {
        $ticket = $message->ticket;
        $siteName = (string) setting('site_name', config('app.name'));
        $fromAddress = $ticket->integration?->account ?: (string) config('mail.from.address');
        $fromName = $message->type === 'reply' && $message->user ? "{$message->user->name} · {$siteName}" : $siteName;

        $email = (new Email)
            ->from(new Address($fromAddress, $fromName))
            ->to(new Address($ticket->requester_email, (string) $ticket->requester_name))
            ->subject((string) $message->subject)
            ->html(self::layout((string) $message->body_html))
            ->text((string) $message->body_text);

        foreach ((array) $message->cc as $cc) {
            $email->addCc($cc);
        }

        $headers = $email->getHeaders();
        $headers->addIdHeader('Message-ID', (string) $message->message_id);
        if ($message->in_reply_to) {
            $headers->addIdHeader('In-Reply-To', $message->in_reply_to);
        }
        if ($message->references) {
            $headers->addIdHeader('References', array_values(array_filter(explode(' ', $message->references))));
        }
        if ($message->type === 'auto') {
            $headers->addTextHeader('Auto-Submitted', 'auto-replied');   // other systems won't auto-reply back
        }

        foreach ($message->attachments as $attachment) {
            $stream = TicketFiles::disk()->readStream($attachment->path);
            if ($stream) {
                $email->attach($stream, $attachment->name, $attachment->mime);
            }
        }

        return $email;
    }

    public static function subject(Ticket $ticket): string
    {
        return 'Re: '.$ticket->subject.' ['.$ticket->reference().']';
    }

    public static function signature(?User $agent): string
    {
        $text = trim(TicketSettings::fill(TicketSettings::signature(), [
            'agent' => $agent->name ?? '',
            'site' => (string) setting('site_name', config('app.name')),
        ]));

        return $text === '' ? '' : '<p>'.nl2br(e($text)).'</p>';
    }

    private static function newMessageId(Ticket $ticket): string
    {
        $domain = Str::after((string) ($ticket->integration?->account ?: config('mail.from.address')), '@') ?: (string) parse_url((string) config('app.url'), PHP_URL_HOST);

        return 'tkt'.$ticket->id.'.'.Str::lower(Str::random(16)).'@'.($domain ?: 'localhost');
    }

    private static function toText(string $html): string
    {
        $text = preg_replace(['/<br\s*\/?>/i', '/<\/(p|div|li|h\d)>/i'], "\n", $html) ?? $html;

        return trim(html_entity_decode(strip_tags($text), ENT_QUOTES | ENT_HTML5));
    }

    private static function layout(string $html): string
    {
        return '<!DOCTYPE html><html><body style="font-family:-apple-system,Segoe UI,Roboto,Arial,sans-serif;font-size:14px;line-height:1.6;color:#1f2937">'.$html.'</body></html>';
    }
}
