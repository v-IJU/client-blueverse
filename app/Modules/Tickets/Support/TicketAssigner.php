<?php

declare(strict_types=1);

namespace App\Modules\Tickets\Support;

use App\Models\User;
use App\Modules\Integrations\Models\Integration;
use App\Modules\Tickets\Models\Ticket;
use Illuminate\Support\Collection;
use Spatie\Permission\Models\Role;
use Throwable;

/**
 * Who gets a new ticket from a mailbox (Integrations → mailbox → "New tickets go to"):
 *   empty       → nobody (unassigned, everyone with tickets.view is notified)
 *   123         → that person
 *   role:agent  → shared between the active people with that role: whoever has the fewest open
 *                 tickets; on a tie, whoever got one longest ago
 * People without tickets.view (or deactivated) are never picked.
 */
class TicketAssigner
{
    public static function pick(Integration $integration): ?int
    {
        return self::forTarget($integration->setting('assign_to'));
    }

    /** Same rules for any source (mailbox setting, website chat setting…). */
    public static function forTarget(mixed $target): ?int
    {
        if ($target === null || $target === '') {
            return null;
        }

        if (is_string($target) && str_starts_with($target, 'role:')) {
            return self::fromRole(substr($target, 5));
        }

        $user = User::query()->where('status', 'active')->find((int) $target);

        return $user && self::canWork($user) ? $user->id : null;
    }

    /** @return Collection<int, User> */
    public static function roleMembers(string $role): Collection
    {
        try {
            return User::role($role)->where('status', 'active')->orderBy('id')->get()->filter(fn (User $u) => self::canWork($u))->values();
        } catch (Throwable) {
            return collect(); // role was deleted
        }
    }

    /** Roles that can work on tickets, for the "New tickets go to" list. @return Collection<int, Role> */
    public static function roles(): Collection
    {
        return Role::query()->where('name', '!=', 'super-admin')->orderBy('name')->get()
            ->filter(fn (Role $r) => $r->hasPermissionTo('tickets.view'))->values();
    }

    private static function fromRole(string $role): ?int
    {
        $members = self::roleMembers($role);
        if ($members->isEmpty()) {
            return null;
        }
        $ids = $members->pluck('id');

        $open = Ticket::query()->active()->whereIn('assigned_to', $ids)
            ->selectRaw('assigned_to, count(*) as total')->groupBy('assigned_to')->pluck('total', 'assigned_to');
        $lastGot = Ticket::query()->whereIn('assigned_to', $ids)
            ->selectRaw('assigned_to, max(id) as last_id')->groupBy('assigned_to')->pluck('last_id', 'assigned_to');

        return $members->sortBy([
            fn (User $a, User $b) => (int) ($open[$a->id] ?? 0) <=> (int) ($open[$b->id] ?? 0),
            fn (User $a, User $b) => (int) ($lastGot[$a->id] ?? 0) <=> (int) ($lastGot[$b->id] ?? 0),
        ])->first()?->id;
    }

    private static function canWork(User $user): bool
    {
        return $user->isSuperAdmin() || $user->can('tickets.view');
    }
}
