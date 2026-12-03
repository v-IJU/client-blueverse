<?php

declare(strict_types=1);

namespace App\Modules\Tickets\Models;

use App\Models\User;
use App\Modules\Integrations\Models\Integration;
use App\Modules\Tickets\Support\TicketRealtime;
use App\Modules\Tickets\Support\TicketSettings;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * @property int $id
 * @property string $subject
 * @property string $status
 * @property string $priority
 * @property string $channel
 * @property string|null $chat_token
 * @property Carbon|null $visitor_last_seen_at
 * @property string|null $page
 * @property int|null $integration_id
 * @property string|null $requester_name
 * @property string $requester_email
 * @property int|null $assigned_to
 * @property bool $is_unread
 * @property Carbon|null $first_response_at
 * @property Carbon|null $last_activity_at
 * @property Carbon|null $resolved_at
 */
class Ticket extends Model
{
    /** Status / assignee changes: realtime nudge (the visitor's chat ends at once when resolved). */
    protected static function booted(): void
    {
        static::created(function (Ticket $ticket): void {
            DB::afterCommit(fn () => TicketRealtime::nudge($ticket, 'created', false));
        });
        static::updated(function (Ticket $ticket): void {
            if ($ticket->wasChanged(['status', 'assigned_to', 'priority'])) {
                DB::afterCommit(fn () => TicketRealtime::nudge($ticket, 'status', $ticket->wasChanged('status')));
            }
        });
    }

    public const STATUSES = ['open' => 'Open', 'pending' => 'Waiting on customer', 'resolved' => 'Resolved', 'closed' => 'Closed'];

    public const PRIORITIES = ['low' => 'Low', 'normal' => 'Normal', 'high' => 'High', 'urgent' => 'Urgent'];

    protected $hidden = ['chat_token'];

    protected $fillable = [
        'subject', 'status', 'priority', 'channel', 'chat_token', 'visitor_last_seen_at', 'page', 'integration_id', 'requester_name', 'requester_email', 'requester_phone',
        'assigned_to', 'created_by', 'is_unread', 'first_response_at', 'last_customer_reply_at', 'last_agent_reply_at', 'resolved_at', 'last_activity_at',
    ];

    protected function casts(): array
    {
        return [
            'is_unread' => 'boolean',
            'first_response_at' => 'datetime',
            'last_customer_reply_at' => 'datetime',
            'last_agent_reply_at' => 'datetime',
            'resolved_at' => 'datetime',
            'last_activity_at' => 'datetime',
            'visitor_last_seen_at' => 'datetime',
        ];
    }

    /** @return HasMany<TicketMessage, $this> */
    public function messages(): HasMany
    {
        return $this->hasMany(TicketMessage::class)->orderBy('id');
    }

    /** @return BelongsTo<User, $this> */
    public function assignee(): BelongsTo
    {
        return $this->belongsTo(User::class, 'assigned_to');
    }

    /** @return BelongsTo<Integration, $this> */
    public function integration(): BelongsTo
    {
        return $this->belongsTo(Integration::class);
    }

    /** A line in the conversation's history: "Viju assigned this to Ravi". Never emailed. */
    public function logEvent(?User $by, string $text): void
    {
        $this->messages()->create(['type' => 'event', 'user_id' => $by?->id, 'body_text' => $text, 'body_html' => e($text)]);
    }

    /** TKT-00042: shown in the admin and put in email subjects ([TKT-00042]) to keep replies on the ticket. */
    public function reference(): string
    {
        return TicketSettings::prefix().'-'.str_pad((string) $this->id, 5, '0', STR_PAD_LEFT);
    }

    /**
     * Website chat: "Live" = the chat is still going (open / waiting) AND the visitor's chat window
     * checked for messages in the last 2 minutes (it checks every 4 s when open, 30 s when closed).
     * A resolved / closed chat has ended for the visitor, so it is never live.
     */
    public function visitorOnline(): bool
    {
        return $this->channel === 'chat' && $this->isOpen() && $this->visitor_last_seen_at?->isAfter(now()->subMinutes(2)) === true;
    }

    public function channelLabel(): string
    {
        return match ($this->channel) {
            'email' => 'Email',
            'chat' => 'Website chat',
            default => 'Created by staff',
        };
    }

    public function channelIcon(): string
    {
        return match ($this->channel) {
            'email' => 'bi-envelope',
            'chat' => 'bi-chat-dots',
            default => 'bi-telephone',
        };
    }

    public function isOpen(): bool
    {
        return in_array($this->status, ['open', 'pending'], true);
    }

    /** @param Builder<Ticket> $query */
    public function scopeActive(Builder $query): void
    {
        $query->whereIn('status', ['open', 'pending']);
    }

    public function statusColor(): string
    {
        return match ($this->status) {
            'open' => 'primary',
            'pending' => 'warning',
            'resolved' => 'success',
            default => 'secondary',
        };
    }

    public function priorityColor(): string
    {
        return match ($this->priority) {
            'urgent' => 'danger',
            'high' => 'warning',
            'low' => 'secondary',
            default => 'info',
        };
    }
}
