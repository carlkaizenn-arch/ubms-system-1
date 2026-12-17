<?php

namespace Tests\Feature;

use App\Models\Category;
use App\Models\Customer;
use App\Models\InventoryBalance;
use App\Models\InventoryMovement;
use App\Models\Product;
use App\Models\Role;
use App\Models\ServiceJob;
use App\Models\ServicePartUsed;
use App\Models\StockTransfer;
use App\Models\Unit;
use App\Models\User;
use App\Models\WarehouseLocation;
use App\Services\Inventory\StockLedger;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\TestCase;

class InventoryWarehouseManagementTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed();
    }

    public function test_multi_stage_transfers_preserve_stock_and_are_idempotent(): void
    {
        $administrator = $this->userWithRole('administrator');
        $product = $this->product();
        $warehouses = WarehouseLocation::query()
            ->where('location_type', WarehouseLocation::TYPE_WAREHOUSE)
            ->orderBy('code')
            ->get();
        $store = WarehouseLocation::query()->where('location_type', WarehouseLocation::TYPE_STORE)->firstOrFail();
        $this->receiveStock($product, $warehouses[0], 100, $administrator);

        foreach ([
            [$warehouses[0], $warehouses[1], 30],
            [$warehouses[1], $warehouses[2], 20],
            [$warehouses[2], $store, 10],
        ] as $index => [$source, $destination, $quantity]) {
            $payload = $this->transferPayload($product, $source, $destination, $quantity);
            $this->actingAs($administrator)
                ->post(route('inventory.transfers.store'), $payload)
                ->assertRedirect();
            $this->actingAs($administrator)
                ->post(route('inventory.transfers.store'), $payload)
                ->assertRedirect();

            $this->assertSame(1, StockTransfer::query()
                ->where('idempotency_key', $payload['idempotency_key'])
                ->count());
            $transfer = StockTransfer::query()
                ->where('idempotency_key', $payload['idempotency_key'])
                ->firstOrFail();
            $this->actingAs($administrator)->post(route('inventory.transfers.approve', $transfer))->assertRedirect();
            $this->actingAs($administrator)->post(route('inventory.transfers.dispatch', $transfer))->assertRedirect();
            $this->actingAs($administrator)->post(route('inventory.transfers.receive', $transfer))->assertRedirect();
            $this->actingAs($administrator)->post(route('inventory.transfers.complete', $transfer))->assertRedirect();
            $this->assertSame('completed', $transfer->fresh()->status);
        }

        $this->assertSame('70.000', $this->balance($product, $warehouses[0]));
        $this->assertSame('10.000', $this->balance($product, $warehouses[1]));
        $this->assertSame('10.000', $this->balance($product, $warehouses[2]));
        $this->assertSame('10.000', $this->balance($product, $store));
        $this->assertSame('100.000', $product->fresh()->stock_on_hand);
        $this->assertDatabaseCount('stock_transfers', 3);
    }

    public function test_multi_product_dispatch_rolls_back_when_any_item_has_insufficient_stock(): void
    {
        $administrator = $this->userWithRole('administrator');
        $source = WarehouseLocation::query()->where('code', 'WH-001')->firstOrFail();
        $destination = WarehouseLocation::query()->where('code', 'WH-002')->firstOrFail();
        $firstProduct = $this->product('MULTI-001');
        $secondProduct = $this->product('MULTI-002');
        $this->receiveStock($firstProduct, $source, 3, $administrator);
        $this->receiveStock($secondProduct, $source, 5, $administrator);

        $payload = $this->transferPayload($firstProduct, $source, $destination, 1);
        $payload['items'][] = [
            'product_id' => $secondProduct->id,
            'quantity' => '6',
        ];
        $this->actingAs($administrator)->post(route('inventory.transfers.store'), $payload)->assertRedirect();
        $transfer = StockTransfer::query()->firstOrFail();
        $this->actingAs($administrator)->post(route('inventory.transfers.approve', $transfer))->assertRedirect();
        $this->actingAs($administrator)
            ->from(route('inventory.transfers.show', $transfer))
            ->post(route('inventory.transfers.dispatch', $transfer))
            ->assertRedirect(route('inventory.transfers.show', $transfer))
            ->assertSessionHasErrors('items');

        $this->assertSame('3.000', $this->balance($firstProduct, $source));
        $this->assertSame('5.000', $this->balance($secondProduct, $source));
        $this->assertSame('0.000', $this->balance($firstProduct, $destination));
        $this->assertSame('approved', $transfer->fresh()->status);
    }

    public function test_transfer_cannot_dispatch_service_reserved_stock(): void
    {
        $administrator = $this->userWithRole('administrator');
        $source = WarehouseLocation::query()->where('code', 'WH-001')->firstOrFail();
        $destination = WarehouseLocation::query()->where('code', 'WH-002')->firstOrFail();
        $product = $this->product('RESERVED-TRANSFER-001');
        $this->receiveStock($product, $source, 5, $administrator);
        $customer = Customer::query()->create([
            'customer_number' => 'CUS-RESERVED-TRANSFER',
            'name' => 'Transfer Reservation Customer',
        ]);
        $job = ServiceJob::query()->create([
            'job_number' => 'JOB-RESERVED-TRANSFER',
            'customer_id' => $customer->id,
            'device_type' => 'Laptop',
            'reported_problem' => 'Needs a replacement part.',
            'service_price' => 100,
            'status' => 'in_progress',
            'payment_status' => 'unpaid',
        ]);
        ServicePartUsed::query()->create([
            'service_job_id' => $job->id,
            'product_id' => $product->id,
            'warehouse_location_id' => $source->id,
            'recorded_by' => $administrator->id,
            'quantity' => 4,
            'unit_cost' => 100,
            'usage_type' => 'repair_part',
            'notes' => 'Reserved for repair.',
        ]);
        $transfer = $this->createTransfer($administrator, $product, $source, $destination, 2);
        $this->actingAs($administrator)->post(route('inventory.transfers.approve', $transfer))->assertRedirect();

        $this->actingAs($administrator)
            ->from(route('inventory.transfers.show', $transfer))
            ->post(route('inventory.transfers.dispatch', $transfer))
            ->assertRedirect(route('inventory.transfers.show', $transfer))
            ->assertSessionHasErrors('items');

        $this->assertSame('5.000', $this->balance($product, $source));
        $this->assertSame('0.000', $this->balance($product, $destination));
        $this->assertSame('approved', $transfer->fresh()->status);
    }

    public function test_transfer_rejects_same_location_and_nonpositive_quantity(): void
    {
        $administrator = $this->userWithRole('administrator');
        $source = WarehouseLocation::query()->where('code', 'WH-001')->firstOrFail();
        $product = $this->product();
        $payload = $this->transferPayload($product, $source, $source, 1);

        $this->actingAs($administrator)
            ->from(route('inventory.transfers.create'))
            ->post(route('inventory.transfers.store'), $payload)
            ->assertRedirect(route('inventory.transfers.create'))
            ->assertSessionHasErrors('destination_location_id');

        $payload['destination_location_id'] = WarehouseLocation::query()->where('code', 'WH-002')->value('id');
        $payload['items'][0]['quantity'] = '0';
        $payload['idempotency_key'] = (string) Str::uuid();
        $this->actingAs($administrator)
            ->from(route('inventory.transfers.create'))
            ->post(route('inventory.transfers.store'), $payload)
            ->assertRedirect(route('inventory.transfers.create'))
            ->assertSessionHasErrors('items.0.quantity');

        $payload['items'][0]['quantity'] = '1.5';
        $payload['idempotency_key'] = (string) Str::uuid();
        $this->actingAs($administrator)
            ->from(route('inventory.transfers.create'))
            ->post(route('inventory.transfers.store'), $payload)
            ->assertRedirect(route('inventory.transfers.create'))
            ->assertSessionHasErrors([
                'items.0.quantity' => 'Quantities for this unit must be whole numbers.',
            ]);

        $this->assertDatabaseCount('stock_transfers', 0);
    }

    public function test_meter_transfers_accept_fractional_quantities(): void
    {
        $administrator = $this->userWithRole('administrator');
        $source = WarehouseLocation::query()->where('code', 'WH-001')->firstOrFail();
        $destination = WarehouseLocation::query()->where('code', 'WH-002')->firstOrFail();
        $product = $this->product('METER-001', 'm');
        $this->receiveStock($product, $source, 5.750, $administrator);

        $transfer = $this->createTransfer($administrator, $product, $source, $destination, 1.250);
        $this->actingAs($administrator)->post(route('inventory.transfers.approve', $transfer))->assertRedirect();
        $this->actingAs($administrator)->post(route('inventory.transfers.dispatch', $transfer))->assertRedirect();
        $this->actingAs($administrator)->post(route('inventory.transfers.receive', $transfer))->assertRedirect();

        $this->assertSame('4.500', $this->balance($product, $source));
        $this->assertSame('1.250', $this->balance($product, $destination));
        $this->assertSame('5.750', $product->fresh()->stock_on_hand);
    }

    public function test_users_without_inventory_management_cannot_approve_or_create_transfers(): void
    {
        $administrator = $this->userWithRole('administrator');
        $cashier = $this->userWithRole('cashier');
        $source = WarehouseLocation::query()->where('code', 'WH-001')->firstOrFail();
        $destination = WarehouseLocation::query()->where('code', 'WH-002')->firstOrFail();
        $product = $this->product();
        $transfer = $this->createTransfer($administrator, $product, $source, $destination, 1);

        $this->actingAs($cashier)->get(route('inventory.transfers.create'))->assertForbidden();
        $this->actingAs($cashier)->post(route('inventory.transfers.approve', $transfer))->assertForbidden();
        $this->assertSame('pending', $transfer->fresh()->status);
    }

    public function test_warehouse_names_are_unique_and_warehouses_with_stock_cannot_be_deleted(): void
    {
        $administrator = $this->userWithRole('administrator');
        $warehouse = WarehouseLocation::query()->where('code', 'WH-001')->firstOrFail();
        $this->actingAs($administrator)
            ->from(route('inventory.warehouses.create'))
            ->post(route('inventory.warehouses.store'), ['name' => ' warehouse 1 '])
            ->assertRedirect(route('inventory.warehouses.create'))
            ->assertSessionHasErrors('name');

        $product = $this->product();
        $this->receiveStock($product, $warehouse, 1, $administrator);
        $this->actingAs($administrator)
            ->from(route('inventory.warehouses.show', $warehouse))
            ->delete(route('inventory.warehouses.destroy', $warehouse))
            ->assertRedirect(route('inventory.warehouses.show', $warehouse))
            ->assertSessionHasErrors('warehouse');

        $this->assertDatabaseHas('warehouse_locations', ['id' => $warehouse->id]);
    }

    public function test_adjustments_record_location_and_before_after_balances_and_inventory_filters_work(): void
    {
        $administrator = $this->userWithRole('administrator');
        $warehouse = WarehouseLocation::query()->where('code', 'WH-001')->firstOrFail();
        $product = $this->product();

        $this->actingAs($administrator)
            ->post(route('inventory.adjustments.store'), [
                'product_id' => $product->id,
                'location_id' => $warehouse->id,
                'physical_quantity' => '1',
                'reason' => 'physical_count',
                'notes' => 'Cycle count correction',
            ])
            ->assertRedirect();

        $this->assertSame('1.000', $this->balance($product, $warehouse));
        $this->assertDatabaseHas('inventory_movements', [
            'product_id' => $product->id,
            'from_location_id' => null,
            'to_location_id' => $warehouse->id,
            'movement_type' => 'adjustment',
            'previous_quantity' => '0.000',
            'quantity' => '1.000',
            'resulting_quantity' => '1.000',
            'performed_by' => $administrator->id,
            'notes' => 'Physical count: Cycle count correction',
        ]);

        $this->actingAs($administrator)
            ->get(route('inventory.warehouse-inventory.index', [
                'warehouse_id' => $warehouse->id,
                'stock' => 'low',
            ]))
            ->assertOk()
            ->assertSee($product->sku);
        $this->actingAs($administrator)
            ->get(route('inventory.movements.index', [
                'location_id' => $warehouse->id,
                'movement_type' => 'adjustment',
            ]))
            ->assertOk()
            ->assertSee($product->sku);
        $this->actingAs($administrator)
            ->get(route('inventory.adjustments.index'))
            ->assertOk()
            ->assertSee('Physical count: Cycle count correction');
    }

    public function test_stock_adjustments_can_be_created_from_the_adjustment_page_and_are_recorded(): void
    {
        $administrator = $this->userWithRole('administrator');
        $warehouse = WarehouseLocation::query()->where('code', 'WH-001')->firstOrFail();
        $product = $this->product();

        $this->actingAs($administrator)
            ->get(route('inventory.adjustments.create', [
                'product_id' => $product->id,
                'location_id' => $warehouse->id,
            ]))
            ->assertOk()
            ->assertSee('Physical stock adjustment')
            ->assertSee($product->sku);

        $this->actingAs($administrator)
            ->post(route('inventory.adjustments.store'), [
                'product_id' => $product->id,
                'location_id' => $warehouse->id,
                'physical_quantity' => '5',
                'reason' => 'physical_count',
                'notes' => 'Counted five extra pieces.',
            ])
            ->assertRedirect(route('inventory.adjustments.index'));

        $this->assertSame('5.000', $this->balance($product, $warehouse));
        $this->assertDatabaseHas('inventory_movements', [
            'product_id' => $product->id,
            'to_location_id' => $warehouse->id,
            'movement_type' => 'adjustment',
            'previous_quantity' => '0.000',
            'quantity' => '5.000',
            'resulting_quantity' => '5.000',
            'performed_by' => $administrator->id,
            'notes' => 'Physical count: Counted five extra pieces.',
        ]);

        $this->actingAs($administrator)
            ->from(route('inventory.adjustments.create'))
            ->post(route('inventory.adjustments.store'), [
                'product_id' => $product->id,
                'location_id' => $warehouse->id,
                'physical_quantity' => '-1',
                'reason' => 'physical_count',
                'notes' => 'Attempted to remove too much stock.',
            ])
            ->assertRedirect(route('inventory.adjustments.create'))
            ->assertSessionHasErrors('physical_quantity');
        $this->assertSame('5.000', $this->balance($product, $warehouse));
        $this->assertSame(1, InventoryMovement::query()->where('movement_type', 'adjustment')->count());

        $this->actingAs($administrator)
            ->post(route('inventory.adjustments.store'), [
                'product_id' => $product->id,
                'location_id' => $warehouse->id,
                'physical_quantity' => '3',
                'reason' => 'damaged',
                'notes' => 'Two damaged pieces removed.',
            ])
            ->assertRedirect(route('inventory.adjustments.index'));

        $this->assertSame('3.000', $this->balance($product, $warehouse));
        $this->get(route('inventory.adjustments.index'))
            ->assertOk()
            ->assertSee('Damaged stock: Two damaged pieces removed.');
    }

    public function test_stock_adjustment_page_requires_adjust_permission(): void
    {
        $cashier = $this->userWithRole('cashier');

        $this->actingAs($cashier)
            ->get(route('inventory.adjustments.create'))
            ->assertForbidden();
        $this->actingAs($cashier)
            ->post(route('inventory.adjustments.store'), [])
            ->assertForbidden();
    }

    public function test_overview_renders_for_inventory_viewers_and_sidebar_links_all_sections(): void
    {
        $warehouse = $this->userWithRole('warehouse_staff');

        $this->actingAs($warehouse)
            ->get(route('inventory.warehouses.index'))
            ->assertOk()
            ->assertSee('Warehouse Overview')
            ->assertSee('Warehouse 1')
            ->assertSee('View inventory')
            ->assertSee('Stock Management')
            ->assertSee(route('inventory.movements.index'), false);
    }

    public function test_warehouse_management_and_inventory_pages_render_for_administrators(): void
    {
        $administrator = $this->userWithRole('administrator');
        $source = WarehouseLocation::query()->where('code', 'WH-001')->firstOrFail();
        $destination = WarehouseLocation::query()->where('code', 'WH-002')->firstOrFail();
        $transfer = $this->createTransfer(
            $administrator,
            $this->product(),
            $source,
            $destination,
            1,
        );
        $urls = [
            route('inventory.warehouses.index'),
            route('inventory.warehouses.create'),
            route('inventory.warehouses.show', $source),
            route('inventory.warehouses.edit', $source),
            route('inventory.warehouse-inventory.index'),
            route('inventory.store-inventory.index'),
            route('inventory.categories.index'),
            route('inventory.units.index'),
            route('inventory.transfers.index'),
            route('inventory.transfers.create'),
            route('inventory.transfers.show', $transfer),
            route('inventory.adjustments.index'),
            route('inventory.movements.index'),
        ];

        foreach ($urls as $url) {
            $this->actingAs($administrator)->get($url)->assertOk();
        }
    }

    public function test_administrators_can_create_and_edit_categories_and_duplicate_names_are_rejected(): void
    {
        $administrator = $this->userWithRole('administrator');

        $this->actingAs($administrator)
            ->get(route('inventory.categories.create'))
            ->assertOk()
            ->assertSee('Add category');
        $this->actingAs($administrator)
            ->post(route('inventory.categories.store'), [
                'name' => 'Beverages',
                'description' => 'Drinks and refreshments.',
                'is_active' => '1',
            ])
            ->assertRedirect(route('inventory.categories.index'));
        $category = Category::query()->where('name', 'Beverages')->firstOrFail();
        $this->assertDatabaseHas('categories', [
            'id' => $category->id,
            'description' => 'Drinks and refreshments.',
            'is_active' => true,
        ]);

        $this->actingAs($administrator)
            ->get(route('inventory.categories.edit', $category))
            ->assertOk()
            ->assertSee('Beverages');
        $this->actingAs($administrator)
            ->put(route('inventory.categories.update', $category), [
                'name' => 'Cold Drinks',
                'description' => 'Updated category description.',
                'is_active' => '0',
            ])
            ->assertRedirect(route('inventory.categories.index'));
        $this->assertDatabaseHas('categories', [
            'id' => $category->id,
            'name' => 'Cold Drinks',
            'is_active' => true,
        ]);

        Category::query()->create(['name' => 'Snacks']);
        $this->actingAs($administrator)
            ->post(route('inventory.categories.store'), ['name' => 'Snacks'])
            ->assertSessionHasErrors(['name' => 'The name has already been taken.']);
    }

    public function test_administrators_can_create_and_edit_units(): void
    {
        $administrator = $this->userWithRole('administrator');

        $this->actingAs($administrator)
            ->get(route('inventory.units.create'))
            ->assertOk()
            ->assertSee('Add unit');
        $this->actingAs($administrator)
            ->post(route('inventory.units.store'), [
                'name' => 'Warehouse carton',
                'abbreviation' => 'wct',
            ])
            ->assertRedirect(route('inventory.units.index'));
        $unit = Unit::query()->where('abbreviation', 'wct')->firstOrFail();
        $this->assertDatabaseHas('units', [
            'id' => $unit->id,
            'name' => 'Warehouse carton',
        ]);

        $this->actingAs($administrator)
            ->get(route('inventory.units.edit', $unit))
            ->assertOk()
            ->assertSee('Warehouse carton');
        $this->actingAs($administrator)
            ->put(route('inventory.units.update', $unit), [
                'name' => 'Storage carton',
                'abbreviation' => 'wct',
            ])
            ->assertRedirect(route('inventory.units.index'));
        $this->assertDatabaseHas('units', [
            'id' => $unit->id,
            'name' => 'Storage carton',
            'abbreviation' => 'wct',
        ]);
    }

    public function test_unit_abbreviations_remain_unique_and_cannot_change_when_products_use_them(): void
    {
        $administrator = $this->userWithRole('administrator');
        $piece = Unit::query()->where('abbreviation', 'pc')->firstOrFail();
        $this->product();

        $this->actingAs($administrator)
            ->put(route('inventory.units.update', $piece), [
                'name' => 'Piece',
                'abbreviation' => 'pcs',
            ])
            ->assertSessionHasErrors([
                'abbreviation' => 'The abbreviation cannot change while products use this unit.',
            ]);
        $this->assertDatabaseHas('units', [
            'id' => $piece->id,
            'abbreviation' => 'pc',
        ]);

        $this->actingAs($administrator)
            ->post(route('inventory.units.store'), [
                'name' => 'Duplicate piece',
                'abbreviation' => 'pc',
            ])
            ->assertSessionHasErrors(['abbreviation' => 'The abbreviation has already been taken.']);
    }

    public function test_inventory_viewers_cannot_manage_categories_or_units(): void
    {
        $cashier = $this->userWithRole('cashier');

        $this->actingAs($cashier)
            ->get(route('inventory.categories.index'))
            ->assertOk()
            ->assertDontSee(route('inventory.categories.create'), false);
        $this->actingAs($cashier)
            ->get(route('inventory.units.index'))
            ->assertOk()
            ->assertDontSee(route('inventory.units.create'), false);
        $this->actingAs($cashier)
            ->post(route('inventory.categories.store'), ['name' => 'Unauthorized'])
            ->assertForbidden();
    }

    private function userWithRole(string $roleName): User
    {
        $user = User::factory()->create();
        $user->roles()->attach(Role::query()->where('name', $roleName)->firstOrFail());

        return $user;
    }

    private function product(string $sku = 'WAREHOUSE-TEST', string $unitAbbreviation = 'pc'): Product
    {
        return Product::query()->create([
            'unit_id' => Unit::query()->where('abbreviation', $unitAbbreviation)->value('id'),
            'sku' => $sku,
            'name' => 'Warehouse test product '.$sku,
            'purchase_price' => 100,
            'selling_price' => 150,
            'stock_on_hand' => 0,
            'reorder_level' => 2,
            'tracks_inventory' => true,
            'is_active' => true,
        ]);
    }

    private function receiveStock(
        Product $product,
        WarehouseLocation $location,
        float $quantity,
        User $user,
    ): InventoryMovement {
        return app(StockLedger::class)->change(
            $product,
            $location,
            (int) round($quantity * 1000),
            'purchase_receipt',
            $user,
            'Test stock receipt.',
            toLocation: $location,
            previousQuantityMilliUnits: 0,
            resultingQuantityMilliUnits: (int) round($quantity * 1000),
        );
    }

    /**
     * @return array<string, mixed>
     */
    private function transferPayload(
        Product $product,
        WarehouseLocation $source,
        WarehouseLocation $destination,
        float $quantity,
    ): array {
        return [
            'transfer_number' => 'TRF-'.Str::upper((string) Str::ulid()),
            'idempotency_key' => (string) Str::uuid(),
            'transfer_date' => today()->toDateString(),
            'source_location_id' => $source->id,
            'destination_location_id' => $destination->id,
            'items' => [[
                'product_id' => $product->id,
                'quantity' => (string) $quantity,
            ]],
        ];
    }

    private function createTransfer(
        User $user,
        Product $product,
        WarehouseLocation $source,
        WarehouseLocation $destination,
        float $quantity,
    ): StockTransfer {
        $this->actingAs($user)->post(route('inventory.transfers.store'), $this->transferPayload(
            $product,
            $source,
            $destination,
            $quantity,
        ))->assertRedirect();

        return StockTransfer::query()->latest('id')->firstOrFail();
    }

    private function balance(Product $product, WarehouseLocation $location): string
    {
        return InventoryBalance::query()
            ->where('product_id', $product->id)
            ->where('location_id', $location->id)
            ->value('quantity') ?? '0.000';
    }
}
