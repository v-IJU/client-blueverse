<?php

namespace Tests\Feature;

use App\Core\Headless\ContentCache;
use App\Core\Headless\RevalidateFrontend;
use App\Core\Modules\ModuleManager;
use App\Core\Settings\SettingsRepository;
use App\Modules\Blog\Models\Category;
use App\Modules\Blog\Models\Post;
use App\Modules\Customers\Models\Customer;
use App\Modules\Customers\Notifications\CustomerResetPassword;
use App\Modules\Faqs\Models\Faq;
use App\Modules\Inbox\Models\ContactMessage;
use App\Modules\Inbox\Models\Subscriber;
use App\Modules\Pages\Models\Page;
use App\Modules\Services\Models\Service;
use App\Modules\Sliders\Models\Slider;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

class HeadlessContentApiTest extends TestCase
{
    private function headless(array $extra = []): void
    {
        config(['starter.headless' => $extra + [
            'frontend_url' => 'https://client.test',
            'revalidate_url' => 'https://client.test/api/revalidate',
            'revalidate_secret' => 'top-secret',
            'cache_seconds' => 300,
        ]]);
    }

    public function test_site_and_menus_need_no_token(): void
    {
        app(SettingsRepository::class)->set(['site_name' => 'Acme', 'contact_email' => 'hi@acme.test']);

        $this->getJson('/api/v1/content/site')->assertOk()
            ->assertJsonPath('data.name', 'Acme')
            ->assertJsonPath('data.contact.email', 'hi@acme.test')
            ->assertJsonStructure(['data' => ['logo', 'seo', 'languages' => ['default', 'enabled'], 'features']])
            ->assertHeader('Cache-Control');

        $this->getJson('/api/v1/content/menus')->assertOk()->assertJsonStructure(['data' => ['header', 'footer']]);
    }

    public function test_pages_show_published_only_with_resolved_blocks(): void
    {
        Service::query()->create(['title' => 'Web design', 'summary' => 'Sites', 'is_active' => true, 'sort_order' => 1]);
        Service::query()->create(['title' => 'Hidden service', 'summary' => 'x', 'is_active' => false, 'sort_order' => 2]);
        Faq::query()->create(['question' => 'Billing Q?', 'answer' => 'Yes', 'group_name' => 'Billing', 'is_active' => true]);
        Faq::query()->create(['question' => 'Other Q?', 'answer' => 'No', 'group_name' => 'Other', 'is_active' => true]);

        Page::query()->create(['title' => 'About', 'slug' => 'about', 'status' => 'published', 'meta_title' => 'About Acme', 'blocks' => [
            ['type' => 'features', 'data' => ['heading' => 'What we do']],
            ['type' => 'faq', 'data' => ['group' => 'Billing']],
            ['type' => 'stats', 'data' => ['items' => "120+|Projects\n8|Years"]],
            ['type' => 'image_text', 'data' => ['image' => '/storage/media/a.jpg']],
        ]]);
        Page::query()->create(['title' => 'Draft', 'slug' => 'draft-page', 'status' => 'draft', 'blocks' => []]);

        $response = $this->getJson('/api/v1/content/pages/about')->assertOk()
            ->assertJsonPath('data.seo.title', 'About Acme')
            ->assertJsonPath('data.path', '/about')
            ->assertJsonPath('data.blocks.0.services.0.title', 'Web design')
            ->assertJsonCount(1, 'data.blocks.0.services')
            ->assertJsonCount(1, 'data.blocks.1.faqs')
            ->assertJsonPath('data.blocks.2.items.0', ['value' => '120+', 'label' => 'Projects']);
        $this->assertStringStartsWith('http', $response->json('data.blocks.3.data.image'), 'images are absolute for another domain');

        $this->getJson('/api/v1/content/pages/draft-page')->assertNotFound();
        $this->getJson('/api/v1/content/pages')->assertOk()->assertJsonMissing(['slug' => 'draft-page']);
    }

