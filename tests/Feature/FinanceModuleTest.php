<?php

namespace Tests\Feature;

use App\Models\Expense;
use App\Models\InventoryMovement;
use App\Models\Payment;
use App\Models\Permission;
use App\Models\Product;
use App\Models\PurchaseOrder;
use App\Models\Role;
use App\Models\Sale;
use App\Models\SaleItem;
use App\Models\Supplier;
use App\Models\Unit;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class FinanceModuleTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed();
    }

    public function test_administrator_sees_live_finance_totals_for_the_business_day(): void
    {
        config(['app.business_timezone' => 'Asia/Manila']);
        $this->travelTo(CarbonImmutable::parse('2026-03-10 12:00:00', 'Asia/Manila'));
        $administrator = $this->userWithRole('administrator');
        $cashier = $this->userWithRole('cashier');
        $sale = $this->sale($cashier, 'FIN-SALE-001', 'completed', '2026-03-09 16:30:00', 500, 550);
        SaleItem::query()->create([
            'sale_id' => $sale->id,
            'item_type' => 'product',
            'description' => 'Finance test product',
            'quantity' => 2,
            'unit_price' => 275,
            'unit_cost' => 100,
            'line_total' => 550,
        ]);
        Expense::query()->create([
            'expense_number' => 'FIN-EXP-001',
            'category' => 'Utilities',
            'description' => 'Monthly utility bill',
            'amount' => 50,
            'incurred_on' => '2026-03-10',
            'status' => 'approved',
            'recorded_by' => $administrator->id,
        ]);

        $filters = [
            'period' => 'custom',
            'from' => '2026-03-10',
            'to' => '2026-03-10',
        ];
        $url = route('finance.overview.data', $filters);

        $this->actingAs($administrator)->getJson($url)
            ->assertOk()
            ->assertHeader('Cache-Control', 'no-store, private')
            ->assertJsonPath('revenue', 500)
            ->assertJsonPath('vat', 50)
            ->assertJsonPath('refunds', 0)
            ->assertJsonPath('cogs', 200)
            ->assertJsonPath('gross_profit', 300)
            ->assertJsonPath('operating_expenses', 50)
            ->assertJsonPath('net_profit', 250)
            ->assertJsonPath('charts.revenue.0', 500)
            ->assertJsonPath('charts.cogs.0', 200)
            ->assertJsonPath('charts.expenses.0', 50)
            ->assertJsonPath('charts.total_costs.0', 250)
            ->assertJsonPath('charts.net_profit.0', 250)
            ->assertJsonPath('charts.has_data', true);

        Expense::query()->create([
            'expense_number' => 'FIN-EXP-002',
            'category' => 'Supplies',
            'description' => 'Office supplies',
            'amount' => 25,
            'incurred_on' => '2026-03-10',
            'status' => 'approved',
            'recorded_by' => $administrator->id,
        ]);

        $this->getJson($url)
            ->assertOk()
            ->assertJsonPath('operating_expenses', 75)
            ->assertJsonPath('net_profit', 225)
            ->assertJsonPath('charts.expenses.0', 75)
            ->assertJsonPath('charts.net_profit.0', 225);

        $this->get(route('finance.overview', $filters))
            ->assertOk()
            ->assertSee('FIN-SALE-001')
            ->assertSee('FIN-EXP-001')
            ->assertSee('Revenue vs. Total Costs')
            ->assertSee('open', false);
    }

    public function test_finance_charts_return_empty_state_and_period_specific_buckets(): void
    {
        config(['app.business_timezone' => 'Asia/Manila']);
        $this->travelTo(CarbonImmutable::parse('2026-03-10 12:00:00', 'Asia/Manila'));
        $administrator = $this->userWithRole('administrator');

        $this->actingAs($administrator)->getJson(route('finance.overview.data', ['period' => 'today']))
            ->assertOk()
            ->assertJsonPath('charts.has_data', false)
            ->assertJsonCount(24, 'charts.labels');

        $this->getJson(route('finance.overview.data', ['period' => 'year']))
            ->assertOk()
            ->assertJsonPath('charts.has_data', false)
            ->assertJsonPath('charts.labels.0', 'Jan 2026')
            ->assertJsonPath('charts.labels.2', 'Mar 2026');
    }

    public function test_finance_sections_render_with_active_navigation_and_empty_states(): void
    {
        $administrator = $this->userWithRole('administrator');
        $this->actingAs($administrator);
        $routes = [
            'finance.overview',
            'finance.transactions',
            'finance.expenses',
            'finance.reports',
        ];

        foreach ($routes as $routeName) {
            $this->get(route($routeName))
                ->assertOk()
                ->assertSee('class="finance-page"', false)
                ->assertSee('finance-nav-group', false)
                ->assertSee('aria-current="page"', false);
        }

        $this->get(route('finance.purchases-payables', ['tab' => 'receivables']))
            ->assertOk()
            ->assertSee('Open service orders')
            ->assertSee('Released cash advances');

        $this->get(route('finance.purchases-payables', ['tab' => 'payables']))
            ->assertOk()
            ->assertSee('Supplier payables outstanding');

        $this->get(route('finance.sales-revenue'))->assertRedirect(route('finance.transactions', ['type' => 'sale']));
        $this->get(route('finance.payments'))->assertRedirect(route('finance.transactions', ['type' => 'payment']));
        $this->get(route('finance.refunds'))->assertRedirect(route('finance.transactions', ['type' => 'refund']));
    }

    public function test_finance_sidebar_lists_separate_links_with_icons_in_the_expected_order(): void
    {
        $administrator = $this->userWithRole('administrator');
        $financeLinks = [
            ['route' => 'finance.overview', 'parameters' => [], 'label' => 'Overview'],
            ['route' => 'finance.transactions', 'parameters' => [], 'label' => 'Transactions'],
            ['route' => 'finance.purchases-payables', 'parameters' => ['tab' => 'receivables'], 'label' => 'Receivables & Payables'],
            ['route' => 'finance.expenses', 'parameters' => [], 'label' => 'Expenses'],
            ['route' => 'finance.reports', 'parameters' => [], 'label' => 'Finance reports'],
        ];

        $response = $this->actingAs($administrator)->get(route('dashboard'))->assertOk();
        $html = (string) $response->getContent();
        $financeNavStart = strpos($html, '<nav class="finance-subnav" aria-label="Finance navigation">');
        $financeNavEnd = strpos($html, '</nav>', $financeNavStart);
        $financeNav = substr($html, $financeNavStart, $financeNavEnd - $financeNavStart);
        $positions = [];

        foreach ($financeLinks as $link) {
            $response->assertSee('href="'.route($link['route'], $link['parameters']).'"', false);
            $response->assertSee($link['label']);
            $position = strpos($financeNav, '<span class="finance-subnav-label">'.e($link['label']).'</span>');
            $positions[] = $position;
        }

        $sortedPositions = $positions;
        sort($sortedPositions);

        $this->assertSame(5, count(array_filter($positions, 'is_int')));
        $this->assertSame($sortedPositions, $positions);
        $this->assertSame(5, substr_count($financeNav, 'class="finance-subnav-icon"'));
        $response->assertSee('<details class="finance-nav-group"', false);
    }

    public function test_cashier_cannot_see_or_open_finance_pages_or_create_expenses(): void
    {
        $cashier = $this->userWithRole('cashier');
        $this->actingAs($cashier)->get(route('dashboard'))
            ->assertOk()
            ->assertDontSee('Finance');

        foreach ([
            'finance.overview',
            'finance.transactions',
            'finance.sales-revenue',
            'finance.purchases-payables',
            'finance.expenses',
            'finance.cash-advances.index',
            'finance.refunds',
            'finance.payments',
            'finance.reports',
        ] as $routeName) {
            $this->get(route($routeName))->assertForbidden();
        }

        $this->post(route('finance.expenses.store'), [
            'category' => 'Utilities',
            'description' => 'Unauthorized expense',
            'amount' => '25.00',
            'incurred_on' => '2026-03-10',
        ])->assertForbidden();

        $this->assertDatabaseCount('expenses', 0);
    }

    public function test_hr_staff_keeps_finance_read_access_without_a_finance_sidebar_section(): void
    {
        $hrStaff = $this->userWithRole('hr_staff');

        $this->actingAs($hrStaff)->get(route('dashboard'))
            ->assertOk()
            ->assertDontSee('data-sidebar-section="finance"', false);

        $this->get(route('finance.overview'))->assertOk();
        $this->get(route('finance.expenses.create'))->assertForbidden();
        $this->post(route('finance.expenses.store'), [
            'category' => 'Utilities',
            'description' => 'Unauthorized HR expense',
            'amount' => '25.00',
            'incurred_on' => '2026-03-10',
        ])->assertForbidden();

        $this->assertDatabaseCount('expenses', 0);
    }

    public function test_finance_permission_migration_adds_grants_without_replacing_other_permissions(): void
    {
        $administrator = $this->userWithRole('administrator');
        $hrStaff = $this->userWithRole('hr_staff');
        $financePermissionIds = Permission::query()
            ->whereIn('name', ['finance.view', 'finance.manage'])
            ->pluck('id');
        $administratorRole = Role::query()->where('name', 'administrator')->firstOrFail();
        $hrRole = Role::query()->where('name', 'hr_staff')->firstOrFail();

        $administratorRole->permissions()->detach($financePermissionIds);
        $hrRole->permissions()->detach($financePermissionIds);

        $migration = require database_path(
            'migrations/2026_12_12_022621_add_finance_permissions_to_administrator_and_hr_staff.php',
        );
        $migration->up();
        $migration->up();

        $this->assertTrue($administrator->fresh()->hasPermission('finance.view'));
        $this->assertTrue($administrator->fresh()->hasPermission('finance.manage'));
        $this->assertTrue($hrStaff->fresh()->hasPermission('finance.view'));
        $this->assertFalse($hrStaff->fresh()->hasPermission('finance.manage'));
        $this->assertTrue($hrRole->fresh()->permissions->contains('name', 'payroll.view'));
    }

    public function test_finance_viewer_cannot_manage_expenses(): void
    {
        $financeRole = Role::query()->create([
            'name' => 'finance_viewer',
            'label' => 'Finance Viewer',
            'is_system' => false,
        ]);
        $financeRole->permissions()->attach(
            Permission::query()->where('name', 'finance.view')->firstOrFail(),
        );
        $viewer = User::factory()->create();
        $viewer->roles()->attach($financeRole);

        $this->actingAs($viewer)->get(route('finance.expenses'))
            ->assertOk()
            ->assertDontSee('Record expense');

        $this->get(route('finance.expenses.create'))->assertForbidden();
        $this->assertDatabaseCount('expenses', 0);
    }

    public function test_administrator_can_create_update_and_void_expenses_with_audit_history(): void
    {
        $administrator = $this->userWithRole('administrator');
        $expenseInput = [
            'category' => 'Utilities',
            'description' => 'Water and electricity',
            'amount' => '125.50',
            'incurred_on' => '2026-03-10',
            'supplier_name' => 'Manila Utility Co.',
        ];

        $this->actingAs($administrator)->post(route('finance.expenses.store'), $expenseInput)
            ->assertRedirect(route('finance.expenses'))
            ->assertSessionHas('status');

        $expense = Expense::query()->where('description', $expenseInput['description'])->firstOrFail();
        $this->get(route('finance.expenses', [
            'period' => 'custom',
            'from' => '2026-03-10',
            'to' => '2026-03-10',
        ]))->assertOk()->assertSee($expense->expense_number);
        $this->assertSame('approved', $expense->status);
        $this->assertSame($administrator->id, $expense->recorded_by);
        $this->assertDatabaseHas('activity_logs', [
            'action' => 'finance.expense_created',
            'subject_type' => Expense::class,
            'subject_id' => $expense->id,
        ]);

        $this->put(route('finance.expenses.update', $expense), [
            ...$expenseInput,
            'description' => 'Updated utility bill',
            'amount' => '150.00',
        ])->assertRedirect(route('finance.expenses'));

        $this->assertSame('Updated utility bill', $expense->fresh()->description);
        $this->assertSame('150.00', $expense->fresh()->amount);
        $this->assertDatabaseHas('activity_logs', [
            'action' => 'finance.expense_updated',
            'subject_id' => $expense->id,
        ]);

        $this->delete(route('finance.expenses.destroy', $expense))
            ->assertRedirect(route('finance.expenses'));

        $this->assertSame('voided', $expense->fresh()->status);
        $this->assertDatabaseHas('activity_logs', [
            'action' => 'finance.expense_voided',
            'subject_id' => $expense->id,
        ]);
    }

    public function test_expense_validation_rejects_nonpositive_amount_and_user_controlled_fields(): void
    {
        $administrator = $this->userWithRole('administrator');

        $this->actingAs($administrator)->from(route('finance.expenses.create'))
            ->post(route('finance.expenses.store'), [
                'category' => 'Utilities',
                'description' => 'Invalid expense',
                'amount' => '0.00',
                'incurred_on' => '2026-03-10',
                'status' => 'approved',
            ])
            ->assertSessionHasErrors(['amount', 'status']);

        $this->assertDatabaseCount('expenses', 0);
        $this->assertDatabaseCount('activity_logs', 0);
    }

    public function test_sales_purchases_and_customer_payments_read_existing_module_records(): void
    {
        config(['app.business_timezone' => 'Asia/Manila']);
        $administrator = $this->userWithRole('administrator');
        $cashier = $this->userWithRole('cashier');
        $sale = $this->sale($cashier, 'FIN-SALE-002', 'completed', '2026-03-10 02:00:00', 300, 330);
        Payment::query()->create([
            'sale_id' => $sale->id,
            'method' => 'cash',
            'amount' => 330,
            'status' => 'completed',
            'paid_at' => '2026-03-10 02:00:00',
        ]);
        $supplier = Supplier::query()->create([
            'supplier_code' => 'FIN-SUP-001',
            'name' => 'Finance Supplier',
            'is_active' => true,
        ]);
        PurchaseOrder::query()->create([
            'order_number' => 'FIN-PO-001',
            'supplier_id' => $supplier->id,
            'ordered_by' => $administrator->id,
            'status' => 'received',
            'ordered_at' => '2026-03-10',
            'subtotal' => 200,
            'tax_amount' => 0,
            'total' => 200,
        ]);
        $filters = [
            'period' => 'custom',
            'from' => '2026-03-10',
            'to' => '2026-03-10',
        ];

        $this->actingAs($administrator)->get(route('finance.sales-revenue', $filters))
            ->assertRedirect(route('finance.transactions', [...$filters, 'type' => 'sale']));

        $this->get(route('finance.transactions', [...$filters, 'type' => 'sale']))
            ->assertOk()
            ->assertSee('FIN-SALE-002')
            ->assertSee('₱330.00');

        $this->get(route('finance.purchases-payables', $filters))
            ->assertOk()
            ->assertSee('FIN-PO-001')
            ->assertSee('Finance Supplier')
            ->assertSee('Purchase orders are not operating expenses.')
            ->assertSee('Supplier payables outstanding');

        $this->get(route('finance.overview', $filters))
            ->assertOk()
            ->assertSee('FIN-PO-001');

        $this->get(route('finance.payments', $filters))
            ->assertRedirect(route('finance.transactions', [...$filters, 'type' => 'payment']));

        $this->get(route('finance.transactions', [...$filters, 'type' => 'payment']))
            ->assertOk()
            ->assertSee('FIN-SALE-002')
            ->assertSee('₱330.00')
            ->assertSee('Cash');
    }

    public function test_transactions_show_refunds_as_negative_events_and_reports_reverse_vat_and_returned_costs(): void
    {
        config(['app.business_timezone' => 'Asia/Manila']);
        $this->travelTo(CarbonImmutable::parse('2026-03-10 12:00:00', 'Asia/Manila'));
        $administrator = $this->userWithRole('administrator');
        $cashier = $this->userWithRole('cashier');
        $product = Product::query()->create([
            'unit_id' => Unit::query()->where('abbreviation', 'pc')->value('id'),
            'sku' => 'FIN-RETURN-001',
            'name' => 'Returned finance item',
            'purchase_price' => 25,
            'selling_price' => 55,
            'stock_on_hand' => 0,
            'reorder_level' => 0,
            'tracks_inventory' => true,
            'is_active' => true,
        ]);
        $sale = $this->sale($cashier, 'FIN-REFUND-001', 'refunded', '2026-03-09 16:30:00', 100, 110);
        $sale->update(['voided_at' => '2026-03-10 04:00:00', 'payment_status' => 'refunded']);
        SaleItem::query()->create([
            'sale_id' => $sale->id,
            'item_type' => 'product',
            'product_id' => $product->id,
            'description' => $product->name,
            'quantity' => 2,
            'unit_price' => 55,
            'unit_cost' => 25,
            'line_total' => 110,
        ]);
        Payment::query()->create([
            'sale_id' => $sale->id,
            'method' => 'cash',
            'amount' => 110,
            'status' => 'refunded',
            'paid_at' => '2026-03-09 16:30:00',
        ]);
        InventoryMovement::query()->create([
            'product_id' => $product->id,
            'movement_type' => 'sale_return',
            'quantity' => 2,
            'unit_cost' => 25,
            'reference_type' => Sale::class,
            'reference_id' => $sale->id,
            'performed_by' => $administrator->id,
        ]);
        $filters = ['period' => 'custom', 'from' => '2026-03-10', 'to' => '2026-03-10'];

        $this->actingAs($administrator)->get(route('finance.transactions', [...$filters, 'type' => 'refund']))
            ->assertOk()
            ->assertSee('FIN-REFUND-001')
            ->assertSee('−₱110.00')
            ->assertSee('Full POS refund');
        $this->get(route('finance.transactions.show', ['type' => 'refund', 'sale' => $sale->id]))
            ->assertOk()
            ->assertSee('Returned finance item')
            ->assertSee('PAYMENT HISTORY');
        $this->getJson(route('finance.overview.data', $filters))
            ->assertOk()
            ->assertJsonPath('revenue', 0)
            ->assertJsonPath('vat', 0)
            ->assertJsonPath('refunds', 110)
            ->assertJsonPath('cogs', 0)
            ->assertJsonPath('net_profit', 0);
    }

    private function sale(
        User $cashier,
        string $number,
        string $status,
        string $completedAt,
        int $subtotal,
        int $total,
    ): Sale {
        return Sale::query()->create([
            'sale_number' => $number,
            'cashier_id' => $cashier->id,
            'status' => $status,
            'subtotal' => $subtotal,
            'discount_amount' => 0,
            'tax_amount' => $total - $subtotal,
            'total' => $total,
            'payment_status' => 'paid',
            'completed_at' => $completedAt,
        ]);
    }

    private function userWithRole(string $roleName): User
    {
        $user = User::factory()->create();
        $user->roles()->attach(Role::query()->where('name', $roleName)->firstOrFail());

        return $user;
    }
}
