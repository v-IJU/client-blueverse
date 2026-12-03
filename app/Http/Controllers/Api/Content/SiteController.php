<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Content;

use App\Core\Headless\ContentCache;
use App\Core\Localization\Locales;
use App\Core\Menus\MenuService;
use App\Http\Controllers\Controller;
use App\Modules\Blog\Models\Category;
use App\Modules\Blog\Models\Post;
use App\Modules\Pages\Models\Page;
use App\Modules\Tickets\Support\ChatWidget;
use Dedoc\Scramble\Attributes\Group;
use Illuminate\Http\JsonResponse;

/**
 * Website-wide data for a separate frontend: settings, menus, sitemap. No token needed.
 */
#[Group('Content · Site', 'Public website content for a separate frontend (Next.js…). No token. See HEADLESS.md.', weight: 30)]
class SiteController extends Controller
{
    /**
     * Site settings
     *
     * Name, logo, colours, contact details, social links, SEO defaults, languages, and which features
     * are switched on. Load it once in the frontend's layout.
     *
     * @unauthenticated
     */
    public function site(): JsonResponse
    {
        // Cache plain arrays only (the cache doesn't rebuild PHP objects, config/cache.php → serializable_classes).
        $data = ContentCache::remember('site', fn () => [
            'name' => setting('site_name', config('app.name')),
            'tagline' => setting('site_tagline'),
            'logo' => absolute_url(setting('logo')),
            'favicon' => absolute_url(setting('favicon')),
            'brand_color' => setting('brand_color', '#2563eb'),
            'footer_text' => setting('footer_text'),
            'contact' => [
                'email' => setting('contact_email'),
                'phone' => setting('contact_phone'),
                'whatsapp' => setting('whatsapp_number'),
                'hours' => setting('business_hours'),
                'address' => setting('contact_address'),
                'map_embed_url' => setting('map_embed_url'),
            ],
            'social' => array_filter([
                'facebook' => setting('social_facebook'),
                'instagram' => setting('social_instagram'),
                'linkedin' => setting('social_linkedin'),
                'x' => setting('social_x'),
                'youtube' => setting('social_youtube'),
            ]),
            'seo' => [
                'title' => setting('meta_title') ?: setting('site_name', config('app.name')),
                'description' => setting('meta_description'),
                'image' => absolute_url(setting('og_image')),
                'allow_indexing' => (bool) setting('allow_indexing', true),
                'google_analytics_id' => setting('google_analytics_id'),
            ],
            'languages' => [
                'default' => Locales::default(),
                'enabled' => array_map(fn ($code) => ['code' => $code, 'name' => Locales::name($code), 'native' => Locales::name($code, true), 'dir' => Locales::dir($code)], Locales::enabled()),
            ],
            'features' => [
                'blog' => module_enabled('blog'),
                'newsletter' => module_enabled('inbox'),
                'contact_form' => module_enabled('inbox'),
                // Website chat bubble: load {LaunchKit}/chat-widget.js when true (HEADLESS.md).
                'chat_widget' => class_exists(ChatWidget::class) && ChatWidget::enabled(),
                'customer_accounts' => module_enabled('customers') && (bool) setting('customer_accounts', true),
                'customer_registration' => module_enabled('customers') && (bool) setting('customer_accounts', true) && (bool) setting('customer_registration', true),
            ],
        ]);
        // Object even when empty ({} not []), so frontends can always treat it as a map. Cast after
        // the cache, never inside it.
        $data['social'] = (object) ($data['social'] ?? []);

        return response()->json(['data' => $data]);
    }

    /**
     * Menus
     *
     * Header and footer menus from Admin → Menus. Links to this site come as paths ("/about"),
     * so the frontend uses them as its own routes; external links stay full URLs.
     *
     * @unauthenticated
     */
    public function menus(MenuService $menus): JsonResponse
    {
        return response()->json(['data' => ContentCache::remember('menus', fn () => [
            'header' => $this->paths($menus->website('header')),
            'footer' => $this->paths($menus->website('footer')),
        ])]);
    }

    /**
     * Sitemap
     *
     * Every public path with its last change, for the frontend's sitemap.xml.
     *
     * @unauthenticated
     */
    public function sitemap(): JsonResponse
    {
        return response()->json(['data' => ContentCache::remember('sitemap', function () {
            $items = module_enabled('pages') ? Page::query()->originals()->where('status', 'published')->get()
                ->map(fn (Page $p) => ['path' => $p->is_home ? '/' : '/'.$p->slug, 'updated_at' => $p->updated_at?->toIso8601String(), 'priority' => $p->is_home ? 1.0 : 0.8])->all() : [];

            if (module_enabled('blog')) {
                $items[] = ['path' => '/blog', 'updated_at' => now()->toIso8601String(), 'priority' => 0.7];
                foreach (Post::query()->published()->latest('published_at')->get(['id', 'slug', 'updated_at']) as $post) {
                    $items[] = ['path' => '/blog/'.$post->slug, 'updated_at' => $post->updated_at?->toIso8601String(), 'priority' => 0.6];
                }
                foreach (Category::query()->where('is_active', true)->get(['slug', 'updated_at']) as $category) {
                    $items[] = ['path' => '/blog/category/'.$category->slug, 'updated_at' => $category->updated_at?->toIso8601String(), 'priority' => 0.5];
                }
            }

            return $items;
        })]);
    }

    /**
     * Links to this domain → paths; external links unchanged.
     *
     * @param  array<int, array<string, mixed>>  $items
     * @return list<array<string, mixed>>
     */
    private function paths(array $items): array
    {
        $host = request()->getHost();

        return array_values(array_map(function (array $item) use ($host) {
            $url = (string) $item['url'];
            $parts = parse_url($url);
            $internal = isset($parts['host']) && $parts['host'] === $host;
            $path = $internal ? (($parts['path'] ?? '/').(isset($parts['query']) ? '?'.$parts['query'] : '').(isset($parts['fragment']) ? '#'.$parts['fragment'] : '')) : $url;

            return [
                'label' => $item['label'],
                'url' => $path,
                'external' => ! $internal && preg_match('#^https?://#i', $url) === 1,
                'new_tab' => (bool) $item['new_tab'],
                'children' => $this->paths((array) ($item['children'] ?? [])),
            ];
        }, $items));
    }
}
