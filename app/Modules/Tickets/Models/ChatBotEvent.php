<?php

declare(strict_types=1);

namespace App\Modules\Tickets\Models;

use App\Modules\Faqs\Models\Faq;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * @property int $id
 * @property string $type
 * @property string|null $query
 * @property int|null $faq_id
 * @property int|null $node_id
 * @property int|null $ticket_id
 * @property string|null $context
 */
class ChatBotEvent extends Model
{
    public const UPDATED_AT = null;

    protected $fillable = ['type', 'query', 'faq_id', 'node_id', 'ticket_id', 'context'];

    /** @return BelongsTo<Faq, $this> */
    public function faq(): BelongsTo
    {
        return $this->belongsTo(Faq::class);
    }
}
