<?php

declare(strict_types=1);

namespace App\Modules\Tickets\Support;

use App\Core\Tenancy\Tenancy;
use App\Modules\Tickets\Events\TicketUpdated;
use App\Modules\Tickets\Models\Ticket;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Optional WebSockets (Laravel Reverb) for website chat. WEBSITE_CHAT.md §14.
 *
 * Polling always works. When BROADCAST_CONNECTION=reverb, every new message / status change also
 * sends a TicketUpdated nudge, so the visitor's bubble and the agent's ticket page refresh at once
 * and poll only every 30 s as a safety net.
 *
 *   visitor  public channel  "lkchat.{hash}"            (hash of the chat token: unguessable, payload has no content)
 *   agents   private channel "tickets.{id}" / "tenant.{tenant}.tickets.{id}"   (the open ticket)
 *            private channel "tickets" / "tenant.{tenant}.tickets"             (ticket list + sidebar badge)
 *            auth: tickets.view, routes/channels.php
 */
class TicketRealtime
{
    public static function enabled(): bool
    {
        return config('broadcasting.default') === 'reverb' && (string) config('broadcasting.connections.reverb.key') !== '';
    }

    /** Browser connection settings for the widget (/chat/config), null when realtime is off. */
    public static function publicConfig(): ?array
    {
        if (! self::enabled()) {
            return null;
        }

        return [
            'key' => (string) config('broadcasting.connections.reverb.key'),
            'host' => (string) config('starter.reverb_public.host'),
            'port' => (int) (config('starter.reverb_public.port') ?: (config('starter.reverb_public.scheme') === 'https' ? 443 : 80)),
            'tls' => config('starter.reverb_public.scheme') === 'https',
        ];
    }

    public static function visitorChannel(Ticket $ticket): ?string
    {
        return $ticket->channel === 'chat' && $ticket->chat_token ? 'lkchat.'.substr(hash('sha256', 'lkchat|'.$ticket->chat_token), 0, 40) : null;
    }

    /** The ticket list + sidebar badge of every agent: "tickets" / "tenant.{tenant}.tickets". */
    public static function listChannel(): string
    {
        return Tenancy::inTenant() ? 'tenant.'.Tenancy::tenant()?->getTenantKey().'.tickets' : 'tickets';
    }

    public static function agentChannel(int $ticketId): string
    {
        return Tenancy::inTenant() ? 'tenant.'.Tenancy::tenant()?->getTenantKey().'.tickets.'.$ticketId : 'tickets.'.$ticketId;
    }

    /**
     * Never slows or breaks a chat: skipped when Reverb is off, and after a failure it pauses for a
     * minute (so a stopped Reverb server doesn't add a timeout to every message).
     */
    public static function nudge(Ticket $ticket, string $what, bool $visitor = true): void
    {
        if (! self::enabled() || Cache::get('tickets.realtime.down')) {
            return;
        }
        $public = $visitor && ($channel = self::visitorChannel($ticket)) ? [$channel] : [];

        try {
            event(new TicketUpdated($what, $public, [self::agentChannel((int) $ticket->id), self::listChannel()]));
        } catch (Throwable $e) {
            Cache::put('tickets.realtime.down', true, 60);
            Log::warning('Ticket realtime nudge not sent (polling continues): '.$e->getMessage());
        }
    }
}
