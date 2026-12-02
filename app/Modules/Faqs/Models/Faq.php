<?php

declare(strict_types=1);

namespace App\Modules\Faqs\Models;

use App\Core\Headless\TouchesContent;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;
use Spatie\Activitylog\LogOptions;
use Spatie\Activitylog\Traits\LogsActivity;

class Faq extends Model
{
    use LogsActivity, SoftDeletes, TouchesContent;

    protected $table = 'faqs';

    protected $attributes = ['is_active' => true];

    protected $fillable = [
        'question',
        'answer',
        'group_name',
        'sort_order',
        'is_active',
    ];

    protected function casts(): array
    {
        return [
            'sort_order' => 'integer',
            'is_active' => 'boolean',
        ];
    }

    public function getActivitylogOptions(): LogOptions
    {
        return LogOptions::defaults()
            ->useLogName('faqs')
            ->logFillable()
            ->logOnlyDirty()
            ->dontSubmitEmptyLogs();
    }

    /** @return list<string> */
    public function contentTags(): array
    {
        return ['faqs'];
    }

    /** @return array<string, mixed> */
    public function toContent(): array
    {
        return ['id' => $this->id, 'question' => $this->question, 'answer' => $this->answer, 'group' => $this->group_name];
    }
}