    public function test_blog_lists_published_posts_and_filters(): void
    {
        $news = Category::query()->create(['name' => 'News']);
        $tips = Category::query()->create(['name' => 'Tips']);
        Post::query()->create(['title' => 'Live news', 'content' => '<p>Body</p>', 'category_id' => $news->id, 'status' => 'published', 'published_at' => now()->subHour()]);
        Post::query()->create(['title' => 'A tip', 'content' => 'x', 'category_id' => $tips->id, 'status' => 'published', 'published_at' => now()->subHour()]);
        Post::query()->create(['title' => 'Secret draft', 'content' => 'x', 'category_id' => $news->id, 'status' => 'draft']);

        $this->getJson('/api/v1/content/blog/posts')->assertOk()
            ->assertJsonPath('meta.total', 2)->assertJsonMissing(['title' => 'Secret draft']);
        $this->getJson('/api/v1/content/blog/posts?category=news')->assertOk()
            ->assertJsonPath('meta.total', 1)->assertJsonPath('data.0.title', 'Live news');

        $this->getJson('/api/v1/content/blog/posts/live-news')->assertOk()
            ->assertJsonPath('data.content', '<p>Body</p>')
            ->assertJsonPath('data.category.slug', 'news')
            ->assertJsonStructure(['data' => ['seo', 'related', 'reading_minutes']]);
        $this->getJson('/api/v1/content/blog/posts/secret-draft')->assertNotFound();
        $this->getJson('/api/v1/content/blog/categories')->assertOk()->assertJsonFragment(['slug' => 'news', 'posts' => 1]);
    }

    public function test_saving_content_clears_the_api_cache(): void
    {
        $slider = Slider::query()->create(['title' => 'Old title', 'is_active' => true, 'sort_order' => 1]);
        $this->getJson('/api/v1/content/sliders')->assertJsonPath('data.0.title', 'Old title');

        $before = ContentCache::version();
        $slider->update(['title' => 'New title']);
        $this->assertNotSame($before, ContentCache::version());

        $this->getJson('/api/v1/content/sliders')->assertJsonPath('data.0.title', 'New title');
    }

    public function test_frontend_is_told_which_tags_changed(): void
    {
        $this->headless();
        config(['queue.default' => 'redis']);   // a real queue: delayed, debounced job
        Queue::fake();

        Faq::query()->create(['question' => 'Q?', 'answer' => 'A', 'is_active' => true]);
        Page::query()->create(['title' => 'Home', 'slug' => 'home', 'status' => 'published', 'is_home' => true, 'blocks' => []]);

        Queue::assertPushed(RevalidateFrontend::class, 1);   // debounced: one job for both saves

        Http::fake(['client.test/*' => Http::response(['revalidated' => true])]);
        (new RevalidateFrontend)->handle();

        Http::assertSent(function ($request) {
            $tags = $request['tags'];

            return $request->url() === 'https://client.test/api/revalidate'
                && $request->hasHeader('X-Revalidate-Secret', 'top-secret')
                && in_array('faqs', $tags, true) && in_array('page:home', $tags, true)
                && in_array('home', $tags, true) && in_array('content', $tags, true);
        });
    }

    public function test_failed_revalidation_keeps_the_tags_for_the_retry(): void
    {
        $this->headless();
        Queue::fake();
        Faq::query()->create(['question' => 'Q?', 'answer' => 'A', 'is_active' => true]);

        Http::fake(['client.test/*' => Http::response('down', 500)]);
        (new RevalidateFrontend)->handle();   // no queue job: logged, not thrown

        $this->assertContains('faqs', Cache::get('content-api.pending-tags', []));
    }

    public function test_frontend_down_never_breaks_saving_in_the_admin(): void
    {
        $this->headless();
        config(['queue.default' => 'sync']);
        Http::fake(['client.test/*' => Http::response('down', 500)]);

        Faq::query()->create(['question' => 'Still saved?', 'answer' => 'Yes', 'is_active' => true]);
        $this->assertDatabaseHas('faqs', ['question' => 'Still saved?']);
    }

