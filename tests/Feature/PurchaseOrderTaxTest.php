<?php

namespace Tests\Feature;

use App\Models\Product;
use App\Models\PurchaseOrder;
use App\Models\Role;
use App\Models\Supplier;
use App\Models\SystemSetting;
use App\Models\Unit;
use App\Models\User;
use App\Services\Purchasing\PurchaseTaxCalculator;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class PurchaseOrderTaxTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed();
    }

    public function test_exclusive_vat_with_line_and_order_discounts_is_calculated_and_saved_per_line(): void
    {
        $administrator = $this->userWithRole('administrator');
        $supplier = $this->vatSupplier();
        $product = $this->product('VAT-EXCLUSIVE');

        $this->actingAs($administrator)->post(route('purchasing.orders.store'), [
            'supplier_id' => $supplier->id,
            'tax_type' => 'vat_exclusive',
            'discount_amount' => '100.00',
            'items' => [[
                'product_id' => $product->id, 'quantity' => '1', 'unit_cost' => '10000.00',
                'discount_amount' => '200.00',
            ]],
        ])->assertRedirect();

        $order = PurchaseOrder::query()->firstOrFail();
        $item = $order->items()->firstOrFail();
        $this->assertSame('10000.00', $order->subtotal);
        $this->assertSame('300.00', $order->discount_amount);
        $this->assertSame('1164.00', $order->tax_amount);
        $this->assertSame('10864.00', $order->total);
        $this->assertSame('9700.00', $item->net_amount);
        $this->assertSame('1164.00', $item->tax_amount);
        $this->assertSame('10864.00', $item->total_amount);
        $this->assertSame('12.00', $item->tax_rate);
    }

    public function test_supplier_tax_type_controls_default_exclusive_and_inclusive_vat(): void
    {
        $administrator = $this->userWithRole('administrator');
        $supplier = $this->vatSupplier();
        $product = $this->product('AUTO-TAX');

        $this->actingAs($administrator)->post(route('purchasing.orders.store'), [
            'supplier_id' => $supplier->id,
            'tax_type' => 'vat_exclusive',
            'items' => [['product_id' => $product->id, 'quantity' => '1', 'unit_cost' => '100.00']],
        ])->assertRedirect();

        $exclusive = PurchaseOrder::query()->latest('id')->firstOrFail();
        $this->assertSame('12.00', $exclusive->tax_amount);
        $this->assertSame('112.00', $exclusive->total);

        $this->actingAs($administrator)->post(route('purchasing.orders.store'), [
            'supplier_id' => $supplier->id,
            'tax_type' => 'vat_inclusive',
            'items' => [['product_id' => $product->id, 'quantity' => '1', 'unit_cost' => '112.00']],
        ])->assertRedirect();

        $inclusive = PurchaseOrder::query()->latest('id')->firstOrFail();
        $this->assertSame('12.00', $inclusive->tax_amount);
        $this->assertSame('112.00', $inclusive->total);

        $this->actingAs($administrator)->post(route('purchasing.orders.store'), [
            'supplier_id' => $this->nonVatSupplier()->id,
            'tax_type' => 'non_vat',
            'items' => [['product_id' => $product->id, 'quantity' => '1', 'unit_cost' => '100.00']],
        ])->assertRedirect();

        $nonVat = PurchaseOrder::query()->latest('id')->firstOrFail();
        $this->assertSame('0.00', $nonVat->tax_amount);
        $this->assertSame('100.00', $nonVat->total);
    }

    public function test_vat_exempt_and_zero_rated_types_keep_distinct_purchase_bases(): void
    {
        $administrator = $this->userWithRole('administrator');
        $supplier = $this->vatSupplier();
        $exemptProduct = $this->product('VAT-EXEMPT-TYPE');
        $zeroProduct = $this->product('ZERO-RATED-TYPE');

        $this->actingAs($administrator)->post(route('purchasing.orders.store'), [
            'supplier_id' => $supplier->id,
            'tax_type' => 'vat_exempt',
            'items' => [['product_id' => $exemptProduct->id, 'quantity' => '1', 'unit_cost' => '50.00']],
        ])->assertRedirect();
        $exempt = PurchaseOrder::query()->latest('id')->firstOrFail();
        $this->assertSame('50.00', $exempt->vat_exempt_amount);
        $this->assertSame('0.00', $exempt->tax_amount);
        $this->assertSame('50.00', $exempt->total);

        $this->actingAs($administrator)->post(route('purchasing.orders.store'), [
            'supplier_id' => $supplier->id,
            'tax_type' => 'zero_rated',
            'items' => [['product_id' => $zeroProduct->id, 'quantity' => '1', 'unit_cost' => '100.00']],
        ])->assertRedirect();
        $zeroRated = PurchaseOrder::query()->latest('id')->firstOrFail();
        $this->assertSame('100.00', $zeroRated->zero_rated_amount);
        $this->assertSame('0.00', $zeroRated->tax_amount);
        $this->assertSame('100.00', $zeroRated->total);
    }

    public function test_purchase_tax_type_can_be_selected_independently_of_supplier_default(): void
    {
        $administrator = $this->userWithRole('administrator');
        $supplier = $this->nonVatSupplier();
        $product = $this->product('SELECTABLE-TAX-TYPE');
        $cases = [
            'non_vat' => ['cost' => '100.00', 'tax' => '0.00', 'total' => '100.00'],
            'vat_inclusive' => ['cost' => '112.00', 'tax' => '12.00', 'total' => '112.00'],
            'vat_exclusive' => ['cost' => '100.00', 'tax' => '12.00', 'total' => '112.00'],
            'vat_exempt' => ['cost' => '100.00', 'tax' => '0.00', 'total' => '100.00'],
            'zero_rated' => ['cost' => '100.00', 'tax' => '0.00', 'total' => '100.00'],
        ];

        foreach ($cases as $taxType => $amounts) {
            $this->actingAs($administrator)->post(route('purchasing.orders.store'), [
                'supplier_id' => $supplier->id,
                'tax_type' => $taxType,
                'items' => [['product_id' => $product->id, 'quantity' => '1', 'unit_cost' => $amounts['cost']]],
            ])->assertRedirect();

            $order = PurchaseOrder::query()->latest('id')->firstOrFail();
            $this->assertSame($taxType, $order->tax_type);
            $this->assertSame($amounts['tax'], $order->tax_amount);
            $this->assertSame($amounts['total'], $order->total);
            $this->actingAs($administrator)->get(route('purchasing.orders.show', $order))
                ->assertOk()
                ->assertSee(str($taxType)->replace('_', ' ')->title());
        }
    }

    public function test_inclusive_vat_is_extracted_without_adding_vat_twice(): void
    {
        $administrator = $this->userWithRole('administrator');
        $supplier = $this->vatSupplier();
        $product = $this->product('VAT-INCLUSIVE');

        $this->actingAs($administrator)->post(route('purchasing.orders.store'), [
            'supplier_id' => $supplier->id,
            'tax_type' => 'vat_inclusive',
            'items' => [[
                'product_id' => $product->id, 'quantity' => '1', 'unit_cost' => '10000.00',
            ]],
        ])->assertRedirect();

        $order = PurchaseOrder::query()->firstOrFail();
        $item = $order->items()->firstOrFail();
        $this->assertSame('8928.57', $item->net_amount);
        $this->assertSame('1071.43', $item->tax_amount);
        $this->assertSame('10000.00', $item->total_amount);
        $this->assertSame('10000.00', $order->total);
    }

    public function test_inclusive_vat_discount_applies_to_the_gross_quoted_price(): void
    {
        $administrator = $this->userWithRole('administrator');
        $supplier = $this->vatSupplier();
        $product = $this->product('VAT-INCLUSIVE-DISCOUNT');

        $this->actingAs($administrator)->post(route('purchasing.orders.store'), [
            'supplier_id' => $supplier->id,
            'tax_type' => 'vat_inclusive',
            'discount_amount' => '12.00',
            'items' => [['product_id' => $product->id, 'quantity' => '1', 'unit_cost' => '112.00']],
        ])->assertRedirect();

        $order = PurchaseOrder::query()->firstOrFail();
        $item = $order->items()->firstOrFail();
        $this->assertSame('100.00', $order->total);
        $this->assertSame('10.71', $order->tax_amount);
        $this->assertSame('89.29', $item->net_amount);
    }

    public function test_mixed_tax_order_totals_and_classification_bases_are_separate(): void
    {
        $administrator = $this->userWithRole('administrator');
        $supplier = $this->vatSupplier();
        $taxable = $this->product('MIX-VAT');
        $exempt = $this->product('MIX-EXEMPT');

        $this->actingAs($administrator)->post(route('purchasing.orders.store'), [
            'supplier_id' => $supplier->id,
            'tax_type' => 'vat_exclusive',
            'items' => [
                ['product_id' => $taxable->id, 'quantity' => '1', 'unit_cost' => '100.00'],
                ['product_id' => $exempt->id, 'quantity' => '1', 'unit_cost' => '50.00', 'tax_classification' => 'vat_exempt'],
            ],
        ])->assertRedirect();

        $order = PurchaseOrder::query()->firstOrFail();
        $this->assertSame('100.00', $order->taxable_amount);
        $this->assertSame('50.00', $order->vat_exempt_amount);
        $this->assertSame('12.00', $order->tax_amount);
        $this->assertSame('162.00', $order->total);
    }

    public function test_invoice_tax_type_can_override_an_unverified_supplier_default(): void
    {
        $administrator = $this->userWithRole('administrator');
        $supplier = $this->nonVatSupplier();
        $product = $this->product('NON-VAT');

        $this->actingAs($administrator)->post(route('purchasing.orders.store'), [
            'supplier_id' => $supplier->id,
            'tax_type' => 'vat_exclusive',
            'items' => [[
                'product_id' => $product->id, 'quantity' => '1', 'unit_cost' => '100.00',
            ]],
        ])->assertRedirect();

        $order = PurchaseOrder::query()->firstOrFail();
        $this->assertSame('vat_exclusive', $order->tax_type);
        $this->assertSame('12.00', $order->tax_amount);
        $this->assertSame('112.00', $order->total);
    }

    public function test_procurement_user_can_select_tax_type_but_cannot_override_item_classification(): void
    {
        $procurementOfficer = $this->userWithRole('procurement_officer');
        $supplier = $this->vatSupplier();
        $product = $this->product('NO-OVERRIDE');

        $this->actingAs($procurementOfficer)->from(route('purchasing.orders.create'))->post(route('purchasing.orders.store'), [
            'supplier_id' => $supplier->id,
            'tax_type' => 'vat_inclusive',
            'items' => [['product_id' => $product->id, 'quantity' => '1', 'unit_cost' => '100.00', 'tax_classification' => 'vat_exempt']],
        ])->assertRedirect(route('purchasing.orders.create'))->assertSessionHasErrors(['items.0.tax_classification']);
    }

    public function test_purchase_order_form_shows_tax_types_without_advanced_tax_controls(): void
    {
        $administrator = $this->userWithRole('administrator');
        $this->vatSupplier();
        $this->product('FORM-TAX');

        $this->actingAs($administrator)->get(route('purchasing.orders.create'))
            ->assertOk()
            ->assertSee('Tax type')
            ->assertSee('VAT Exclusive')
            ->assertSee('VAT Inclusive')
            ->assertSee('VAT Exempt')
            ->assertSee('Zero-Rated')
            ->assertSee('Item tax override')
            ->assertSee('data-quick-supplier-name maxlength="255" required disabled', false)
            ->assertDontSee('Advanced tax settings')
            ->assertDontSee('name="allow_vat"', false)
            ->assertDontSee('Tax rate (%)')
            ->assertDontSee('Unit cost pricing');
    }

    public function test_purchase_order_requires_a_tax_type_on_the_server(): void
    {
        $administrator = $this->userWithRole('administrator');
        $supplier = $this->vatSupplier();
        $product = $this->product('REQUIRED-TAX-TYPE');

        $this->actingAs($administrator)->from(route('purchasing.orders.create'))->post(route('purchasing.orders.store'), [
            'supplier_id' => $supplier->id,
            'items' => [['product_id' => $product->id, 'quantity' => '1', 'unit_cost' => '100.00']],
        ])->assertRedirect(route('purchasing.orders.create'))->assertSessionHasErrors('tax_type');

        $this->assertDatabaseCount('purchase_orders', 0);
    }

    public function test_admin_can_change_the_default_standard_rate_and_audit_it(): void
    {
        $administrator = $this->userWithRole('administrator');
        $payload = [
            'company_name' => 'High-End Retail', 'contact_email' => '', 'contact_phone' => '', 'address' => '',
            'receipt_footer' => '', 'attendance_grace_minutes' => '0', 'purchase_standard_vat_rate' => '11.50',
        ];
        $this->actingAs($administrator)->put(route('admin.settings.update'), $payload)->assertRedirect();

        $this->assertSame(11.5, SystemSetting::purchaseStandardVatRate());
        $this->assertDatabaseHas('system_settings', ['group' => 'tax', 'key' => 'purchase_policy', 'updated_by' => $administrator->id]);
        $this->assertDatabaseHas('activity_logs', ['action' => 'admin.settings_updated', 'user_id' => $administrator->id]);
    }

    public function test_inclusive_return_split_matches_the_saved_purchase_price_treatment(): void
    {
        $amounts = app(PurchaseTaxCalculator::class)->splitReturn(1000000, 1200, true);

        $this->assertSame(892857, $amounts['net_cents']);
        $this->assertSame(107143, $amounts['tax_cents']);
        $this->assertSame(1000000, $amounts['total_cents']);
    }

    private function userWithRole(string $roleName): User
    {
        $user = User::factory()->create();
        $user->roles()->attach(Role::query()->where('name', $roleName)->firstOrFail());

        return $user;
    }

    private function vatSupplier(): Supplier
    {
        return Supplier::query()->create([
            'supplier_code' => 'SUP-VAT-'.fake()->unique()->numerify('#####'),
            'name' => 'VAT Supplier '.fake()->unique()->numerify('#####'),
            'vat_registered' => true, 'default_tax_classification' => 'standard_vat',
            'default_pricing_mode' => 'exclusive', 'is_active' => true,
        ]);
    }

    private function nonVatSupplier(): Supplier
    {
        return Supplier::query()->create([
            'supplier_code' => 'SUP-NV-'.fake()->unique()->numerify('#####'),
            'name' => 'Non-VAT Supplier '.fake()->unique()->numerify('#####'),
            'vat_registered' => false, 'default_tax_classification' => 'non_vat',
            'default_pricing_mode' => 'exclusive', 'is_active' => true,
        ]);
    }

    private function product(string $sku): Product
    {
        return Product::query()->create([
            'unit_id' => Unit::query()->where('abbreviation', 'pc')->value('id'),
            'sku' => $sku, 'name' => 'Product '.$sku, 'purchase_price' => 100,
            'selling_price' => 150, 'stock_on_hand' => 0, 'reorder_level' => 1,
            'tracks_inventory' => true, 'is_active' => true,
        ]);
    }
}
