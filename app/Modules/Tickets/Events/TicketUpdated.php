<?php

declare(strict_types=1);

namespace App\Modules\Tickets\Events;

use Illuminate\Broadcasting\Channel;
use Illuminate\Broadcasting\PrivateChannel;
use Illuminate\Contracts\Broadcasting\ShouldBroadcastNow;

/**
 * "Something changed on this ticket, fetch it": a nudge, never the content. The visitor's widget and
 * the agent's ticket page then load the change through the normal endpoints (same permission checks
 * as polling). Sent by App\Modules\Tickets\Support\TicketRealtime. WEBSITE_CHAT.md §14.
 */
class TicketUpdated implements ShouldBroadcastNow
{
    /** @param list<string> $publicChannels  @param list<string> $privateChannels */
    public function __construct(public string $what, private array $publicChannels, private array $privateChannels) {}

    /** @return list<Channel> */
    public function broadcastOn(): array
    {
        return [
            ...array_map(fn ($name) => new Channel($name), $this->publicChannels),
            ...array_map(fn ($name) => new PrivateChannel($name), $this->privateChannels),
        ];
    }

    public function broadcastAs(): string
    {
        return 'ticket.updated';
    }

    /** @return array<string, string> */
    public function broadcastWith(): array
    {
        return ['what' => $this->what];
    }
}
