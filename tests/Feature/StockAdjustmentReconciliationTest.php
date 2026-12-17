<?php

namespace Tests\Feature;

use App\Models\ActivityLog;
use App\Models\InventoryBalance;
use App\Models\InventoryMovement;
use App\Models\Product;
use App\Models\Role;
use App\Models\Unit;
use App\Models\User;
use App\Models\WarehouseLocation;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class StockAdjustmentReconciliationTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed();
    }

    public function test_admin_can_reconcile_physical_quantity_and_records_the_full_valuation_movement(): void
    {
        $admin = $this->userWithRole('administrator');
        $location = WarehouseLocation::query()->where('code', 'WH-001')->firstOrFail();
        $product = $this->productAt($location, 8);

        $this->actingAs($admin)->get(route('inventory.adjustments.create', [
            'product_id' => $product->id,
            'location_id' => $location->id,
        ]))->assertOk()
            ->assertSee('Actual physical quantity')
            ->assertSee('data-stock-adjustment', false)
            ->assertDontSee('Adjustment type');

        $this->getJson(route('inventory.adjustments.current-stock', [
            'product_id' => $product->id,
            'location_id' => $location->id,
        ]))->assertOk()->assertJson(['quantity' => 8, 'unit' => 'pc']);

        $this->actingAs($admin)->post(route('inventory.adjustments.store'), [
            'product_id' => $product->id,
            'location_id' => $location->id,
            'physical_quantity' => '6',
            'reason' => 'physical_count',
            'notes' => 'Closing shelf count',
        ])->assertRedirect(route('inventory.adjustments.index'));

        $this->assertSame('6.000', $product->fresh()->stock_on_hand);
        $this->assertSame('6.000', InventoryBalance::query()->where('product_id', $product->id)->where('location_id', $location->id)->value('quantity'));
        $this->assertDatabaseHas('inventory_movements', [
            'product_id' => $product->id,
            'from_location_id' => $location->id,
            'to_location_id' => null,
            'movement_type' => 'adjustment',
            'previous_quantity' => 8,
            'quantity' => -2,
            'resulting_quantity' => 6,
            'unit_cost' => 100,
            'performed_by' => $admin->id,
            'notes' => 'Physical count: Closing shelf count',
        ]);
        $this->assertDatabaseHas('activity_logs', [
            'action' => 'inventory.stock_adjusted',
            'subject_id' => $product->id,
        ]);
        $this->assertDatabaseCount('inventory_movements', 1);
        $this->assertDatabaseCount('activity_logs', 1);
    }

    public function test_duplicate_physical_submission_is_a_no_op_and_invalid_quantities_are_rejected(): void
    {
        $admin = $this->userWithRole('administrator');
        $location = WarehouseLocation::query()->where('code', 'WH-001')->firstOrFail();
        $product = $this->productAt($location, 4);
        $payload = [
            'product_id' => $product->id,
            'location_id' => $location->id,
            'physical_quantity' => '3',
            'reason' => 'damaged',
        ];

        $this->actingAs($admin)->post(route('inventory.adjustments.store'), $payload)->assertRedirect();
        $this->actingAs($admin)->post(route('inventory.adjustments.store'), $payload)
            ->assertRedirect()->assertSessionHas('status', 'No adjustment was needed because the physical quantity matches current stock.');
        $this->assertSame('3.000', $product->fresh()->stock_on_hand);
        $this->assertSame(1, InventoryMovement::query()->where('movement_type', 'adjustment')->count());
        $this->assertSame(1, ActivityLog::query()->where('action', 'inventory.stock_adjusted')->count());

        $this->actingAs($admin)->from(route('inventory.adjustments.create'))->post(route('inventory.adjustments.store'), [
            ...$payload,
            'physical_quantity' => '-1',
        ])->assertRedirect(route('inventory.adjustments.create'))->assertSessionHasErrors('physical_quantity');
        $this->assertSame('3.000', $product->fresh()->stock_on_hand);
        $this->assertSame(1, InventoryMovement::query()->where('movement_type', 'adjustment')->count());
    }

    public function test_only_users_with_inventory_adjust_permission_can_reconcile_stock(): void
    {
        $warehouseStaff = $this->userWithRole('warehouse_staff');
        $location = WarehouseLocation::query()->where('code', 'WH-001')->firstOrFail();
        $product = $this->productAt($location, 5);

        $this->actingAs($warehouseStaff)->get(route('inventory.adjustments.create'))->assertForbidden();
        $this->actingAs($warehouseStaff)->get(route('inventory.adjustments.current-stock', [
            'product_id' => $product->id,
            'location_id' => $location->id,
        ]))->assertForbidden();
        $this->actingAs($warehouseStaff)->post(route('inventory.adjustments.store'), [
            'product_id' => $product->id,
            'location_id' => $location->id,
            'physical_quantity' => '2',
            'reason' => 'physical_count',
        ])->assertForbidden();
        $this->assertSame('5.000', $product->fresh()->stock_on_hand);
    }

    public function test_stock_management_has_only_current_and_incoming_tabs_and_no_count_approval_routes(): void
    {
        $admin = $this->userWithRole('administrator');

        $this->actingAs($admin)->get(route('inventory.stock-management.index'))
            ->assertOk()->assertSee('Current stock')->assertSee('Incoming stock')
            ->assertSee('Adjust stock')->assertSee('Transfer stock')
            ->assertDontSee('Stock counts')->assertDontSee('Start count');
        $this->actingAs($admin)->get(route('inventory.stock-management.index', ['tab' => 'counts']))->assertSessionHasErrors('tab');
        $this->actingAs($admin)->get('/inventory/stock-management/counts/create')->assertNotFound();
    }

    private function userWithRole(string $roleName): User
    {
        $user = User::factory()->create();
        $user->roles()->attach(Role::query()->where('name', $roleName)->firstOrFail());

        return $user;
    }

    private function productAt(WarehouseLocation $location, float $quantity): Product
    {
        $product = Product::query()->create([
            'unit_id' => Unit::query()->where('abbreviation', 'pc')->value('id'),
            'sku' => 'COUNT-PRODUCT',
            'name' => 'Counted product',
            'purchase_price' => 100,
            'selling_price' => 150,
            'stock_on_hand' => $quantity,
            'reorder_level' => 2,
            'tracks_inventory' => true,
            'is_active' => true,
        ]);
        InventoryBalance::query()->create([
            'location_id' => $location->id,
            'product_id' => $product->id,
            'quantity' => $quantity,
        ]);

        return $product;
    }
}
