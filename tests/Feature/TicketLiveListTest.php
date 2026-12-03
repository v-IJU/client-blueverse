<?php

namespace Tests\Feature;

use App\Core\Settings\SettingsRepository;
use App\Models\User;
use App\Modules\Tickets\Events\TicketUpdated;
use App\Modules\Tickets\Models\Ticket;
use App\Notifications\AdminAlert;
use Illuminate\Support\Facades\Broadcast;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/** Who is notified about new tickets, and the live ticket list / sidebar badge. */
class TicketLiveListTest extends TestCase
{
    private function agent(string $name, array $permissions): User
    {
        $role = Role::findOrCreate($name.'-role', 'web');
        $role->givePermissionTo(['dashboard.view', ...$permissions]);
        $user = User::factory()->create(['name' => $name, 'status' => 'active']);
        $user->assignRole($role);

        return $user;
    }

    private function newChat(): void
    {
        $this->postJson('/api/v1/content/chat/start', ['name' => 'Priya', 'email' => 'priya@example.com', 'message' => 'Hi'])->assertCreated();
    }

    public function test_new_ticket_notifications_follow_the_setting(): void
    {
        Queue::fake();
        $boss = $this->superAdmin();
        $agent = $this->agent('Asha', ['tickets.view', 'tickets.reply']);
        $other = $this->agent('Ravi', ['tickets.view', 'tickets.reply']);
        $lead = $this->agent('Lead', ['tickets.view', 'tickets.reply', 'tickets.manage']);
        app(SettingsRepository::class)->set(['chat_widget_enabled' => true, 'chat_widget_assign_to' => (string) $agent->id]);

        // Default: assignee + supervisors (tickets.manage, super admins), not the other agents
        Notification::fake();
        $this->newChat();
        Notification::assertSentTo($agent, AdminAlert::class, fn ($n) => str_contains($n->message, 'assigned to you'));
        Notification::assertSentTo($boss, AdminAlert::class, fn ($n) => str_contains($n->message, '(assigned to Asha)'));
        Notification::assertSentTo($lead, AdminAlert::class);
        Notification::assertNotSentTo($other, AdminAlert::class);

        // Only the assignee
        app(SettingsRepository::class)->set(['ticket_notify_new' => 'assignee']);
        Notification::fake();
        $this->travel(1)->minutes();
        $this->newChat();
        Notification::assertSentTo($agent, AdminAlert::class);
        Notification::assertNotSentTo($boss, AdminAlert::class);

        // Everyone who can see tickets, the assignee only once
        app(SettingsRepository::class)->set(['ticket_notify_new' => 'everyone']);
        Notification::fake();
        $this->travel(1)->minutes();
        $this->newChat();
        Notification::assertSentToTimes($agent, AdminAlert::class, 1);
        Notification::assertSentTo([$boss, $lead, $other], AdminAlert::class);

        // Supervisor assigned: told once, not twice
        app(SettingsRepository::class)->set(['ticket_notify_new' => 'assignee_managers', 'chat_widget_assign_to' => (string) $lead->id]);
        Notification::fake();
        $this->travel(1)->minutes();
        $this->newChat();
        Notification::assertSentToTimes($lead, AdminAlert::class, 1);

        // Unassigned: everyone with tickets.view
        app(SettingsRepository::class)->set(['chat_widget_assign_to' => null]);
        Notification::fake();
        $this->travel(1)->minutes();
        $this->newChat();
        Notification::assertSentTo([$boss, $agent, $other, $lead], AdminAlert::class);

        // The setting is on Settings › Tickets
        $this->actingAs($boss)->get(route('admin.settings.edit', ['tab' => 'tickets']))->assertOk()->assertSee('Who gets a bell notification for a new ticket');
    }

    public function test_ticket_list_and_badge_refresh_live(): void
    {
        Queue::fake();
        Notification::fake();
        $this->actingAs($this->superAdmin());
        app(SettingsRepository::class)->set(['chat_widget_enabled' => true]);

        $this->get(route('admin.tickets.index'))->assertOk()->assertSee('data-live-list', false)->assertSee('data-tickets-badge', false);
        $this->getJson(route('admin.tickets.unread'))->assertJsonPath('count', 0);

        $first = $this->getJson(route('admin.tickets.list', ['tab' => 'open']))->assertOk()->json();
        $this->getJson(route('admin.tickets.list', ['tab' => 'open', 'key' => $first['key']]))->assertExactJson(['key' => $first['key']]);   // unchanged: no HTML

        $this->newChat();
        $next = $this->getJson(route('admin.tickets.list', ['tab' => 'open', 'key' => $first['key']]))->json();
        $this->assertStringContainsString('Priya', $next['list']);
        $this->assertStringContainsString('NEW', $next['list']);
        $this->getJson(route('admin.tickets.unread'))->assertJsonPath('count', 1);

        // Page links point at the list page, not the JSON endpoint
        for ($i = 0; $i < 26; $i++) {
            Ticket::query()->create(['subject' => "T{$i}", 'requester_email' => "c{$i}@example.com", 'status' => 'open', 'channel' => 'email', 'last_activity_at' => now()]);
        }
        $html = $this->getJson(route('admin.tickets.list', ['tab' => 'open', 'selected' => 1]))->json('list');
        $this->assertStringContainsString(route('admin.tickets.index').'?tab=open&amp;page=2', $html);
        $this->assertStringNotContainsString('live/list', $html);
    }

    public function test_list_channel_gets_every_change_and_needs_permission(): void
    {
        $channels = Broadcast::driver()->getChannels();   // routes/channels.php, registered at boot
        config(['broadcasting.default' => 'reverb', 'broadcasting.connections.reverb.key' => 'k1']);
        Event::fake([TicketUpdated::class]);
        Ticket::query()->create(['subject' => 'Manual', 'requester_email' => 'a@example.com', 'status' => 'open', 'channel' => 'email', 'last_activity_at' => now()]);
        Event::assertDispatched(TicketUpdated::class, fn (TicketUpdated $e) => $e->what === 'created'
            && array_map(fn ($c) => $c->name, $e->broadcastOn()) === ['private-tickets.1', 'private-tickets']);

        $this->assertTrue($channels->has('tickets'));
        $check = $channels->get('tickets');
        $this->assertTrue($check($this->superAdmin()));
        $this->assertFalse($check($this->agent('Nope', [])));
    }
}
