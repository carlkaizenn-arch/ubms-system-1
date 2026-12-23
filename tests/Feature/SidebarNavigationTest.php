<?php

namespace Tests\Feature;

use App\Models\Permission;
use App\Models\Role;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class SidebarNavigationTest extends TestCase
{
    use RefreshDatabase;

    public static function sidebarSections(): array
    {
        return [
            ['administrator', ['overview', 'sales', 'inventory', 'hr', 'finance', 'analytics', 'administration']],
            ['cashier', ['overview', 'sales']],
            ['warehouse_staff', ['overview', 'inventory']],
            ['procurement_officer', ['inventory']],
            ['hr_staff', ['hr']],
            ['finance_staff', ['hr', 'finance', 'analytics']],
            ['manager', ['overview', 'analytics']],
        ];
    }

    #[DataProvider('sidebarSections')]
    public function test_sidebar_renders_only_the_sections_permitted_for_the_role(string $role, array $sections): void
    {
        $this->seed();
        $this->actingAs($this->userWithRole($role));

        $response = $this->get(route('dashboard'))->assertOk();
        preg_match_all('/data-sidebar-section="([^"]+)"/', $response->getContent(), $rendered);
        $this->assertSame($sections, $rendered[1]);
    }

    public function test_receiving_activates_inventory_and_warehouse_staff_cannot_create_purchase_orders(): void
    {
        $this->seed();
        $user = $this->userWithRole('warehouse_staff');
        $this->actingAs($user)->get(route('purchasing.orders.index', ['status' => 'awaiting_delivery']))
            ->assertOk()->assertSee('data-sidebar-group="inventory"', false)
            ->assertSee('Stock Management')->assertSee('Stock Movement History')
            ->assertSee('Stock Locations')->assertSee('Warehouses')->assertSee('Inventory Settings')->assertDontSee('Stock-in / Receiving')
            ->assertDontSee('Purchase requests');
        $this->get(route('purchasing.orders.create'))->assertForbidden();
        $this->assertTrue($user->hasPermission('purchasing.receive'));
        $this->assertMatchesRegularExpression('/data-sidebar-group="purchasing"\s+data-sidebar-active\s+open/', $this->get(route('purchasing.orders.index', ['status' => 'awaiting_delivery']))->getContent());
    }

    public function test_sidebar_exposes_accessible_desktop_and_mobile_toggle_controls(): void
    {
        $this->seed();
        $response = $this->actingAs($this->userWithRole('administrator'))->get(route('dashboard'))->assertOk();

        $response->assertSee('aria-controls="sidebar"', false)
            ->assertSee('data-sidebar-close', false)
            ->assertSee('title="Dashboard"', false)
            ->assertSee('title="Inventory"', false);
    }

    public function test_analytics_sidebar_keeps_only_the_two_existing_links(): void
    {
        $this->assertSame(['Sales Report', 'Predictive Analytics'], collect(config('sidebar.analytics.items'))->pluck('label')->all());
    }

    public function test_admin_routes_require_the_admin_role_even_with_individual_permissions(): void
    {
        $this->seed();
        $role = Role::query()->create(['name' => 'delegated', 'label' => 'Delegated']);
        $role->permissions()->attach(Permission::query()->whereIn('name', ['dashboard.view', 'users.manage', 'settings.manage'])->pluck('id'));
        $user = User::factory()->create();
        $user->roles()->attach($role);

        $this->actingAs($user)->get(route('admin.users.index'))->assertForbidden();
        $this->get(route('admin.settings.index'))->assertForbidden();
    }

    private function userWithRole(string $role): User
    {
        $user = User::factory()->create();
        $user->roles()->attach(Role::query()->where('name', $role)->sole());

        return $user;
    }
}
