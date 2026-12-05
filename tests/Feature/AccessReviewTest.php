<?php

namespace Tests\Feature;

use App\Core\Menus\MenuItem;
use App\Models\LoginEvent;
use App\Models\Role;
use App\Modules\Customers\Models\Customer;
use App\Modules\Pages\Models\Page;
use App\Notifications\NewDeviceSignIn;
use Illuminate\Support\Facades\Notification;
use Spatie\Permission\Models\Permission;
use Tests\TestCase;

/**
 * Review before the first client project: "Sign in as", the last super admin, extra permissions,
 * staff email changes, and Pages (home page, reserved URLs, menu links).
 */
class AccessReviewTest extends TestCase
{
    public function test_sign_in_as_is_not_recorded_as_the_users_own_sign_in(): void
    {
        Notification::fake();
        $me = $this->superAdmin();
        $agent = $this->userWithRole('editor');
        $agent->forceFill(['last_login_ip' => '10.0.0.9'])->save();
        LoginEvent::query()->create(['user_id' => $agent->id, 'guard' => 'web', 'email' => $agent->email, 'event' => 'login', 'device_hash' => 'their-phone', 'ip_address' => '10.0.0.9']);

        $this->actingAs($me)->post(route('admin.users.impersonate', $agent));
        $this->post(route('admin.users.impersonate.stop'))->assertRedirect(route('admin.users.index'));

        Notification::assertNotSentTo($agent, NewDeviceSignIn::class);   // no false "new device" alarm
        $this->assertSame(1, LoginEvent::query()->where('user_id', $agent->id)->where('event', 'login')->count());
        $this->assertSame('10.0.0.9', $agent->fresh()->last_login_ip);
        $this->assertAuthenticatedAs($me);
    }

    public function test_sign_in_as_works_for_a_user_who_must_change_their_password(): void
    {
        $me = $this->superAdmin();
        $newbie = $this->userWithRole('editor', ['force_password_reset' => true]);

        $this->actingAs($me)->post(route('admin.users.impersonate', $newbie));
        $this->get(route('admin.dashboard'))->assertOk();                 // not sent to "choose a new password"
        $this->post(route('admin.users.impersonate.stop'))->assertRedirect(route('admin.users.index'));
        $this->assertAuthenticatedAs($me);
    }

    public function test_no_email_change_or_api_token_while_signed_in_as_someone(): void
    {
        $agent = $this->userWithRole('editor');
        $this->actingAs($this->superAdmin())->post(route('admin.users.impersonate', $agent));

        $this->put(route('admin.profile.update'), ['first_name' => 'X', 'last_name' => 'Y', 'email' => 'attacker@example.com'])->assertForbidden();
        $this->post(route('admin.profile.tokens.store'), ['token_name' => 'backdoor', 'token_access' => 'full', 'token_expires' => 'never'])->assertForbidden();
        $this->assertSame(0, $agent->tokens()->count());
        $this->assertNotSame('attacker@example.com', $agent->fresh()->email);
    }

    public function test_changing_own_email_needs_the_current_password(): void
    {
        $user = $this->userWithRole('editor');
        $this->actingAs($user);
        $form = ['first_name' => 'Ravi', 'last_name' => 'Kumar', 'email' => 'ravi.new@example.com'];

        $this->put(route('admin.profile.update'), $form)->assertSessionHasErrors('current_password');
        $this->put(route('admin.profile.update'), $form + ['current_password' => 'wrong'])->assertSessionHasErrors('current_password');
        $this->put(route('admin.profile.update'), $form + ['current_password' => 'Secret#123'])->assertSessionHasNoErrors();
        $this->assertSame('ravi.new@example.com', $user->fresh()->email);

        // name only: no password needed
        $this->put(route('admin.profile.update'), ['first_name' => 'Ravi', 'last_name' => 'K', 'email' => 'ravi.new@example.com'])->assertSessionHasNoErrors();
    }

