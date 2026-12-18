<?php

namespace Tests\Feature;

use App\Models\Product;
use App\Models\Role;
use App\Models\Unit;
use App\Models\User;
use App\Models\WarehouseLocation;
use App\Services\Inventory\StockLedger;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class InventorySimplifiedNavigationTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed();
    }

    public function test_inventory_destinations_render_for_an_authorized_user_with_empty_inventory(): void
    {
        $administrator = $this->userWithRole('administrator');

        foreach ([
            route('inventory.stock-management.index'),
            route('inventory.locations.index'),
            route('inventory.settings.index'),
            route('inventory.movements.index'),
        ] as $url) {
            $this->actingAs($administrator)->get($url)->assertOk();
        }

        $this->actingAs($administrator)->get(route('inventory.stock-management.index'))
            ->assertSee('No products match these filters.')
            ->assertSee('Current stock')
            ->assertSee('Incoming stock')
            ->assertDontSee('Stock counts');
        $this->actingAs($administrator)->get(route('inventory.movements.index'))
            ->assertSee('No stock movements match these filters.')
            ->assertSee('Before → after');
    }

    public function test_inventory_pages_keep_permission_checks_on_the_server(): void
    {
        $cashier = $this->userWithRole('hr_staff');

        $this->actingAs($cashier)->get(route('inventory.stock-management.index'))->assertForbidden();
        $this->get(route('inventory.locations.index'))->assertForbidden();
        $this->get(route('inventory.settings.index'))->assertForbidden();
        $this->get(route('inventory.stock-management.summary', 'tracked'))->assertForbidden();
    }

    public function test_stock_summary_quick_views_show_live_filtered_products_and_empty_states(): void
    {
        $administrator = $this->userWithRole('administrator');
        $location = WarehouseLocation::query()->where('code', 'WH-001')->firstOrFail();
        $unitId = Unit::query()->where('abbreviation', 'pc')->value('id');
        $lowStockProduct = Product::query()->create([
            'unit_id' => $unitId,
            'sku' => 'QUICK-LOW',
            'name' => 'Quick view low stock item',
            'purchase_price' => 10,
            'selling_price' => 20,
            'stock_on_hand' => 0,
            'reorder_level' => 5,
            'tracks_inventory' => true,
            'is_active' => true,
        ]);
        $outOfStockProduct = Product::query()->create([
            'unit_id' => $unitId,
            'sku' => 'QUICK-OUT',
            'name' => 'Quick view out of stock item',
            'purchase_price' => 10,
            'selling_price' => 20,
            'stock_on_hand' => 0,
            'reorder_level' => 5,
            'tracks_inventory' => true,
            'is_active' => true,
        ]);
        Product::query()->create([
            'unit_id' => $unitId,
            'sku' => 'QUICK-AVAILABLE',
            'name' => 'Quick view available item',
            'purchase_price' => 10,
            'selling_price' => 20,
            'stock_on_hand' => 0,
            'reorder_level' => 5,
            'tracks_inventory' => true,
            'is_active' => true,
        ]);

        DB::transaction(fn () => app(StockLedger::class)->change(
            $lowStockProduct,
            $location,
            3_000,
            'purchase_receipt',
            $administrator,
            'Quick view test receipt',
            toLocation: $location,
            previousQuantityMilliUnits: 0,
            resultingQuantityMilliUnits: 3_000,
        ));

        $this->actingAs($administrator)
            ->get(route('inventory.stock-management.summary', ['summary' => 'low', 'search' => 'QUICK-LOW']))
            ->assertOk()
            ->assertSee('Quick view low stock item')
            ->assertDontSee('Quick view out of stock item')
            ->assertSee('Adjust')
            ->assertSee('data-stock-detail', false);
        $this->get(route('inventory.stock-management.summary', 'out'))
            ->assertOk()
            ->assertSee('Quick view out of stock item')
            ->assertSee('Out of stock');
        $this->get(route('inventory.stock-management.summary', 'tracked'))
            ->assertOk()
            ->assertSee('Quick view available item');
        $this->get(route('inventory.stock-management.summary', ['summary' => 'low', 'search' => 'no-match']))
            ->assertOk()
            ->assertSee('No products match this quick view.');
    }

    public function test_stock_records_and_filtered_movement_details_use_ledger_data(): void
    {
        $administrator = $this->userWithRole('administrator');
        $location = WarehouseLocation::query()->where('code', 'WH-001')->firstOrFail();
        $product = Product::query()->create([
            'unit_id' => Unit::query()->where('abbreviation', 'pc')->value('id'),
            'sku' => 'INVENTORY-UI-TEST',
            'name' => 'Inventory UI test product',
            'purchase_price' => 100,
            'selling_price' => 150,
            'stock_on_hand' => 0,
            'reorder_level' => 5,
            'tracks_inventory' => true,
            'is_active' => true,
        ]);

        $movement = DB::transaction(fn () => app(StockLedger::class)->change(
            $product,
            $location,
            5_000,
            'purchase_receipt',
            $administrator,
            'Local test receipt',
            toLocation: $location,
            previousQuantityMilliUnits: 0,
            resultingQuantityMilliUnits: 5_000,
        ));

        $this->actingAs($administrator)->get(route('inventory.stock-management.index', ['search' => 'INVENTORY-UI-TEST']))
            ->assertOk()
            ->assertSee('Inventory UI test product')
            ->assertSee('5 pc')
            ->assertSee('Low stock')
            ->assertSee('data-stock-actions-open', false)
            ->assertSee('data-stock-actions-template', false)
            ->assertSee('data-panel-load', false);
        $this->actingAs($administrator)->get(route('inventory.locations.index', ['search' => 'WH-001']))
            ->assertOk()
            ->assertSee('5.000 pc');
        $this->actingAs($administrator)->get(route('inventory.settings.index', ['tab' => 'reorder']))
            ->assertOk()
            ->assertSee('Inventory UI test product')
            ->assertSee('5.000 pc');
        $this->actingAs($administrator)->get(route('inventory.transfers.create', [
            'product_id' => $product->id,
            'source_location_id' => $location->id,
        ]))
            ->assertOk()
            ->assertSee('data-source-location', false)
            ->assertSee('Inventory UI test product')
            ->assertSee('selected', false);
        $this->actingAs($administrator)->get(route('inventory.movements.index', ['performed_by' => $administrator->id]))
            ->assertOk()
            ->assertSee('Inventory UI test product')
            ->assertSee('0.000 → 5.000 pc')
            ->assertSee('Local test receipt')
            ->assertSee('data-panel-open="movement-details-'.$movement->id.'"', false);
    }

    private function userWithRole(string $roleName): User
    {
        $user = User::factory()->create();
        $user->roles()->attach(Role::query()->where('name', $roleName)->firstOrFail());

        return $user;
    }
}
