<?php

declare(strict_types=1);

namespace App\Modules\Tickets\Support;

use App\Modules\Tickets\Models\Ticket;
use App\Modules\Tickets\Models\TicketMessage;
use App\Notifications\AdminAlert;
use Throwable;

/** Bell notifications in the admin: new ticket → everyone with tickets.view; reply → the assignee. */
class TicketNotifier
{
    public static function customerMessage(Ticket $ticket, TicketMessage $message, bool $isNew): void
    {
        try {
            $url = route('admin.tickets.show', $ticket);
            $who = $message->from_name ?: $message->from_email;
            $assignee = $ticket->assignee;
            if ($assignee) {
                // Assigned (by the mailbox rule or by staff): only that person is told.
                $assignee->notify(new AdminAlert($isNew ? "New ticket {$ticket->reference()} from {$who} assigned to you" : "{$who} replied on {$ticket->reference()}", $url, $isNew ? 'bi-ticket-detailed' : 'bi-reply'));
            } else {
                AdminAlert::toAdmins(($isNew ? 'New ticket' : 'Reply on unassigned ticket')." {$ticket->reference()} from {$who}", $url, 'tickets.view', 'bi-ticket-detailed');
            }
        } catch (Throwable $e) {
            report($e);
        }
    }
}
