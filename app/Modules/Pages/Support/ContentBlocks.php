<?php

declare(strict_types=1);

namespace App\Modules\Pages\Support;

use App\Modules\Blog\Models\Post;
use App\Modules\Faqs\Models\Faq;
use App\Modules\Services\Models\Service;
use App\Modules\Sliders\Models\Slider;
use App\Modules\Testimonials\Models\Testimonial;

/**
 * Page blocks for the Content API: the block's own fields, image fields made absolute, and the
 * content a block shows from elsewhere added inline, so a frontend renders a page from ONE request.
 *
 *   {"type": "features",  "data": {"heading": "…"}, "services": [{…}, {…}]}
 *   {"type": "hero",      "data": {…, "use_sliders": true}, "slides": [{…}]}
 *   {"type": "stats",     "data": {…}, "items": [{"value": "120+", "label": "Projects"}]}
 *
 * A frontend maps "type" to a component (HEADLESS.md). Adding a block type: BlockRegistry + a
 * Blade view for the classic website + (if it shows other content) a case below.
 */
class ContentBlocks
{
    /**
     * @param  array<int, mixed>  $blocks
     * @return list<array<string, mixed>>
     */
    public static function resolve(array $blocks): array
    {
        $out = [];
        foreach ($blocks as $block) {
            if (! is_array($block) || ! is_string($block['type'] ?? null)) {
                continue;
            }
            $type = $block['type'];
            $data = self::absoluteMedia($type, (array) ($block['data'] ?? []));
            $out[] = ['type' => $type, 'data' => $data] + self::extra($type, $data);
        }

        return $out;
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    private static function extra(string $type, array $data): array
    {
        return match ($type) {
            'hero' => ! empty($data['use_sliders']) && module_enabled('sliders')
                ? ['slides' => Slider::query()->where('is_active', true)->orderBy('sort_order')->get()->map->toContent()->all()]
                : [],
            'features' => module_enabled('services')
                ? ['services' => Service::query()->where('is_active', true)->orderBy('sort_order')->get()->map->toContent()->all()]
                : ['services' => []],
            'testimonials' => module_enabled('testimonials')
                ? ['testimonials' => Testimonial::query()->where('is_active', true)->latest()->get()->map->toContent()->all()]
                : ['testimonials' => []],
            'faq' => module_enabled('faqs')
                ? ['faqs' => Faq::query()->where('is_active', true)
                    ->when($data['group'] ?? null, fn ($q, $group) => $q->where('group_name', $group))
                    ->orderBy('sort_order')->get()->map->toContent()->all()]
                : ['faqs' => []],
            'latest_posts' => module_enabled('blog')
                ? ['posts' => Post::query()->published()->with(['category', 'author', 'translations'])->latest('published_at')
                    ->limit(max(1, min(24, (int) ($data['count'] ?? 3))))->get()
                    ->map(fn (Post $p) => $p->localized()->toContent())->all()]
                : ['posts' => []],
            'stats' => ['items' => collect(self::lines((string) ($data['items'] ?? '')))
                ->map(fn ($line) => array_combine(['value', 'label'], array_pad(array_map('trim', explode('|', $line, 2)), 2, '')))
                ->all()],
            'gallery' => ['images' => collect(self::lines((string) ($data['images'] ?? '')))->map(fn ($u) => absolute_url($u))->all()],
            'contact_form' => ['form' => ['endpoint' => '/api/v1/content/contact', 'method' => 'POST']],
            default => [],
        };
    }

    /**
     * Image fields ("media" in BlockRegistry) as full URLs: the frontend is on another domain.
     *
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    private static function absoluteMedia(string $type, array $data): array
    {
        foreach ((BlockRegistry::get($type)['fields'] ?? []) as $field => $definition) {
            if (($definition['type'] ?? null) === 'media' && is_string($data[$field] ?? null)) {
                $data[$field] = absolute_url($data[$field]);
            }
        }

        return $data;
    }

    /** @return list<string> */
    private static function lines(string $text): array
    {
        $lines = array_map('trim', preg_split('/\r\n|\r|\n/', $text) ?: []);

        return array_values(array_filter($lines, fn (string $line) => $line !== ''));
    }
}
