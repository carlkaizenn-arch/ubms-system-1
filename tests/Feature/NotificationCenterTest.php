<?php

namespace Tests\Feature;

use App\Models\InventoryBalance;
use App\Models\Product;
use App\Models\Role;
use App\Models\Unit;
use App\Models\User;
use App\Models\UserNotification;
use App\Models\WarehouseLocation;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class NotificationCenterTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed();
    }

    public function test_unresolved_inventory_condition_is_deduplicated_and_resolved_without_losing_read_history(): void
    {
        $administrator = $this->userWithRole('administrator');
        $product = Product::query()->create([
            'unit_id' => Unit::query()->where('abbreviation', 'pc')->value('id'),
            'sku' => 'NOTICE-OUT-01', 'name' => 'Notification test product',
            'purchase_price' => 10, 'selling_price' => 20, 'stock_on_hand' => 0,
            'reorder_level' => 5, 'tracks_inventory' => true, 'is_active' => true,
        ]);
        $balance = InventoryBalance::query()->create([
            'product_id' => $product->id,
            'location_id' => WarehouseLocation::query()->where('location_type', WarehouseLocation::TYPE_STORE)->value('id'),
            'quantity' => 0,
        ]);

        $this->actingAs($administrator)->getJson(route('notifications.index'))
            ->assertOk()->assertJsonPath('unread_count', 1)
            ->assertJsonPath('notifications.0.title', 'Out of stock');
        $this->getJson(route('notifications.index'))->assertJsonPath('unread_count', 1);
        $this->assertSame(1, UserNotification::query()->where('user_id', $administrator->id)->count());

        $notification = UserNotification::query()->where('user_id', $administrator->id)->firstOrFail();
        $this->patchJson(route('notifications.read', $notification))->assertNoContent();
        $balance->update(['quantity' => 12]);
        Cache::forget('notification-center-refreshed:'.$administrator->id);
        $this->getJson(route('notifications.index'))->assertJsonPath('unread_count', 0);
        $this->assertNotNull($notification->fresh()->resolved_at);
        $this->assertNotNull($notification->fresh()->read_at);
        $this->assertNull($notification->fresh()->active_key);
    }

    public function test_notification_data_and_read_actions_are_scoped_to_user_permissions(): void
    {
        $administrator = $this->userWithRole('administrator');
        $hrUser = $this->userWithRole('hr_staff');
        $notification = UserNotification::query()->create([
            'user_id' => $administrator->id, 'event_key' => 'finance:private', 'active_key' => 'finance:private',
            'severity' => 'warning', 'module' => 'finance', 'title' => 'Private finance item',
            'description' => 'Private balance details.',
        ]);

        $this->actingAs($hrUser)->getJson(route('notifications.index'))
            ->assertOk()->assertJsonPath('notifications', []);
        $this->patchJson(route('notifications.read', $notification))->assertNotFound();
        $this->actingAs($administrator)->postJson(route('notifications.read-all'))->assertOk();
        $this->assertNotNull($notification->fresh()->read_at);
    }

    public function test_notification_center_renders_a_page_for_normal_browser_navigation(): void
    {
        $administrator = $this->userWithRole('administrator');
        UserNotification::query()->create([
            'user_id' => $administrator->id, 'event_key' => 'sales:browser-test', 'active_key' => 'sales:browser-test',
            'severity' => 'information', 'module' => 'sales', 'title' => 'Browser notification',
            'description' => 'This notification is shown in the notification center.',
        ]);

        $this->actingAs($administrator)->get(route('notifications.index'))
            ->assertOk()
            ->assertViewIs('notifications.index')
            ->assertSee('Notification Center')
            ->assertSee('Browser notification')
            ->assertDontSee('"notifications"');
    }

    public function test_predictive_notification_links_to_the_analytics_page_instead_of_its_json_feed(): void
    {
        $administrator = $this->userWithRole('administrator');
        $product = Product::query()->create([
            'unit_id' => Unit::query()->where('abbreviation', 'pc')->value('id'),
            'sku' => 'NOTICE-FORECAST-01', 'name' => 'Forecast notification product',
            'purchase_price' => 10, 'selling_price' => 20, 'stock_on_hand' => 0,
            'reorder_level' => 5, 'tracks_inventory' => true, 'is_active' => true,
        ]);
        $generatedAt = now()->format('Y-m-d H:i:s');
        DB::table('predictions')->insert([
            'module' => 'system', 'entity_type' => 'module', 'metric' => 'generated',
            'period_start' => now()->toDateString(), 'period_end' => now()->toDateString(), 'generated_at' => $generatedAt,
        ]);
        DB::table('analytics_alerts')->insert([
            'module' => 'inventory', 'entity_type' => 'product', 'entity_id' => $product->id,
            'message' => 'A product is forecast to run out soon.', 'priority' => 80,
            'generated_at' => $generatedAt,
        ]);

        $notificationResponse = $this->actingAs($administrator)->getJson(route('notifications.index'))
            ->assertOk();

        $this->assertSame(
            route('analytics.index', ['inventory_view' => 'all', 'inventory_search' => $product->sku]).'#inventory-forecast',
            $notificationResponse->json('notifications.0.action_url'),
        );
        $this->assertSame('warning', $notificationResponse->json('notifications.0.severity'));
        $this->assertNotSame(route('analytics.alerts'), $notificationResponse->json('notifications.0.action_url'));
    }

    public function test_predictive_alert_reuses_one_notification_and_resolves_when_latest_snapshot_clears_it(): void
    {
        $administrator = $this->userWithRole('administrator');
        $oldGeneratedAt = now()->subMinute()->format('Y-m-d H:i:s');
        $latestGeneratedAt = now()->format('Y-m-d H:i:s');
        foreach ([$oldGeneratedAt, $latestGeneratedAt] as $generatedAt) {
            DB::table('predictions')->insert([
                'module' => 'system', 'entity_type' => 'module', 'metric' => 'generated',
                'period_start' => now()->toDateString(), 'period_end' => now()->toDateString(), 'generated_at' => $generatedAt,
            ]);
        }
        DB::table('analytics_alerts')->insert([
            ['module' => 'inventory', 'entity_type' => 'product', 'entity_id' => 41, 'message' => 'Old snapshot alert.', 'priority' => 80, 'generated_at' => $oldGeneratedAt],
            ['module' => 'inventory', 'entity_type' => 'product', 'entity_id' => 41, 'message' => 'Current stockout warning.', 'priority' => 80, 'generated_at' => $latestGeneratedAt],
        ]);

        $this->actingAs($administrator)->getJson(route('notifications.index'))->assertOk()
            ->assertJsonPath('unread_count', 1)->assertJsonFragment(['description' => 'Current stockout warning.']);
        $notification = UserNotification::query()->where('user_id', $administrator->id)->firstOrFail();
        $nextGeneratedAt = now()->addMinute()->format('Y-m-d H:i:s');
        DB::table('predictions')->insert([
            'module' => 'system', 'entity_type' => 'module', 'metric' => 'generated',
            'period_start' => now()->toDateString(), 'period_end' => now()->toDateString(), 'generated_at' => $nextGeneratedAt,
        ]);
        DB::table('analytics_alerts')->insert([
            'module' => 'inventory', 'entity_type' => 'product', 'entity_id' => 41,
            'message' => 'Updated stockout warning.', 'priority' => 80, 'generated_at' => $nextGeneratedAt,
        ]);
        Cache::forget('notification-center-refreshed:'.$administrator->id);

        $this->getJson(route('notifications.index'))->assertOk()->assertJsonPath('unread_count', 1)
            ->assertJsonFragment(['description' => 'Updated stockout warning.']);
        $this->assertSame(1, UserNotification::query()->where('user_id', $administrator->id)->count());
        $this->assertNull($notification->fresh()->resolved_at);

        $clearedGeneratedAt = now()->addMinutes(2)->format('Y-m-d H:i:s');
        DB::table('predictions')->insert([
            'module' => 'system', 'entity_type' => 'module', 'metric' => 'generated',
            'period_start' => now()->toDateString(), 'period_end' => now()->toDateString(), 'generated_at' => $clearedGeneratedAt,
        ]);
        Cache::forget('notification-center-refreshed:'.$administrator->id);
        $this->getJson(route('notifications.index'))->assertOk();
        $this->assertNotNull($notification->fresh()->resolved_at);
        $this->assertNull($notification->fresh()->active_key);
    }

    private function userWithRole(string $roleName): User
    {
        $user = User::factory()->create();
        $user->roles()->attach(Role::query()->where('name', $roleName)->firstOrFail());

        return $user;
    }
}
