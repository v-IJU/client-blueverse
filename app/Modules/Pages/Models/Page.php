<?php

declare(strict_types=1);

namespace App\Modules\Pages\Models;

use App\Core\Headless\TouchesContent;
use App\Core\Localization\HasTranslations;
use App\Core\Localization\Locales;
use App\Models\User;
use App\Modules\Pages\Support\ContentBlocks;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Spatie\Activitylog\LogOptions;
use Spatie\Activitylog\Traits\LogsActivity;

/**
 * @property int $id
 * @property string $title
 * @property string $slug
 * @property string $status
 * @property bool $is_home
 * @property array<int, array{type: string, data: array<string, mixed>}>|null $blocks
 * @property string|null $locale null = main language
 * @property int|null $translation_of id of the original page
 */
class Page extends Model
{
    use HasTranslations, LogsActivity, TouchesContent;

    protected $fillable = ['title', 'slug', 'status', 'is_home', 'blocks', 'meta_title', 'meta_description', 'og_image', 'updated_by'];

    protected function casts(): array
    {
        return ['blocks' => 'array', 'is_home' => 'boolean'];
    }

    public function editor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'updated_by');
    }

    public function url(): string
    {
        $page = $this->originalRecord(); // translations share the original URL

        return $page->is_home ? url('/') : url('/'.$page->slug);
    }

    public function getActivitylogOptions(): LogOptions
    {
        return LogOptions::defaults()->useLogName('pages')->logOnly(['title', 'slug', 'status', 'is_home'])->logOnlyDirty()->dontSubmitEmptyLogs();
    }

    /** @return list<string> */
    public function contentTags(): array
    {
        $original = $this->originalRecord();

        return array_values(array_filter(['pages', 'page:'.$original->slug, $original->is_home ? 'home' : null]));
    }

    /**
     * Public shape for the Content API: SEO + blocks, with the data each block shows filled in
     * (services, testimonials, FAQs, latest posts, slides). Call on ->localized().
     *
     * @return array<string, mixed>
     */
    public function toContent(): array
    {
        $original = $this->originalRecord();

        return [
            'id' => $original->id,
            'title' => $this->title,
            'slug' => $original->slug,
            'path' => $original->is_home ? '/' : '/'.$original->slug,
            'is_home' => (bool) $original->is_home,
            'locale' => $this->locale ?? Locales::default(),
            'seo' => [
                'title' => $this->meta_title ?: $this->title,
                'description' => $this->meta_description,
                'image' => absolute_url($this->og_image ?: setting('og_image')),
            ],
            'blocks' => ContentBlocks::resolve((array) $this->blocks),
            'updated_at' => $this->updated_at?->toIso8601String(),
        ];
    }
}
