<?php

declare(strict_types=1);

namespace App\Modules\Tickets\Support\Bot\Actions;

use App\Modules\Tickets\Models\Ticket;
use App\Modules\Tickets\Support\Bot\ChatBotAction;

/**
 * Example project action: "What's happening with my request?" Copy it for order status etc.
 * Shows the status only when the reference AND the email match the same ticket.
 */
class TicketStatusAction implements ChatBotAction
{
    public function key(): string
    {
        return 'ticket-status';
    }

    public function label(): string
    {
        return 'Support request status';
    }

    public function fields(): array
    {
        return [
            ['name' => 'reference', 'label' => 'Request number (e.g. TKT-00042)', 'required' => true],
            ['name' => 'email', 'label' => 'Your email', 'type' => 'email', 'required' => true],
        ];
    }

    public function handle(array $fields): string
    {
        $id = (int) preg_replace('/\D/', '', $fields['reference'] ?? '');
        $ticket = $id > 0 ? Ticket::query()->find($id) : null;

        if (! $ticket || strcasecmp($ticket->requester_email, trim($fields['email'] ?? '')) !== 0) {
            return "We couldn't find a request with that number and email. Please check both, or talk to a person.";
        }

        $status = match ($ticket->status) {
            'open' => 'with our team: we will reply soon',
            'pending' => 'waiting for your reply (check your email)',
            'resolved' => 'resolved',
            default => 'closed',
        };

        return "Request {$ticket->reference()} is {$status}. Last update ".$ticket->last_activity_at?->diffForHumans().'.';
    }
}
