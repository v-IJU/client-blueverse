<?php

namespace Tests\Feature;

use App\Core\Settings\SettingsRepository;
use App\Modules\Faqs\Models\Faq;
use Database\Seeders\DemoContentSeeder;
use Illuminate\Support\Facades\Cache;
use Tests\TestCase;

/**
 * Production caches (Redis, file) store values serialized, and config/cache.php has
 * serializable_classes = false: cached PHP objects (models, Collections, stdClass) come back as
 * __PHP_Incomplete_Class. Tests normally use the array cache, which hides that. This test runs every
 * cached endpoint twice on a real file cache: the second call reads from the cache.
 */
class CacheSerializationTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        config(['cache.default' => 'file', 'cache.stores.file.path' => storage_path('framework/cache/test-serialization')]);
        Cache::store('file')->flush();
        $this->seed(DemoContentSeeder::class);
        app(SettingsRepository::class)->set(['chat_widget_enabled' => true, 'social_facebook' => 'https://facebook.com/x']);
    }

    protected function tearDown(): void
    {
        Cache::store('file')->flush();
        parent::tearDown();
    }

    public function test_cached_content_api_responses_contain_no_php_objects(): void
    {
        $urls = ['site', 'menus', 'sitemap', 'pages', 'pages/home', 'faqs', 'services', 'sliders', 'testimonials', 'blog/posts', 'blog/categories', 'chat/config', 'chat/bot'];

        foreach ($urls as $url) {
            $first = $this->getJson('/api/v1/content/'.$url);
            $second = $this->getJson('/api/v1/content/'.$url);   // from the cache
            if ($first->status() === 404) {
                continue;   // module off in this install
            }
            $second->assertOk();
            $this->assertStringNotContainsString('__PHP_Incomplete_Class', $second->getContent(), "/content/{$url} cached a PHP object");
            $this->assertSame($first->json(), $second->json(), "/content/{$url} changed after caching");
        }

        $this->getJson('/api/v1/content/site')->assertJsonPath('data.social.facebook', 'https://facebook.com/x');
        app(SettingsRepository::class)->set(['social_facebook' => null]);
        $this->assertStringContainsString('"social":{}', $this->getJson('/api/v1/content/site')->getContent());   // still an object when empty
    }

    public function test_bot_faq_search_works_from_the_cache(): void
    {
        $faq = Faq::query()->create(['question' => 'How long does a refund take?', 'answer' => 'Refunds take 5–7 days.', 'group_name' => 'Returns']);

        foreach ([1, 2] as $try) {   // 2nd: FAQ index read from the cache (crashed before the fix)
            $this->postJson('/api/v1/content/chat/bot/search', ['q' => 'how long refund take'])
                ->assertOk()->assertJsonPath('data.faq', $faq->id);
        }
    }

    public function test_admin_pages_work_with_a_serialized_cache(): void
    {
        $this->actingAs($this->superAdmin());
        foreach (['admin.dashboard', 'admin.tickets.index', 'admin.tickets.bot', 'admin.settings.edit'] as $route) {
            $this->get(route($route))->assertOk();
            $this->get(route($route))->assertOk()->assertDontSee('__PHP_Incomplete_Class');
        }
    }
}