    public function test_extra_permissions_only_for_users_you_outrank(): void
    {
        $role = Role::query()->create(['name' => 'lead', 'guard_name' => 'web', 'display_name' => 'Lead', 'color' => '#475569']);
        $role->syncPermissions(collect(['dashboard.view', 'users.view', 'users.permissions'])->map(fn ($n) => Permission::findOrCreate($n, 'web')));
        $lead = $this->userWithRole('lead');
        $boss = $this->userWithRole('admin');      // has permissions the lead doesn't

        $this->actingAs($lead)->get(route('admin.users.permissions', $boss))->assertForbidden();
        $this->put(route('admin.users.permissions.update', $boss), ['permissions' => []])->assertForbidden();
    }

    public function test_the_last_active_super_admin_cannot_demote_or_deactivate_themselves(): void
    {
        $me = $this->superAdmin();
        $form = fn (array $o) => $o + ['first_name' => 'Main', 'last_name' => 'Admin', 'email' => $me->email, 'username' => $me->username,
            'role' => 'super-admin', 'status' => 'active', 'country' => 'India', 'email_verified' => '1'];

        $this->actingAs($me)->put(route('admin.users.update', $me), $form(['role' => 'admin']))->assertSessionHasErrors('role');
        $this->assertTrue($me->fresh()->isSuperAdmin());

        // with a second active super admin it is allowed
        $this->userWithRole('super-admin');
        $this->put(route('admin.users.update', $me), $form(['role' => 'admin']))->assertSessionHasNoErrors();
        $this->assertFalse($me->fresh()->isSuperAdmin());
    }

    public function test_customer_sign_out_during_sign_in_as_customer_ends_it(): void
    {
        $customer = Customer::factory()->create();
        $this->actingAs($this->superAdmin())->post(route('admin.customers.impersonate', $customer));
        $this->assertTrue(session()->has('customer_impersonated_by'));

        $this->post(route('customer.logout'))->assertRedirect('/');
        $this->assertFalse(session()->has('customer_impersonated_by'));
    }

    public function test_home_page_must_stay_published(): void
    {
        $home = Page::query()->create(['title' => 'Home', 'slug' => 'home', 'status' => 'published', 'is_home' => true, 'blocks' => []]);
        $this->actingAs($this->superAdmin());

        $this->put(route('admin.pages.update', $home), ['title' => 'Home', 'slug' => 'home', 'status' => 'draft', 'is_home' => '1'])->assertSessionHasErrors('status');
        $this->assertSame('published', $home->fresh()->status);

        // a draft can't become the home page either
        $this->post(route('admin.pages.store'), ['title' => 'New home', 'slug' => 'new-home', 'status' => 'draft', 'is_home' => '1'])->assertSessionHasErrors('status');
    }

    public function test_urls_used_by_other_parts_of_the_site_are_refused(): void
    {
        $this->actingAs($this->superAdmin());

        $this->post(route('admin.pages.store'), ['title' => 'Account', 'slug' => 'account', 'status' => 'published'])->assertSessionHasErrors('slug');
        $this->post(route('admin.pages.store'), ['title' => 'Blog', 'slug' => 'blog', 'status' => 'published'])->assertSessionHasErrors('slug');
        $this->post(route('admin.pages.store'), ['title' => 'Careers', 'slug' => 'careers', 'status' => 'published'])->assertSessionHasNoErrors();
    }

    public function test_renaming_a_page_url_moves_its_menu_links(): void
    {
        $page = Page::query()->create(['title' => 'About', 'slug' => 'about', 'status' => 'published', 'blocks' => []]);
        $link = MenuItem::query()->create(['location' => 'header', 'label' => 'About', 'url' => '/about', 'sort_order' => 1, 'is_active' => true]);
        $other = MenuItem::query()->create(['location' => 'footer', 'label' => 'Blog', 'url' => '/blog', 'sort_order' => 2, 'is_active' => true]);
        $this->actingAs($this->superAdmin());

        $this->put(route('admin.pages.update', $page), ['title' => 'About us', 'slug' => 'about-us', 'status' => 'published'])
            ->assertSessionHas('success', fn ($m) => str_contains($m, 'menu link(s) now point to the new URL /about-us'));
        $this->assertSame('/about-us', $link->fresh()->url);
        $this->assertSame(0, MenuItem::query()->where('url', '/about')->count());
        $this->assertSame('/blog', $other->fresh()->url);

        // deleting it warns about the link
        $this->delete(route('admin.pages.destroy', $page))->assertSessionHas('success', fn ($m) => str_contains($m, 'linked in the website menu'));
    }
}
