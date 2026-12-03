<?php

declare(strict_types=1);

namespace App\Modules\Tickets\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * A button in the chat bot menu.
 *
 * @property int $id
 * @property int|null $parent_id
 * @property string|null $context
 * @property string $label
 * @property string $type
 * @property string|null $content
 * @property array<string, mixed>|null $config
 * @property int $sort_order
 * @property bool $is_active
 */
class ChatBotNode extends Model
{
    /** What a button can do. Shown in the bot builder. */
    public const TYPES = [
        'answer' => 'Show an answer',
        'menu' => 'Open more buttons',
        'faq_group' => 'List an FAQ group',
        'faq_search' => 'Ask a question (search FAQs)',
        'link' => 'Open a link',
        'form' => 'Collect details → ticket',
        'webhook' => 'Look up via webhook',
        'action' => 'Run a project action',
        'handoff' => 'Talk to a person',
    ];

    protected $fillable = ['parent_id', 'context', 'label', 'type', 'content', 'config', 'sort_order', 'is_active'];

    protected function casts(): array
    {
        return ['config' => 'array', 'is_active' => 'boolean', 'sort_order' => 'integer'];
    }

    /** @return BelongsTo<ChatBotNode, $this> */
    public function parent(): BelongsTo
    {
        return $this->belongsTo(self::class, 'parent_id');
    }

    /** @return HasMany<ChatBotNode, $this> */
    public function children(): HasMany
    {
        return $this->hasMany(self::class, 'parent_id')->orderBy('sort_order')->orderBy('id');
    }

    /** @param Builder<ChatBotNode> $query */
    public function scopeForContext(Builder $query, ?string $context): void
    {
        $context === null || $context === '' ? $query->whereNull('context') : $query->where('context', $context);
    }

    public function setting(string $key, mixed $default = null): mixed
    {
        return data_get($this->config, $key, $default);
    }
}
