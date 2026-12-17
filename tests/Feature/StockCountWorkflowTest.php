<?php

namespace Tests\Feature;

use App\Models\InventoryBalance;
use App\Models\Product;
use App\Models\PurchaseOrder;
use App\Models\Role;
use App\Models\StockCount;
use App\Models\StockCountItem;
use App\Models\Supplier;
use App\Models\Unit;
use App\Models\User;
use App\Models\WarehouseLocation;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class StockCountWorkflowTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed();
    }

    public function test_stock_count_correction_is_applied_only_after_a_different_admin_approves_it(): void
    {
        $counter = $this->userWithRole('administrator');
        $approver = $this->userWithRole('administrator');
        $location = WarehouseLocation::query()->where('code', 'WH-001')->firstOrFail();
        $product = $this->productAt($location, 8);

        $this->actingAs($counter)->post(route('inventory.stock-management.counts.store'), [
            'location_id' => $location->id,
            'reason' => 'Monthly physical count',
        ])->assertRedirect();

        $count = StockCount::query()->with('items')->firstOrFail();
        $item = $count->items->firstOrFail();
        $this->assertSame('8.000', $item->expected_quantity);

        $this->actingAs($counter)->post(route('inventory.stock-management.counts.submit', $count), [
            'items' => [['id' => $item->id, 'counted_quantity' => '6']],
        ])->assertRedirect();

        $this->assertSame(StockCount::STATUS_PENDING_APPROVAL, $count->fresh()->status);
        $this->assertSame('8.000', $product->fresh()->stock_on_hand);
        $this->assertDatabaseMissing('inventory_movements', ['reference_type' => StockCount::class, 'reference_id' => $count->id]);

        $this->actingAs($approver)->post(route('inventory.stock-management.counts.approve', $count))->assertRedirect();

        $this->assertSame(StockCount::STATUS_APPROVED, $count->fresh()->status);
        $this->assertSame($approver->id, $count->fresh()->approved_by);
        $this->assertSame('6.000', $product->fresh()->stock_on_hand);
        $this->assertSame('6.000', InventoryBalance::query()->where('product_id', $product->id)->where('location_id', $location->id)->value('quantity'));
        $this->assertDatabaseHas('inventory_movements', [
            'reference_type' => StockCount::class,
            'reference_id' => $count->id,
            'performed_by' => $approver->id,
            'movement_type' => 'adjustment',
            'quantity' => -2,
            'previous_quantity' => 8,
            'resulting_quantity' => 6,
        ]);
    }

    public function test_count_creator_cannot_approve_and_stock_changes_in_a_count_block_approval(): void
    {
        $counter = $this->userWithRole('administrator');
        $location = WarehouseLocation::query()->where('code', 'WH-001')->firstOrFail();
        $product = $this->productAt($location, 4);
        $count = $this->submittedCount($counter, $location, $product, 3);

        $this->actingAs($counter)
            ->from(route('inventory.stock-management.index', ['tab' => 'counts', 'count_id' => $count->id]))
            ->post(route('inventory.stock-management.counts.approve', $count))
            ->assertRedirect(route('inventory.stock-management.index', ['tab' => 'counts', 'count_id' => $count->id]))
            ->assertSessionHasErrors('count');
        $this->assertSame('4.000', $product->fresh()->stock_on_hand);

        $balance = InventoryBalance::query()->where('product_id', $product->id)->where('location_id', $location->id)->firstOrFail();
        $balance->update(['quantity' => 5]);
        $product->update(['stock_on_hand' => 5]);
        $approver = $this->userWithRole('administrator');

        $this->actingAs($approver)
            ->from(route('inventory.stock-management.index', ['tab' => 'counts', 'count_id' => $count->id]))
            ->post(route('inventory.stock-management.counts.approve', $count))
            ->assertRedirect(route('inventory.stock-management.index', ['tab' => 'counts', 'count_id' => $count->id]))
            ->assertSessionHasErrors('count');

        $this->assertSame(StockCount::STATUS_PENDING_APPROVAL, $count->fresh()->status);
        $this->assertSame('5.000', $product->fresh()->stock_on_hand);
        $this->assertDatabaseMissing('inventory_movements', ['reference_type' => StockCount::class, 'reference_id' => $count->id]);
    }

    public function test_count_operations_are_permission_checked_and_stock_management_tabs_render_real_data(): void
    {
        $warehouseStaff = $this->userWithRole('warehouse_staff');
        $location = WarehouseLocation::query()->where('code', 'WH-001')->firstOrFail();
        $product = $this->productAt($location, 5);

        $this->actingAs($warehouseStaff)->get(route('inventory.stock-management.index'))
            ->assertOk()
            ->assertSee('Current stock')
            ->assertSee('Incoming stock')
            ->assertSee('Stock counts')
            ->assertSee('Available')
            ->assertSee('5 pc');
        $this->actingAs($warehouseStaff)->get(route('inventory.stock-management.counts.create'))->assertForbidden();

        $administrator = $this->userWithRole('administrator');
        $this->actingAs($administrator)->get(route('inventory.products.quick-view', $product))
            ->assertOk()
            ->assertSee('Stock by location')
            ->assertSee('Recent stock movements');
        $this->actingAs($administrator)->get(route('inventory.stock-management.index', ['tab' => 'counts']))
            ->assertOk()
            ->assertSee('No stock counts have been started.');
    }

    public function test_incoming_stock_tab_lists_only_open_order_quantities_without_increasing_stock(): void
    {
        $administrator = $this->userWithRole('administrator');
        $location = WarehouseLocation::query()->where('code', 'WH-001')->firstOrFail();
        $product = $this->productAt($location, 2);
        $supplier = Supplier::query()->create([
            'supplier_code' => 'SUP-COUNT-TEST',
            'name' => 'Inventory test supplier',
            'is_active' => true,
        ]);

        $this->actingAs($administrator)->post(route('purchasing.orders.store'), [
            'supplier_id' => $supplier->id,
            'tax_type' => 'non_vat',
            'items' => [['product_id' => $product->id, 'quantity' => '4', 'unit_cost' => '100']],
        ])->assertRedirect();
        $order = PurchaseOrder::query()->firstOrFail();

        $this->actingAs($administrator)->get(route('inventory.stock-management.index', ['tab' => 'incoming']))
            ->assertOk()
            ->assertSee($order->order_number)
            ->assertSee('Inventory test supplier')
            ->assertSee('Awaiting delivery')
            ->assertSee('Receive items');

        $this->assertSame('2.000', $product->fresh()->stock_on_hand);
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

    private function submittedCount(User $counter, WarehouseLocation $location, Product $product, float $countedQuantity): StockCount
    {
        $this->actingAs($counter)->post(route('inventory.stock-management.counts.store'), [
            'location_id' => $location->id,
            'reason' => 'Test count',
        ])->assertRedirect();
        $count = StockCount::query()->with('items')->firstOrFail();
        $item = $count->items->firstWhere('product_id', $product->id);
        $this->assertInstanceOf(StockCountItem::class, $item);

        $this->actingAs($counter)->post(route('inventory.stock-management.counts.submit', $count), [
            'items' => [['id' => $item->id, 'counted_quantity' => (string) $countedQuantity]],
        ])->assertRedirect();

        return $count->fresh();
    }
}