    public function test_contact_and_newsletter_forms_return_json(): void
    {
        $this->postJson('/api/v1/content/contact', ['name' => 'Priya', 'email' => 'priya@example.com', 'message' => 'Please call me back.'])
            ->assertCreated()->assertJsonStructure(['message']);
        $this->assertDatabaseHas('contact_messages', ['email' => 'priya@example.com']);

        $this->postJson('/api/v1/content/contact', ['name' => 'Priya', 'email' => 'bad', 'message' => 'short'])
            ->assertUnprocessable()->assertJsonValidationErrors(['email', 'message']);

        $this->postJson('/api/v1/content/contact', ['name' => 'Bot', 'email' => 'bot@spam.test', 'message' => 'Buy cheap things now', 'website' => 'x'])
            ->assertCreated();
        $this->assertSame(0, ContactMessage::query()->where('email', 'bot@spam.test')->count());

        $this->postJson('/api/v1/content/newsletter', ['email' => 'Fan@Example.com'])->assertCreated();
        $this->postJson('/api/v1/content/newsletter', ['email' => 'fan@example.com'])->assertCreated();
        $this->assertSame(1, Subscriber::query()->where('email', 'fan@example.com')->count());
    }

    public function test_cors_allows_the_frontend_origin_only(): void
    {
        config(['cors.allowed_origins' => ['https://client.test']]);

        $this->withHeaders(['Origin' => 'https://client.test'])->getJson('/api/v1/content/site')
            ->assertHeader('Access-Control-Allow-Origin', 'https://client.test');

        $other = $this->withHeaders(['Origin' => 'https://evil.test'])->getJson('/api/v1/content/site');
        $this->assertNotSame('https://evil.test', $other->headers->get('Access-Control-Allow-Origin'));
    }

    public function test_customer_emails_link_to_the_frontend(): void
    {
        $this->headless();
        $customer = Customer::query()->create(['name' => 'Ravi', 'email' => 'ravi@example.com', 'password' => 'Secret-123!']);

        $mail = (new CustomerResetPassword('tok123'))->toMail($customer);
        $this->assertStringStartsWith('https://client.test/reset-password?token=tok123', $mail->actionUrl);
    }

    public function test_headless_switch_redirects_visitors_to_the_frontend(): void
    {
        $this->headless();
        Page::query()->create(['title' => 'About', 'slug' => 'about', 'status' => 'published', 'blocks' => []]);

        $this->get('/about')->assertOk();   // switch off: built-in website as usual

        app(SettingsRepository::class)->set(['headless_redirect' => true]);
        $this->get('/about?ref=x')->assertRedirect('https://client.test/about?ref=x')->assertStatus(301);
        $this->get('/robots.txt')->assertOk()->assertSee('Disallow: /');
        $this->getJson('/api/v1/content/pages/about')->assertOk();
        $this->actingAs($this->superAdmin())->get('/about')->assertOk();   // staff can still preview
    }

    public function test_disabled_module_has_no_content_endpoint(): void
    {
        $this->getJson('/api/v1/content/faqs')->assertOk();

        // Module switched off (Admin → Modules) or not in the tenant's plan: same check as the admin pages.
        $this->app->instance(ModuleManager::class, new class(config('starter.modules_path')) extends ModuleManager
        {
            public function isEnabled(string $slug): bool
            {
                return $slug !== 'faqs' && parent::isEnabled($slug);
            }
        });

        $this->getJson('/api/v1/content/faqs')->assertNotFound();
    }

    public function test_frontend_server_key_skips_the_rate_limit(): void
    {
        $this->headless();
        for ($i = 0; $i < 125; $i++) {
            $last = $this->withHeaders(['X-Frontend-Key' => 'top-secret'])->getJson('/api/v1/content/services');
        }
        $last->assertOk();
    }
}
