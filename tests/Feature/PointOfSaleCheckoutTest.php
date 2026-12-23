<?php

namespace Tests\Feature;

use App\Models\Category;
use App\Models\Customer;
use App\Models\InventoryBalance;
use App\Models\InventoryMovement;
use App\Models\Payment;
use App\Models\Product;
use App\Models\Promotion;
use App\Models\Role;
use App\Models\Sale;
use App\Models\SaleItem;
use App\Models\ServiceJob;
use App\Models\ServicePartUsed;
use App\Models\Unit;
use App\Models\User;
use App\Models\WarehouseLocation;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;
use Tests\TestCase;

class PointOfSaleCheckoutTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed();
    }

    public function test_cashier_can_complete_sale_and_receive_cash_change(): void
    {
        $cashier = $this->userWithRole('cashier');
        $product = $this->productWithStock(5);

        $this->actingAs($cashier)->post(route('sales.store'), [
            'checkout_token' => '6d84e37f-7e7d-4c7a-8f34-123456789abc',
            'payment_method' => 'cash',
            'amount_tendered' => '350.00',
            'items' => [
                ['product_id' => $product->id, 'quantity' => '2'],
            ],
        ])->assertRedirect(route('sales.show', Sale::query()->first()));

        $sale = Sale::query()->with(['items', 'payments'])->firstOrFail();
        $this->actingAs($cashier)->get(route('sales.show', $sale))
            ->assertOk()
            ->assertSee($sale->sale_number)
            ->assertSee('VAT (12% included)')
            ->assertSee('₱267.86')
            ->assertSee('₱32.14')
            ->assertSee('₱50.00');

        $this->assertSame('267.86', $sale->subtotal);
        $this->assertSame('32.14', $sale->tax_amount);
        $this->assertSame('300.00', $sale->total);
        $this->assertSame('350.00', $sale->tendered_amount);
        $this->assertSame('50.00', $sale->change_amount);
        $this->assertSame('POS-'.now()->format('Ymd').'-'.str_pad((string) $sale->id, 8, '0', STR_PAD_LEFT), $sale->sale_number);
        $this->assertSame(1, $sale->items->count());
        $this->assertSame(1, $sale->payments->count());
        $this->assertSame('paid', $sale->payment_status);
        $this->assertSame('3.000', $product->fresh()->stock_on_hand);
        $this->assertDatabaseHas('inventory_movements', [
            'product_id' => $product->id,
            'movement_type' => 'sale',
            'quantity' => -2,
            'reference_type' => Sale::class,
            'reference_id' => $sale->id,
        ]);
        $this->assertDatabaseHas('payments', [
            'sale_id' => $sale->id,
            'method' => 'cash',
            'amount' => 300,
            'received_by' => $cashier->id,
        ]);
    }

    public function test_active_product_promotion_is_saved_with_original_price_and_discounted_totals(): void
    {
        $cashier = $this->userWithRole('cashier');
        $product = $this->productWithStock(5);
        $promotion = Promotion::query()->create([
            'name' => 'Product week',
            'scope' => 'product',
            'discount_type' => 'percent',
            'discount_value' => 10,
            'product_id' => $product->id,
            'starts_at' => now()->subHour(),
            'ends_at' => now()->addHour(),
            'is_active' => true,
            'created_by' => $cashier->id,
        ]);
        $this->actingAs($cashier)->getJson(route('sales.pos.products', ['ids' => [$product->id]]))
            ->assertOk()->assertJsonPath('0.promotion_options.0.id', $promotion->id);

        $this->actingAs($cashier)->post(route('sales.store'), [
            'checkout_token' => '710f5b7e-6ea1-4ec3-a07b-22c5d87f02b1',
            'payment_method' => 'cash',
            'amount_tendered' => '270.00',
            'items' => [['product_id' => $product->id, 'quantity' => '2']],
        ])->assertRedirect();

        $sale = Sale::query()->with('items')->firstOrFail();
        $item = $sale->items->firstOrFail();
        $this->assertSame('150.00', $item->unit_price);
        $this->assertSame('30.00', $item->discount_amount);
        $this->assertSame('30.00', $item->promotion_discount_amount);
        $this->assertSame($promotion->id, $item->promotion_id);
        $this->assertSame('241.07', $sale->subtotal);
        $this->assertSame('28.93', $sale->tax_amount);
        $this->assertSame('270.00', $sale->total);
        $this->assertSame('150.00', $product->fresh()->selling_price);
        $this->assertSame('3.000', $product->fresh()->stock_on_hand);

        $this->actingAs($cashier)->get(route('sales.show', $sale))
            ->assertOk()->assertSee('Regular unit price')->assertSee('Product week')->assertSee('Customer savings');
    }

    public function test_best_active_transaction_promotion_is_used_once_and_saved_for_reporting(): void
    {
        $cashier = $this->userWithRole('cashier');
        $product = $this->productWithStock(5);
        $promotion = Promotion::query()->create([
            'name' => 'Cart offer',
            'scope' => 'transaction',
            'discount_type' => 'fixed',
            'discount_value' => 10,
            'starts_at' => now()->subHour(),
            'ends_at' => now()->addHour(),
            'is_active' => true,
            'created_by' => $cashier->id,
        ]);
        $this->actingAs($cashier)->getJson(route('sales.pos.promotions'))
            ->assertOk()->assertJsonPath('0.id', $promotion->id);

        $this->actingAs($cashier)->post(route('sales.store'), [
            'checkout_token' => '15185b7e-6ea1-4ec3-a07b-22c5d87f02b1',
            'payment_method' => 'cash',
            'amount_tendered' => '140.00',
            'items' => [['product_id' => $product->id, 'quantity' => '1']],
        ])->assertRedirect();

        $sale = Sale::query()->with('items')->firstOrFail();
        $item = $sale->items->firstOrFail();
        $this->assertSame($promotion->id, $sale->promotion_id);
        $this->assertSame('Cart offer', $sale->promotion_name);
        $this->assertSame('10.00', $sale->promotion_discount_amount);
        $this->assertSame($promotion->id, $item->promotion_id);
        $this->assertSame('10.00', $item->discount_amount);
        $this->assertSame('140.00', $sale->total);
        $this->assertSame('125.00', $sale->subtotal);
    }

    public function test_scheduled_or_expired_promotions_are_excluded_from_pos_search(): void
    {
        $cashier = $this->userWithRole('cashier');
        $product = $this->productWithStock(5);
        $promotion = Promotion::query()->create([
            'name' => 'Future offer',
            'scope' => 'product',
            'discount_type' => 'percent',
            'discount_value' => 20,
            'product_id' => $product->id,
            'starts_at' => now()->addHour(),
            'ends_at' => now()->addDay(),
            'is_active' => true,
            'created_by' => $cashier->id,
        ]);

        $this->actingAs($cashier)->getJson(route('sales.pos.products', ['q' => $product->sku]))
            ->assertOk()->assertJsonPath('0.promotion_options', []);

        $promotion->update(['starts_at' => now()->subDays(2), 'ends_at' => now()->subHour()]);
        $this->getJson(route('sales.pos.products', ['q' => $product->sku]))
            ->assertOk()->assertJsonPath('0.promotion_options', []);
    }

    public function test_administrator_can_manage_scheduled_promotions_while_cashier_cannot(): void
    {
        $administrator = $this->userWithRole('administrator');
        $cashier = $this->userWithRole('cashier');
        $product = $this->productWithStock(5);
        $start = now('Asia/Manila')->addDay()->startOfMinute();
        $end = $start->copy()->addDays(3);

        $this->actingAs($cashier)->get(route('sales.promotions.index'))->assertForbidden();
        $this->actingAs($cashier)->post(route('sales.promotions.store'), [])->assertForbidden();

        $this->actingAs($administrator)->post(route('sales.promotions.store'), [
            'name' => 'Scheduled product offer',
            'scope' => 'product',
            'discount_type' => 'fixed',
            'discount_value' => '15.00',
            'product_id' => $product->id,
            'starts_at' => $start->format('Y-m-d\\TH:i'),
            'ends_at' => $end->format('Y-m-d\\TH:i'),
        ])->assertRedirect(route('sales.promotions.index'));

        $promotion = Promotion::query()->firstOrFail();
        $this->assertTrue($promotion->starts_at->greaterThan(now()));
        $this->assertSame($administrator->id, $promotion->created_by);
        $this->actingAs($administrator)->get(route('sales.promotions.index'))
            ->assertOk()->assertSee('Scheduled product offer')->assertSee('CAMPAIGN HISTORY')
            ->assertSee('data-panel-open="promotion-manage-'.$promotion->id.'"', false)
            ->assertSee('Deactivate promotion');

        $this->actingAs($administrator)->put(route('sales.promotions.update', $promotion), [
            'name' => 'Edited offer',
            'scope' => 'product',
            'discount_type' => 'percent',
            'discount_value' => '10',
            'product_id' => $product->id,
            'starts_at' => now('Asia/Manila')->subHour()->format('Y-m-d\\TH:i'),
            'ends_at' => now('Asia/Manila')->addDay()->format('Y-m-d\\TH:i'),
        ])->assertRedirect();
        $this->assertSame('Edited offer', $promotion->fresh()->name);

        $this->actingAs($administrator)->patch(route('sales.promotions.status', $promotion), ['is_active' => false])
            ->assertRedirect();
        $this->assertFalse($promotion->fresh()->is_active);
    }

    public function test_pos_sale_deducts_only_retail_store_stock(): void
    {
        $cashier = $this->userWithRole('cashier');
        $product = $this->productWithStock(5);
        $warehouse = WarehouseLocation::query()->where('code', 'WH-001')->firstOrFail();
        $store = WarehouseLocation::query()->where('location_type', WarehouseLocation::TYPE_STORE)->firstOrFail();
        InventoryBalance::query()->create([
            'location_id' => $warehouse->id,
            'product_id' => $product->id,
            'quantity' => 7,
        ]);
        $product->stock_on_hand = 12;
        $product->save();

        $this->actingAs($cashier)->post(route('sales.store'), [
            'checkout_token' => '7f3299b0-6a5a-45b1-96d1-1b9f4d0f0001',
            'payment_method' => 'cash',
            'amount_tendered' => '150.00',
            'items' => [
                ['product_id' => $product->id, 'quantity' => '1'],
            ],
        ])->assertRedirect();

        $this->assertSame('4.000', InventoryBalance::query()
            ->where('product_id', $product->id)
            ->where('location_id', $store->id)
            ->value('quantity'));
        $this->assertSame('7.000', InventoryBalance::query()
            ->where('product_id', $product->id)
            ->where('location_id', $warehouse->id)
            ->value('quantity'));
        $this->assertSame('11.000', $product->fresh()->stock_on_hand);
    }

    public function test_pos_cannot_sell_stock_reserved_for_a_service_job(): void
    {
        $cashier = $this->userWithRole('cashier');
        $product = $this->productWithStock(2, 'POS-RESERVED');
        $store = WarehouseLocation::query()->where('location_type', WarehouseLocation::TYPE_STORE)->firstOrFail();
        $customer = Customer::query()->create([
            'customer_number' => 'CUS-POS-RESERVED',
            'name' => 'Reservation Customer',
        ]);
        $job = ServiceJob::query()->create([
            'job_number' => 'JOB-POS-RESERVED',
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
            'warehouse_location_id' => $store->id,
            'recorded_by' => $cashier->id,
            'quantity' => 1,
            'unit_cost' => 100,
            'usage_type' => 'repair_part',
            'notes' => 'Reserved for repair.',
        ]);

        $this->actingAs($cashier)->from(route('sales.create'))
            ->post(route('sales.store'), [
                'checkout_token' => '13dd3e72-e665-4b24-bce6-123456789abc',
                'payment_method' => 'cash',
                'amount_tendered' => '300.00',
                'items' => [
                    ['product_id' => $product->id, 'quantity' => '2'],
                ],
            ])->assertRedirect(route('sales.create'))
            ->assertSessionHasErrors([
                'items.0.quantity' => 'Not enough stock for POS test product.',
            ]);

        $this->assertSame('2.000', $product->fresh()->stock_on_hand);
        $this->assertDatabaseCount('sales', 0);
    }

    public function test_cashier_can_open_checkout_with_active_products(): void
    {
        $cashier = $this->userWithRole('cashier');
        $category = Category::query()->create(['name' => 'Test electronics', 'is_active' => true]);
        $product = $this->productWithStock(5);
        $product->update([
            'category_id' => $category->id,
            'image_path' => 'products/pos-test-product.jpg',
        ]);

        $response = $this->actingAs($cashier)->get(route('sales.create'))
            ->assertOk()
            ->assertDontSee($product->name)
            ->assertSee('Browse products')
            ->assertSee('Test electronics')
            ->assertSee('1 product')
            ->assertSee('Barcode scanners can type into this field')
            ->assertSee('pos-completion-check', false)
            ->assertSee('VAT 12%')
            ->assertSee('Complete sale');

        $this->assertMatchesRegularExpression(
            '/name="checkout_token" value="[a-f0-9-]{36}"/',
            $response->getContent(),
        );
        $response->assertSee('Walk-in customer');
        $this->getJson(route('sales.pos.products', ['q' => $product->sku]))
            ->assertOk()
            ->assertJsonPath('0.id', $product->id)
            ->assertJsonPath('0.stock', 5)
            ->assertJsonPath('0.category', 'Test electronics')
            ->assertJsonPath('0.image_url', $product->imageUrl());
    }

    public function test_sales_list_shows_completed_time_and_today_totals_in_business_timezone(): void
    {
        $cashier = $this->userWithRole('cashier');
        $this->travelTo(CarbonImmutable::parse('2026-12-17 18:30:00', 'UTC'));
        Sale::query()->create([
            'sale_number' => 'POS-TIMEZONE-TEST',
            'cashier_id' => $cashier->id,
            'status' => 'completed',
            'subtotal' => 100,
            'total' => 112,
            'payment_status' => 'paid',
            'completed_at' => now(),
        ]);

        $this->actingAs($cashier)->get(route('sales.index'))
            ->assertOk()
            ->assertSee('Dec 18, 2026 2:30 AM')
            ->assertSee('Completed today')
            ->assertSee('₱112.00');
    }

    public function test_cashier_can_register_or_reuse_a_customer_during_pos_checkout(): void
    {
        $cashier = $this->userWithRole('cashier');
        $product = $this->productWithStock(5);
        $customerDetails = [
            'customer_mode' => 'new',
            'customer_name' => 'POS Customer',
            'customer_email' => 'pos-customer@example.test',
            'customer_phone' => '555-0199',
        ];
        $firstCheckout = [
            'checkout_token' => '82fce11e-6cc3-4f06-9dc1-9c4a668ef5af',
            'payment_method' => 'cash',
            'amount_tendered' => '150.00',
            'items' => [['product_id' => $product->id, 'quantity' => '1']],
        ];

        $this->actingAs($cashier)->post(route('sales.store'), $customerDetails + $firstCheckout)
            ->assertRedirect();
        $customer = Customer::query()->firstOrFail();
        $sale = Sale::query()->firstOrFail();
        $this->assertSame($customer->id, $sale->customer_id);

        $secondCheckout = [
            'checkout_token' => '78e0d386-0b15-44ec-9531-eefbc503aa12',
            'payment_method' => 'cash',
            'amount_tendered' => '150.00',
            'items' => [['product_id' => $product->id, 'quantity' => '1']],
        ];
        $this->actingAs($cashier)->post(route('sales.store'), [
            ...$customerDetails,
            'customer_name' => 'POS Customer Duplicate',
            ...$secondCheckout,
        ])->assertRedirect();

        $this->assertSame(1, Customer::query()->count());
        $this->assertSame($customer->id, Sale::query()->orderByDesc('id')->firstOrFail()->customer_id);
    }

    public function test_repeated_checkout_submission_returns_the_original_sale_without_deducting_stock_twice(): void
    {
        $cashier = $this->userWithRole('cashier');
        $product = $this->productWithStock(5);
        $checkout = [
            'checkout_token' => 'e1c4c6f7-74e1-4dc9-a6f1-0abfdedce4e0',
            'payment_method' => 'cash',
            'amount_tendered' => '150.00',
            'items' => [
                ['product_id' => $product->id, 'quantity' => '1'],
            ],
        ];

        $this->actingAs($cashier)->post(route('sales.store'), $checkout)
            ->assertRedirect(route('sales.show', Sale::query()->firstOrFail()))
            ->assertSessionHas('status', 'Sale completed.');
        $sale = Sale::query()->firstOrFail();

        $this->actingAs($cashier)->post(route('sales.store'), $checkout)
            ->assertRedirect(route('sales.show', $sale))
            ->assertSessionHas('status', 'This checkout was already completed; showing the existing receipt.');

        $this->assertDatabaseCount('sales', 1);
        $this->assertDatabaseCount('sale_items', 1);
        $this->assertDatabaseCount('payments', 1);
        $this->assertSame('4.000', $product->fresh()->stock_on_hand);
        $this->assertSame(1, InventoryMovement::query()->where('movement_type', 'sale')->count());
    }

    public function test_cashier_cannot_replay_another_cashiers_checkout_token(): void
    {
        $firstCashier = $this->userWithRole('cashier');
        $secondCashier = $this->userWithRole('cashier');
        $product = $this->productWithStock(5);
        $checkout = [
            'checkout_token' => '0f987442-51f8-4f69-91aa-9a7d520b9403',
            'payment_method' => 'cash',
            'amount_tendered' => '150.00',
            'items' => [
                ['product_id' => $product->id, 'quantity' => '1'],
            ],
        ];

        $this->actingAs($firstCashier)->post(route('sales.store'), $checkout)
            ->assertRedirect(route('sales.show', Sale::query()->firstOrFail()));

        $this->actingAs($secondCashier)->from(route('sales.create'))
            ->post(route('sales.store'), $checkout)
            ->assertRedirect(route('sales.create'))
            ->assertSessionHasErrors('checkout_token');

        $this->assertDatabaseCount('sales', 1);
        $this->assertSame('4.000', $product->fresh()->stock_on_hand);
        $this->assertSame(1, InventoryMovement::query()->where('movement_type', 'sale')->count());
    }

    public function test_checkout_requires_a_valid_idempotency_token(): void
    {
        $cashier = $this->userWithRole('cashier');
        $product = $this->productWithStock(5);

        $this->actingAs($cashier)->from(route('sales.create'))->post(route('sales.store'), [
            'payment_method' => 'cash',
            'amount_tendered' => '150.00',
            'items' => [
                ['product_id' => $product->id, 'quantity' => '1'],
            ],
        ])->assertRedirect(route('sales.create'))
            ->assertSessionHasErrors('checkout_token');

        $this->assertDatabaseCount('sales', 0);
        $this->assertSame('5.000', $product->fresh()->stock_on_hand);
    }

    public function test_checkout_rejects_a_malformed_idempotency_token(): void
    {
        $cashier = $this->userWithRole('cashier');
        $product = $this->productWithStock(5);

        $this->actingAs($cashier)->from(route('sales.create'))->post(route('sales.store'), [
            'checkout_token' => 'not-a-uuid',
            'payment_method' => 'cash',
            'amount_tendered' => '150.00',
            'items' => [
                ['product_id' => $product->id, 'quantity' => '1'],
            ],
        ])->assertRedirect(route('sales.create'))
            ->assertSessionHasErrors('checkout_token');

        $this->assertDatabaseCount('sales', 0);
        $this->assertSame('5.000', $product->fresh()->stock_on_hand);
    }

    public function test_checkout_failure_does_not_partially_save_sale_or_reduce_stock(): void
    {
        $cashier = $this->userWithRole('cashier');
        $availableProduct = $this->productWithStock(5, 'POS-001');
        $shortProduct = $this->productWithStock(0, 'POS-002');

        $this->actingAs($cashier)->from(route('sales.create'))->post(route('sales.store'), [
            'checkout_token' => '7087e9ef-44e1-484a-8c68-4f83037f5d01',
            'payment_method' => 'cash',
            'amount_tendered' => '300.00',
            'items' => [
                ['product_id' => $availableProduct->id, 'quantity' => '2'],
                ['product_id' => $shortProduct->id, 'quantity' => '1'],
            ],
        ])->assertRedirect(route('sales.create'))
            ->assertSessionHasErrors('items.1.quantity');

        $this->assertSame(0, Sale::query()->count());
        $this->assertSame(0, SaleItem::query()->count());
        $this->assertSame(0, Payment::query()->count());
        $this->assertSame('5.000', $availableProduct->fresh()->stock_on_hand);
        $this->assertSame('0.000', $shortProduct->fresh()->stock_on_hand);
        $this->assertSame(2, InventoryMovement::query()->count());
    }

    public function test_insufficient_cash_does_not_save_a_sale_or_deduct_stock(): void
    {
        $cashier = $this->userWithRole('cashier');
        $product = $this->productWithStock(5);

        $this->actingAs($cashier)->postJson(route('sales.store'), [
            'checkout_token' => '59ec653e-8eb9-41b8-8ea4-6f51f68a0104',
            'payment_method' => 'cash',
            'amount_tendered' => '149.99',
            'items' => [['product_id' => $product->id, 'quantity' => '1']],
        ])->assertUnprocessable()->assertJsonValidationErrors('amount_tendered');

        $this->assertDatabaseEmpty('sales');
        $this->assertDatabaseEmpty('sale_items');
        $this->assertDatabaseEmpty('payments');
        $this->assertSame('5.000', $product->fresh()->stock_on_hand);
    }

    public function test_non_cash_payment_cannot_record_more_than_the_sale_total(): void
    {
        $cashier = $this->userWithRole('cashier');
        $product = $this->productWithStock(5);

        $this->actingAs($cashier)->from(route('sales.create'))->post(route('sales.store'), [
            'checkout_token' => '59ec653e-8eb9-41b8-8ea4-6f51f68a0204',
            'payment_method' => 'card',
            'reference_number' => 'AUTH-123',
            'amount_tendered' => '151.00',
            'items' => [
                ['product_id' => $product->id, 'quantity' => '1'],
            ],
        ])->assertRedirect(route('sales.create'))
            ->assertSessionHasErrors('amount_tendered');

        $this->assertSame(0, Sale::query()->count());
        $this->assertSame('5.000', $product->fresh()->stock_on_hand);
    }

    public function test_admin_can_combine_discount_types_and_record_a_split_payment_then_refund(): void
    {
        $admin = $this->userWithRole('administrator');
        $first = $this->productWithStock(5);
        $second = $this->productWithStock(4, 'POS-SECOND');

        $this->actingAs($admin)->postJson(route('sales.store'), [
            'checkout_token' => (string) Str::uuid(),
            'payment_method' => 'split', 'reference_number' => 'GC-101',
            'amount_tendered' => '200.00', 'wallet_amount' => '100.00',
            'discount_type' => 'fixed', 'discount_value' => '10',
            'items' => [
                ['product_id' => $first->id, 'quantity' => 1, 'discount_type' => 'percent', 'discount_value' => '10'],
                ['product_id' => $second->id, 'quantity' => 1],
            ],
        ])->assertOk()->assertJsonStructure(['receipt_url']);
        $sale = Sale::query()->sole();
        $this->assertSame('275.00', $sale->total);
        $this->assertSame('25.00', $sale->discount_amount);
        $this->assertSame('25.00', $sale->change_amount);
        $this->assertDatabaseHas('payments', ['sale_id' => $sale->id, 'method' => 'cash', 'amount' => 175]);
        $this->assertDatabaseHas('payments', ['sale_id' => $sale->id, 'method' => 'mobile_wallet', 'amount' => 100, 'reference_number' => 'GC-101']);
        $this->assertSame('4.000', $first->fresh()->stock_on_hand);
        $this->assertSame('3.000', $second->fresh()->stock_on_hand);
        $this->actingAs($admin)->get(route('sales.show', $sale))
            ->assertOk()
            ->assertSee('Return these items to sellable stock')
            ->assertSee('Only check products that were inspected and approved as sellable.');

        $this->actingAs($this->userWithRole('cashier'))->post(route('sales.reverse', $sale), ['action' => 'refund', 'reason' => 'Returned'])->assertForbidden();
        $this->actingAs($admin)->post(route('sales.reverse', $sale), [
            'action' => 'refund',
            'reason' => 'Returned; first product approved as sellable.',
            'restock_product_ids' => [$first->id],
        ])
            ->assertRedirect(route('sales.show', $sale));
        $this->assertSame('refunded', $sale->fresh()->status);
        $this->assertSame('5.000', $first->fresh()->stock_on_hand);
        $this->assertSame('3.000', $second->fresh()->stock_on_hand);
        $this->assertDatabaseHas('inventory_movements', [
            'reference_type' => Sale::class,
            'reference_id' => $sale->id,
            'product_id' => $first->id,
            'movement_type' => 'sale_return',
            'quantity' => 1,
        ]);
        $this->assertDatabaseMissing('inventory_movements', [
            'reference_type' => Sale::class,
            'reference_id' => $sale->id,
            'product_id' => $second->id,
            'movement_type' => 'sale_return',
        ]);
        $this->assertDatabaseMissing('payments', ['sale_id' => $sale->id, 'status' => 'completed']);
        $this->get(route('finance.refunds'))
            ->assertRedirect(route('finance.transactions', ['type' => 'refund']));
        $this->get(route('finance.transactions', ['type' => 'refund']))
            ->assertOk()->assertSee($sale->sale_number);
        Cache::flush();
        $salesReport = $this->getJson(route('reports.sales.data'))->assertOk();
        $salesReport->assertJsonPath('salesTotal', 0);
        $financeOverview = $this->getJson(route('finance.overview.data'))->assertOk();
        $financeOverview->assertJsonPath('revenue', 0)->assertJsonPath('cogs', 100);
    }

    public function test_cashier_cannot_issue_custom_discounts_and_pwd_applies_only_to_eligible_items(): void
    {
        $cashier = $this->userWithRole('cashier');
        $eligible = $this->productWithStock(5);
        $ordinary = $this->productWithStock(4, 'ORDINARY');
        config(['pos.statutory_eligible_skus' => [$eligible->sku]]);
        $eligible->update(['selling_price' => 112]);
        $payload = [
            'checkout_token' => (string) Str::uuid(),
            'payment_method' => 'cash', 'amount_tendered' => '250.00',
            'items' => [['product_id' => $eligible->id, 'quantity' => 1], ['product_id' => $ordinary->id, 'quantity' => 1]],
        ];
        $this->actingAs($cashier)->postJson(route('sales.store'), $payload + ['discount_type' => 'fixed', 'discount_value' => 5])
            ->assertForbidden();
        $this->postJson(route('sales.store'), $payload + ['discount_program' => 'pwd'])->assertUnprocessable()->assertJsonValidationErrors('discount_id');
        $this->postJson(route('sales.store'), $payload + ['discount_program' => 'pwd', 'discount_id' => 'DEMO-ID-123'])
            ->assertOk();
        $sale = Sale::query()->sole();
        $this->assertSame('230.00', $sale->total);
        $this->assertSame('16.07', $sale->tax_amount);
        $this->assertSame('20.00', $sale->discount_amount);
        $this->assertSame(1, $sale->items()->where('vat_exempt', true)->count());
        $this->assertStringNotContainsString('DEMO-ID-123', $sale->getRawOriginal('discount_credential'));
    }

    public function test_hr_staff_cannot_access_pos_checkout(): void
    {
        $hrStaff = $this->userWithRole('hr_staff');

        $this->actingAs($hrStaff)->get(route('sales.create'))->assertForbidden();
    }

    private function userWithRole(string $roleName): User
    {
        $user = User::factory()->create();
        $role = Role::query()->where('name', $roleName)->firstOrFail();
        $user->roles()->attach($role);

        return $user;
    }

    private function productWithStock(float $quantity, string $sku = 'POS-TEST'): Product
    {
        $product = Product::query()->create([
            'unit_id' => Unit::query()->where('abbreviation', 'pc')->value('id'),
            'sku' => $sku,
            'name' => 'POS test product',
            'purchase_price' => 100,
            'selling_price' => 150,
            'stock_on_hand' => $quantity,
            'reorder_level' => 1,
            'tracks_inventory' => true,
            'is_active' => true,
        ]);

        InventoryMovement::query()->create([
            'product_id' => $product->id,
            'movement_type' => 'opening_balance',
            'quantity' => $quantity,
            'unit_cost' => 100,
            'notes' => 'Test stock.',
        ]);
        InventoryBalance::query()->create([
            'location_id' => WarehouseLocation::query()->where('location_type', WarehouseLocation::TYPE_STORE)->value('id'),
            'product_id' => $product->id,
            'quantity' => $quantity,
        ]);

        return $product;
    }
}
