<?php

namespace Tests\Feature;

use App\Models\Product;
use App\Models\PurchaseOrder;
use App\Models\PurchaseReceipt;
use App\Models\Role;
use App\Models\Supplier;
use App\Models\Unit;
use App\Models\User;
use App\Models\WarehouseLocation;
use App\Services\Purchasing\SupplierPayableLedger;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\TestCase;

class PurchasingWorkflowTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed();
        $this->travelTo(now()->setDate(2026, 12, 17)->setTime(10, 0));
    }

    public function test_purchase_management_and_history_render_clear_empty_states(): void
    {
        $administrator = $this->userWithRole('administrator');

        $this->actingAs($administrator)->get(route('purchasing.orders.index'))
            ->assertOk()->assertSee('No purchase orders match these filters.')
            ->assertSee('No product currently meets the stock reorder point');
        $this->actingAs($administrator)->get(route('purchasing.history.index'))
            ->assertOk()->assertSee('No purchase transactions match these filters.');
    }

    public function test_purchase_order_stores_discount_tax_and_draft_state_without_changing_stock(): void
    {
        $administrator = $this->userWithRole('administrator');
        $supplier = $this->vatSupplier();
        $product = $this->product();
        $key = (string) Str::uuid();

        $this->actingAs($administrator)->post(route('purchasing.orders.store'), [
            'submission_key' => $key,
            'supplier_id' => $supplier->id,
            'tax_type' => 'vat_exclusive',
            'discount_amount' => '20.00',
            'intent' => 'draft',
            'items' => [['product_id' => $product->id, 'quantity' => '2', 'unit_cost' => '100.00']],
        ])->assertRedirect();

        $order = PurchaseOrder::query()->with('items')->firstOrFail();
        $this->assertSame('draft', $order->status);
        $this->assertSame('201.60', $order->total);
        $this->assertSame('20.00', $order->discount_amount);
        $this->assertSame('21.60', $order->tax_amount);
        $this->assertSame('0.000', $product->fresh()->stock_on_hand);

        $this->actingAs($administrator)->post(route('purchasing.orders.store'), [
            'submission_key' => $key,
            'supplier_id' => $supplier->id,
            'tax_type' => 'vat_exclusive',
            'intent' => 'submit',
            'items' => [['product_id' => $product->id, 'quantity' => '2', 'unit_cost' => '100.00']],
        ])->assertRedirect(route('purchasing.orders.show', $order));
        $this->assertDatabaseCount('purchase_orders', 1);
    }

    public function test_partial_receipt_applies_order_discount_and_tax_to_supplier_balance(): void
    {
        $administrator = $this->userWithRole('administrator');
        $supplier = $this->vatSupplier();
        $product = $this->product();
        $this->actingAs($administrator)->post(route('purchasing.orders.store'), [
            'supplier_id' => $supplier->id, 'tax_type' => 'vat_exclusive', 'discount_amount' => '20.00',
            'items' => [['product_id' => $product->id, 'quantity' => '2', 'unit_cost' => '100.00']],
        ])->assertRedirect();
        $order = PurchaseOrder::query()->with('items')->firstOrFail();

        $this->receive($administrator, $order, '1');

        $this->assertSame(10080, app(SupplierPayableLedger::class)->balance($order->id));
    }

    public function test_low_stock_recommendation_prefills_a_purchase_form_with_a_reorder_quantity(): void
    {
        $administrator = $this->userWithRole('administrator');
        $product = $this->product();

        $this->actingAs($administrator)->get(route('purchasing.orders.index'))
            ->assertOk()->assertSee($product->name)->assertSee('5.000')
            ->assertSee(str_replace('&', '&amp;', route('purchasing.orders.create', ['product' => $product->id, 'quantity' => '5'])), false);
    }

    public function test_cancelled_purchase_order_is_available_in_cancellation_history(): void
    {
        $administrator = $this->userWithRole('administrator');
        $order = $this->createOrder($administrator, $this->supplier(), $this->product(), 1);

        $this->actingAs($administrator)->post(route('purchasing.orders.cancel', $order), ['reason' => 'Supplier could not deliver.'])
            ->assertRedirect(route('purchasing.orders.show', $order));

        $this->actingAs($administrator)->get(route('purchasing.history.index', ['type' => 'cancellation']))
            ->assertOk()->assertSee($order->order_number)->assertSee('Cancellation');
        $this->assertSame('cancelled', $order->fresh()->status);
    }

    public function test_receipt_updates_stock_once_and_records_delivery_reference(): void
    {
        $administrator = $this->userWithRole('administrator');
        $supplier = $this->supplier();
        $product = $this->product();
        $order = $this->createOrder($administrator, $supplier, $product, 3);
        $item = $order->items()->firstOrFail();
        $key = (string) Str::uuid();
        $payload = [
            'idempotency_key' => $key,
            'delivery_reference' => 'DN-8471',
            'received_at' => now()->format('Y-m-d H:i:s'),
            'location_id' => WarehouseLocation::query()->where('location_type', WarehouseLocation::TYPE_STORE)->value('id'),
            'received' => [$item->id => '2'],
        ];

        $this->actingAs($administrator)->post(route('purchasing.orders.receipts.store', $order), $payload)->assertRedirect();
        $this->actingAs($administrator)->post(route('purchasing.orders.receipts.store', $order), $payload)->assertRedirect();

        $this->assertDatabaseCount('purchase_receipts', 1);
        $this->assertDatabaseHas('purchase_receipts', ['delivery_reference' => 'DN-8471', 'idempotency_key' => $key]);
        $this->assertSame('2.000', $product->fresh()->stock_on_hand);
        $this->assertSame('partially_received', $order->fresh()->status);
        $this->assertDatabaseCount('inventory_movements', 1);
    }

    public function test_supplier_payment_reduces_the_received_payable_and_duplicate_submission_is_ignored(): void
    {
        $administrator = $this->userWithRole('administrator');
        $supplier = $this->supplier();
        $product = $this->product();
        $order = $this->createOrder($administrator, $supplier, $product, 2, 100);
        $this->receive($administrator, $order, '2');
        $key = (string) Str::uuid();
        $payload = [
            'idempotency_key' => $key,
            'amount' => '75.00',
            'method' => 'bank_transfer',
            'reference_number' => 'TRX-774',
            'paid_at' => now()->format('Y-m-d H:i:s'),
        ];

        $this->actingAs($administrator)->post(route('purchasing.orders.payments.store', $order), $payload)->assertRedirect();
        $this->actingAs($administrator)->post(route('purchasing.orders.payments.store', $order), $payload)->assertRedirect();

        $this->assertDatabaseCount('supplier_payments', 1);
        $this->assertSame(12500, app(SupplierPayableLedger::class)->balance($order->id));
        $this->assertDatabaseHas('activity_logs', ['action' => 'finance.supplier_payment_recorded']);
        $this->actingAs($administrator)->get(route('finance.purchases-payables'))
            ->assertOk()->assertSee('₱125.00');
    }

    public function test_payment_above_outstanding_received_value_is_rejected_without_a_finance_record(): void
    {
        $administrator = $this->userWithRole('administrator');
        $order = $this->createOrder($administrator, $this->supplier(), $this->product(), 1, 100);
        $this->receive($administrator, $order, '1');

        $this->actingAs($administrator)->from(route('purchasing.orders.show', $order))
            ->post(route('purchasing.orders.payments.store', $order), [
                'idempotency_key' => (string) Str::uuid(), 'amount' => '100.01', 'method' => 'cash',
                'paid_at' => now()->format('Y-m-d H:i:s'),
            ])->assertRedirect(route('purchasing.orders.show', $order))
            ->assertSessionHasErrors('amount');

        $this->assertDatabaseCount('supplier_payments', 0);
    }

    public function test_admin_return_reverses_stock_and_payable_once(): void
    {
        $administrator = $this->userWithRole('administrator');
        $supplier = $this->supplier();
        $product = $this->product();
        $order = $this->createOrder($administrator, $supplier, $product, 2, 100);
        $this->receive($administrator, $order, '2');
        $location = WarehouseLocation::query()->where('location_type', WarehouseLocation::TYPE_STORE)->firstOrFail();
        $key = (string) Str::uuid();
        $payload = [
            'idempotency_key' => $key, 'location_id' => $location->id,
            'reason' => 'Supplier sent a damaged unit.', 'returned' => [$order->items()->value('id') => '1'],
        ];

        $this->actingAs($administrator)->post(route('purchasing.orders.returns.store', $order), $payload)->assertRedirect();
        $this->actingAs($administrator)->post(route('purchasing.orders.returns.store', $order), $payload)->assertRedirect();

        $this->assertDatabaseCount('purchase_returns', 1);
        $this->assertSame('1.000', $product->fresh()->stock_on_hand);
        $this->assertSame(10000, app(SupplierPayableLedger::class)->balance($order->id));
        $this->assertDatabaseHas('inventory_movements', ['movement_type' => 'purchase_return', 'quantity' => -1]);
    }

    public function test_supplier_return_cannot_exceed_quantity_received_at_the_selected_location(): void
    {
        $administrator = $this->userWithRole('administrator');
        $product = $this->product();
        $order = $this->createOrder($administrator, $this->supplier(), $product, 1, 100);
        $this->receive($administrator, $order, '1');
        $this->actingAs($administrator)->from(route('purchasing.orders.show', $order))
            ->post(route('purchasing.orders.returns.store', $order), [
                'location_id' => WarehouseLocation::query()->where('location_type', WarehouseLocation::TYPE_STORE)->value('id'),
                'reason' => 'Test limit.', 'returned' => [$order->items()->value('id') => '2'],
            ])->assertRedirect(route('purchasing.orders.show', $order))
            ->assertSessionHasErrors('returned.'.$order->items()->value('id'));

        $this->assertDatabaseCount('purchase_returns', 0);
        $this->assertSame('1.000', $product->fresh()->stock_on_hand);
    }

    public function test_non_admin_cannot_record_a_supplier_return(): void
    {
        $administrator = $this->userWithRole('administrator');
        $cashier = $this->userWithRole('cashier');
        $order = $this->createOrder($administrator, $this->supplier(), $this->product(), 1);

        $this->actingAs($cashier)->post(route('purchasing.orders.returns.store', $order), [])->assertForbidden();
        $this->assertDatabaseCount('purchase_returns', 0);
    }

    public function test_supplier_names_are_checked_case_insensitively(): void
    {
        $administrator = $this->userWithRole('administrator');
        $this->supplier();

        $this->actingAs($administrator)->from(route('purchasing.suppliers.index'))
            ->post(route('purchasing.suppliers.store'), ['name' => 'workflow supplier', 'payment_terms_days' => 0])
            ->assertRedirect(route('purchasing.suppliers.index'))
            ->assertSessionHasErrors('name');

        $this->assertDatabaseCount('suppliers', 1);
    }

    private function userWithRole(string $roleName): User
    {
        $user = User::factory()->create();
        $user->roles()->attach(Role::query()->where('name', $roleName)->firstOrFail());

        return $user;
    }

    private function supplier(): Supplier
    {
        return Supplier::query()->create(['supplier_code' => 'SUP-'.Str::upper(Str::random(8)), 'name' => 'Workflow Supplier', 'is_active' => true, 'payment_terms_days' => 30]);
    }

    private function vatSupplier(): Supplier
    {
        return Supplier::query()->create([
            'supplier_code' => 'SUP-VAT-'.Str::upper(Str::random(8)), 'name' => 'Workflow VAT Supplier',
            'is_active' => true, 'payment_terms_days' => 30, 'vat_registered' => true,
            'default_tax_classification' => 'standard_vat', 'default_pricing_mode' => 'exclusive',
        ]);
    }

    private function product(): Product
    {
        return Product::query()->create([
            'unit_id' => Unit::query()->where('abbreviation', 'pc')->value('id'),
            'sku' => 'PO-'.Str::upper(Str::random(8)), 'name' => 'Workflow product',
            'purchase_price' => 100, 'selling_price' => 150, 'stock_on_hand' => 0,
            'reorder_level' => 5, 'tracks_inventory' => true, 'is_active' => true,
        ]);
    }

    private function createOrder(User $user, Supplier $supplier, Product $product, int $quantity, string $unitCost = '100'): PurchaseOrder
    {
        $this->actingAs($user)->post(route('purchasing.orders.store'), [
            'supplier_id' => $supplier->id,
            'tax_type' => 'non_vat',
            'items' => [['product_id' => $product->id, 'quantity' => (string) $quantity, 'unit_cost' => $unitCost]],
        ])->assertRedirect();

        return PurchaseOrder::query()->with('items')->firstOrFail();
    }

    private function receive(User $user, PurchaseOrder $order, string $quantity): PurchaseReceipt
    {
        $item = $order->items()->firstOrFail();
        $this->actingAs($user)->post(route('purchasing.orders.receipts.store', $order), [
            'idempotency_key' => (string) Str::uuid(), 'received_at' => now()->format('Y-m-d H:i:s'),
            'location_id' => WarehouseLocation::query()->where('location_type', WarehouseLocation::TYPE_STORE)->value('id'),
            'received' => [$item->id => $quantity],
        ])->assertRedirect();

        return PurchaseReceipt::query()->latest('id')->firstOrFail();
    }
}
