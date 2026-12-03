<?php

declare(strict_types=1);

namespace App\Modules\Tickets\Support;

use App\Models\User;
use App\Modules\Tickets\Models\Ticket;
use App\Modules\Tickets\Models\TicketMessage;
use App\Notifications\AdminAlert;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Notification;
use Throwable;

/**
 * Bell notifications in the admin (saved, and live over Reverb). Settings › Tickets › "Who gets a
 * bell notification for a new ticket":
 *
 *   New ticket, assigned    assignee_managers (default): the assignee + supervisors (tickets.manage / super admins)
 *                           assignee:                    only the assignee
 *                           everyone:                    everyone with tickets.view
 *   New ticket, unassigned  everyone with tickets.view
 *   Customer reply          the assignee (unassigned: everyone with tickets.view)
 *
 * Nobody is told twice, and the bell needs the queue (Horizon) running: AdminAlert is queued.
 */
class TicketNotifier
{
    public static function customerMessage(Ticket $ticket, TicketMessage $message, bool $isNew): void
    {
        try {
            $url = route('admin.tickets.show', $ticket);
            $who = $message->from_name ?: $message->from_email;
            $assignee = $ticket->assignee;
            $ref = $ticket->reference();

            if (! $assignee) {
                self::send(self::staff('tickets.view'), ($isNew ? 'New ticket' : 'Reply on unassigned ticket')." {$ref} from {$who}", $url);

                return;
            }
            if (! $isNew) {
                $assignee->notify(new AdminAlert("{$who} replied on {$ref}", $url, 'bi-reply'));

                return;
            }

            $assignee->notify(new AdminAlert("New ticket {$ref} from {$who} assigned to you", $url, 'bi-ticket-detailed'));
            $others = match (TicketSettings::notifyNew()) {
                'assignee' => collect(),
                'everyone' => self::staff('tickets.view'),
                default => self::staff('tickets.manage'),
            };
            self::send($others->reject(fn (User $u) => $u->is($assignee)), "New ticket {$ref} from {$who} (assigned to {$assignee->name})", $url);
        } catch (Throwable $e) {
            report($e);
        }
    }

    /** @return Collection<int, User> active users with the permission (super admins always) */
    private static function staff(string $permission): Collection
    {
        return User::query()->where('status', 'active')->get()->filter(fn (User $u) => $u->isSuperAdmin() || $u->can($permission))->values();
    }

    /** @param Collection<int, User> $users */
    private static function send(Collection $users, string $text, string $url): void
    {
        if ($users->isNotEmpty()) {
            Notification::send($users, new AdminAlert($text, $url, 'bi-ticket-detailed'));
        }
    }
}
