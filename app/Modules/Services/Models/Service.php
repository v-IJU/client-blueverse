<?php

declare(strict_types=1);

namespace App\Modules\Services\Models;

use App\Core\Headless\TouchesContent;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;
use Spatie\Activitylog\LogOptions;
use Spatie\Activitylog\Traits\LogsActivity;

class Service extends Model
{
    use LogsActivity, SoftDeletes, TouchesContent;

    protected $table = 'services';

    protected $attributes = ['is_active' => true];

    protected $fillable = [
        'title',
        'icon',
        'summary',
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
            ->useLogName('services')
            ->logFillable()
            ->logOnlyDirty()
            ->dontSubmitEmptyLogs();
    }

    /** @return list<string> */
    public function contentTags(): array
    {
        return ['services'];
    }

    /** @return array<string, mixed> */
    public function toContent(): array
    {
        return ['id' => $this->id, 'title' => $this->title, 'icon' => $this->icon, 'summary' => $this->summary];
    }
}
