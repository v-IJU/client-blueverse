<?php

declare(strict_types=1);

namespace App\Modules\Tickets\Models;

use App\Models\User;
use App\Modules\Tickets\Support\TicketRealtime;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * One entry in a ticket's conversation.
 *   customer: email from the customer      reply: staff answer (emailed)
 *   note:     internal, never emailed      auto:  automatic acknowledgement (emailed)
 *   event:    history line (assigned, status changed…), never emailed
 *
 * @property int $id
 * @property int $ticket_id
 * @property string $type
 * @property int|null $user_id
 * @property string|null $from_name
 * @property string|null $from_email
 * @property list<string>|null $to
 * @property list<string>|null $cc
 * @property string|null $subject
 * @property string|null $body_html
 * @property string|null $quoted_html
 * @property string|null $body_text
 * @property string|null $message_id
 * @property string|null $in_reply_to
 * @property string|null $references
 * @property int|null $integration_id
 * @property string|null $external_id
 * @property string|null $external_thread_id
 * @property string|null $delivery_status
 * @property string|null $delivery_error
 * @property Carbon|null $sent_at
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 */
class TicketMessage extends Model
{
    /** Realtime nudge (only when Reverb is on). Notes / history reach agents only. */
    protected static function booted(): void
    {
        static::created(function (TicketMessage $message): void {
            DB::afterCommit(function () use ($message) {
                $ticket = $message->ticket;
                if ($ticket) {
                    TicketRealtime::nudge($ticket, 'message', in_array($message->type, ['customer', 'reply', 'auto'], true));
                }
            });
        });
    }

    protected $fillable = [
        'ticket_id', 'type', 'user_id', 'from_name', 'from_email', 'to', 'cc', 'subject', 'body_html', 'quoted_html', 'body_text',
        'message_id', 'in_reply_to', 'references', 'integration_id', 'external_id', 'external_thread_id', 'delivery_status', 'delivery_error', 'sent_at',
    ];

    protected function casts(): array
    {
        return ['to' => 'array', 'cc' => 'array', 'sent_at' => 'datetime'];
    }

    /** @return BelongsTo<Ticket, $this> */
    public function ticket(): BelongsTo
    {
        return $this->belongsTo(Ticket::class);
    }

    /** @return BelongsTo<User, $this> */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /** @return HasMany<TicketAttachment, $this> */
    public function attachments(): HasMany
    {
        return $this->hasMany(TicketAttachment::class);
    }

    public function isFromCustomer(): bool
    {
        return $this->type === 'customer';
    }

    public function isEmailed(): bool
    {
        return in_array($this->type, ['reply', 'auto'], true);
    }

    public function authorName(): string
    {
        return match ($this->type) {
            'customer' => $this->from_name ?: (string) $this->from_email,
            'auto' => 'Automatic reply',
            default => $this->user->name ?? 'Staff',
        };
    }
}
