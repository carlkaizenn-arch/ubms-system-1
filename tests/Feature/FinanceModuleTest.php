<?php

namespace Tests\Feature;

use App\Models\Expense;
use App\Models\Payment;
use App\Models\Permission;
use App\Models\PurchaseOrder;
use App\Models\Role;
use App\Models\Sale;
use App\Models\SaleItem;
use App\Models\Supplier;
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
            ->assertJsonPath('cogs', 200)
            ->assertJsonPath('gross_profit', 300)
            ->assertJsonPath('operating_expenses', 50)
            ->assertJsonPath('net_profit', 250);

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
            ->assertJsonPath('net_profit', 225);

        $this->get(route('finance.overview', $filters))
            ->assertOk()
            ->assertSee('FIN-SALE-001')
            ->assertSee('FIN-EXP-001')
            ->assertSee('Coming soon')
            ->assertSee('open', false);
    }

    public function test_finance_sections_render_with_active_navigation_and_empty_states(): void
    {
        $administrator = $this->userWithRole('administrator');
        $this->actingAs($administrator);
        $routes = [
            'finance.overview',
            'finance.sales-revenue',
            'finance.purchases-payables',
            'finance.expenses',
            'finance.cash-advances.index',
            'finance.refunds',
            'finance.payments',
            'finance.reports',
        ];

        foreach ($routes as $routeName) {
            $this->get(route($routeName))
                ->assertOk()
                ->assertSee('class="finance-page"', false)
                ->assertSee('finance-nav-group', false)
                ->assertSee('aria-current="page"', false);
        }

        $this->get(route('finance.refunds'))
            ->assertOk()
            ->assertSee('No POS refunds have been recorded.');

        $this->get(route('finance.payments'))
            ->assertOk()
            ->assertSee('CUSTOMER RECEIVABLES')
            ->assertSee('SUPPLIER PAYMENTS')
            ->assertSee('Coming soon');
    }

    public function test_finance_sidebar_lists_separate_links_with_icons_in_the_expected_order(): void
    {
        $administrator = $this->userWithRole('administrator');
        $financeLinks = [
            'finance.overview' => 'Receivables',
            'finance.purchases-payables' => 'Payables',
            'finance.expenses' => 'Expenses',
            'finance.sales-revenue' => 'Sales revenue',
            'finance.payments' => 'Payments',
            'finance.refunds' => 'Refunds',
            'finance.cash-advances.index' => 'Cash advances',
            'finance.reports' => 'Finance reports',
        ];

        $response = $this->actingAs($administrator)->get(route('dashboard'))->assertOk();
        $html = (string) $response->getContent();
        $financeNavStart = strpos($html, '<nav class="finance-subnav" aria-label="Finance navigation">');
        $financeNavEnd = strpos($html, '</nav>', $financeNavStart);
        $financeNav = substr($html, $financeNavStart, $financeNavEnd - $financeNavStart);
        $positions = [];

        foreach ($financeLinks as $routeName => $label) {
            $response->assertSee('href="'.route($routeName).'"', false);
            $response->assertSee($label);
            $position = strpos($financeNav, '<span class="finance-subnav-label">'.e($label).'</span>');
            $positions[] = $position;
        }

        $sortedPositions = $positions;
        sort($sortedPositions);

        $this->assertSame(8, count(array_filter($positions, 'is_int')));
        $this->assertSame($sortedPositions, $positions);
        $this->assertSame(11, substr_count($financeNav, 'class="finance-subnav-icon"'));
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
            ->assertOk()
            ->assertSee('FIN-SALE-002')
            ->assertSee('₱300.00');

        $this->get(route('finance.purchases-payables', $filters))
            ->assertOk()
            ->assertSee('FIN-PO-001')
            ->assertSee('Finance Supplier')
            ->assertSee('Received inventory, supplier settlements, and balances from the purchasing subledger.')
            ->assertSee('Supplier payables outstanding');

        $this->get(route('finance.overview', $filters))
            ->assertOk()
            ->assertSee('FIN-PO-001');

        $this->get(route('finance.payments', $filters))
            ->assertOk()
            ->assertSee('FIN-SALE-002')
            ->assertSee('₱330.00')
            ->assertSee('Cash');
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
