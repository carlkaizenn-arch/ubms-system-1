<?php

namespace Tests\Feature;

use App\Models\Attendance;
use App\Models\Category;
use App\Models\Customer;
use App\Models\Employee;
use App\Models\Expense;
use App\Models\Product;
use App\Models\PurchaseOrder;
use App\Models\Role;
use App\Models\Sale;
use App\Models\ServiceJob;
use App\Models\Supplier;
use App\Models\Unit;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class DashboardBusinessOverviewTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        $this->seed();
        $this->travelTo(CarbonImmutable::parse('2026-06-17 11:00:00', 'Asia/Manila'));
    }

    public function test_admin_dashboard_has_empty_states_and_rejects_invalid_periods(): void
    {
        $response = $this->actingAs($this->userWithRole('administrator'))->get(route('dashboard'));
        $response->assertOk()
            ->assertSee('Nothing pending in this group.')
            ->assertSee('No completed payments or refunds for this period.')
            ->assertSee('No products sold in this period.')
            ->assertSee('No attendance recorded today.')
            ->assertSee('No completed sales or approved expenses for this period.')
            ->assertSee('No completed sales for this period.');
        preg_match_all('/<label\\b[^>]*data-dashboard-custom[^>]*>/', $response->getContent(), $dateFilters);
        $this->assertCount(2, $dateFilters[0]);
        $this->assertStringContainsString('hidden', $dateFilters[0][0]);
        $this->assertStringContainsString('hidden', $dateFilters[0][1]);
        $this->getJson(route('dashboard', ['period' => 'quarter']))->assertUnprocessable()->assertJsonValidationErrors('period');
    }

    public function test_admin_pending_tasks_link_to_outstanding_records(): void
    {
        $admin = $this->userWithRole('administrator');
        $customer = Customer::query()->create(['customer_number' => 'CUSTOMER-1', 'name' => 'Alex Rivera']);
        $job = ServiceJob::query()->create([
            'job_number' => 'REPAIR-101', 'customer_id' => $customer->id,
            'device_type' => 'Television', 'reported_problem' => 'Power failure', 'status' => 'completed',
        ]);
        $billed = $job->replicate()->fill(['job_number' => 'REPAIR-BILLED']);
        $billed->save();
        $finished = $job->replicate()->fill(['job_number' => 'REPAIR-FINISHED', 'status' => 'service_finished']);
        $finished->save();
        $sale = Sale::query()->create([
            'sale_number' => 'ORDER-102', 'status' => 'pending_payment', 'payment_status' => 'partial',
            'total' => 1500, 'service_job_id' => $billed->id, 'cashier_id' => $admin->id,
        ]);
        $sale->payments()->create(['method' => 'cash', 'amount' => 500, 'status' => 'completed', 'paid_at' => now()]);
        $supplier = Supplier::query()->create(['supplier_code' => 'PARTS', 'name' => 'Metro Parts']);
        $order = PurchaseOrder::query()->create([
            'order_number' => 'PO-201', 'supplier_id' => $supplier->id, 'status' => 'partially_received',
        ]);
        PurchaseOrder::query()->create(['order_number' => 'PO-RECEIVED', 'supplier_id' => $supplier->id, 'status' => 'received']);

        $this->actingAs($admin)->get(route('dashboard'))->assertOk()
            ->assertViewHas('pendingTasks', [
                'Completed jobs without a sales order' => [
                    ['name' => 'REPAIR-FINISHED', 'url' => route('services.show', $finished, false)],
                    ['name' => 'REPAIR-101', 'url' => route('services.show', $job, false)],
                ],
                'Purchase orders awaiting delivery' => [['name' => 'PO-201', 'url' => route('purchasing.orders.show', $order, false)]],
                'Unpaid balances' => [['name' => 'ORDER-102', 'url' => route('sales.show', $sale, false), 'amount' => 1000.0]],
            ])->assertSee('₱1,000.00')->assertDontSee('PO-RECEIVED');
    }

    public function test_date_filter_changes_sales_payments_rankings_and_profit(): void
    {
        $admin = $this->userWithRole('administrator');
        $today = $this->recordSale($admin, 'TODAY', '2026-06-16 16:01:00', 1000, 1120, 'cash', 620);
        $today->payments()->create(['method' => 'mobile_wallet', 'amount' => 500, 'status' => 'completed', 'paid_at' => '2026-06-16 12:00:00']);
        $week = $this->recordSale($admin, 'WEEK', '2026-06-15 03:00:00', 200, 224, 'card', 224);
        $month = $this->recordSale($admin, 'MONTH', '2026-06-08 03:00:00', 300, 336, 'bank_transfer', 336);
        $refund = $this->recordSale($admin, 'REFUND', '2026-05-29 03:00:00', 80, 80, 'card', 80);
        $refund->update(['status' => 'refunded', 'voided_at' => '2026-06-17 01:00:00']);
        $refund->payments()->update(['status' => 'refunded']);

        $unit = Unit::query()->firstOrFail();
        for ($quantity = 1; $quantity <= 6; $quantity++) {
            $product = Product::query()->create(['unit_id' => $unit->id, 'sku' => 'TEST-'.$quantity, 'name' => 'Part '.$quantity]);
            $this->recordItem($today, $product, $quantity);
            if ($quantity === 1) {
                $this->recordItem($week, $product, 12);
            }
            if ($quantity === 2) {
                $this->recordItem($month, $product, 20);
            }
        }
        Expense::query()->create([
            'expense_number' => 'EX-1', 'category' => 'Supplies', 'description' => 'Packing material',
            'amount' => 125, 'incurred_on' => '2026-06-17', 'status' => 'approved',
        ]);

        $this->actingAs($admin)->get(route('dashboard'))->assertOk()
            ->assertViewHas('salesTotal', 1120.0)
            ->assertViewHas('payments', fn (array $rows): bool => array_map('floatval', $rows) === ['card' => -80.0, 'cash' => 620.0, 'mobile_wallet' => 500.0])
            ->assertViewHas('topProducts', fn (array $rows): bool => array_column($rows, 'name') === ['Part 6', 'Part 5', 'Part 4', 'Part 3', 'Part 2'])
            ->assertViewHas('profit.net', 665.0);
        $this->get(route('dashboard', ['period' => 'week']))->assertOk()
            ->assertViewHas('salesTotal', 1344.0)->assertViewHas('profit.net', 745.0)
            ->assertViewHas('payments', fn (array $rows): bool => (float) $rows['card'] === 144.0)
            ->assertViewHas('topProducts.0.name', 'Part 1');
        $this->get(route('dashboard', ['period' => 'month']))->assertOk()
            ->assertViewHas('salesTotal', 1680.0)->assertViewHas('profit.net', 845.0)
            ->assertViewHas('payments', fn (array $rows): bool => (float) $rows['bank_transfer'] === 336.0)
            ->assertViewHas('topProducts.0.name', 'Part 2');
        $this->get(route('dashboard', ['period' => 'year']))->assertOk()
            ->assertViewHas('salesTotal', 1680.0)->assertViewHas('salesBucketLabel', 'Monthly');
        $this->get(route('dashboard', ['period' => 'custom', 'from' => '2026-06-08', 'to' => '2026-06-08']))->assertOk()
            ->assertViewHas('salesTotal', 336.0)->assertViewHas('todaySales', 1120.0)
            ->assertViewHas('profit.net', 100.0)->assertViewHas('topProducts.0.name', 'Part 2');
    }

    public function test_missing_product_cost_prevents_a_profit_figure(): void
    {
        $admin = $this->userWithRole('administrator');
        $sale = $this->recordSale($admin, 'UNKNOWN-COST', '2026-06-17 02:00:00', 500, 560, 'cash', 560);
        $product = Product::query()->create(['unit_id' => Unit::query()->firstOrFail()->id, 'sku' => 'UNCOSTED', 'name' => 'Uncosted item']);
        $this->recordItem($sale, $product, 1, 0);

        $this->actingAs($admin)->get(route('dashboard'))->assertOk()
            ->assertSee('Profit unavailable')->assertSee('Net profit')->assertSee('Unavailable')
            ->assertDontSee('<span class="dashboard-card-label">Net profit</span><strong>₱', false)
            ->assertViewHas('profit', fn (array $profit): bool => $profit['net'] === null && $profit['missing_costs'] === 1);
    }

    public function test_dashboard_quick_views_show_records_and_enforce_role_access(): void
    {
        $admin = $this->userWithRole('administrator');
        $cashier = $this->userWithRole('cashier');
        $this->recordSale($cashier, 'QUICK-SALE-101', '2026-06-17 02:00:00', 100, 112, 'mobile_wallet', 112);
        $category = Category::query()->create(['name' => 'Adapters']);
        $unit = Unit::query()->firstOrFail();
        $product = Product::query()->create([
            'unit_id' => $unit->id, 'category_id' => $category->id, 'sku' => 'QUICK-OUT',
            'name' => 'USB-C adapter', 'stock_on_hand' => 0, 'reorder_level' => 3, 'tracks_inventory' => true,
        ]);
        $employee = Employee::query()->create([
            'employee_number' => 'QUICK-EMP', 'first_name' => 'Jamie', 'last_name' => 'Rivera', 'status' => 'active',
        ]);
        Attendance::query()->create([
            'employee_id' => $employee->id, 'attendance_date' => '2026-06-17', 'status' => 'late',
            'time_in' => '2026-06-17 08:15:00',
        ]);

        $this->actingAs($cashier)->get(route('dashboard.quick-view', 'sales'))->assertOk()
            ->assertSee('QUICK-SALE-101')->assertSee('Mobile Wallet')->assertSee('₱112.00');
        foreach (['employees', 'products', 'low-stock'] as $card) {
            $this->get(route('dashboard.quick-view', $card))->assertForbidden();
        }

        $this->actingAs($admin)->get(route('dashboard.quick-view', 'employees'))->assertOk()
            ->assertSee('Jamie Rivera')->assertSee('8:15 AM')->assertSee('Recorded absent today');
        $this->get(route('dashboard.quick-view', 'low-stock'))->assertOk()
            ->assertSee('Out of stock')->assertSee('stock-out', false)
            ->assertSee(route('purchasing.orders.create', ['product' => $product->id]), false);
        $this->get(route('dashboard.quick-view', ['card' => 'products', 'search' => 'QUICK-OUT', 'category' => $category->id]))
            ->assertOk()->assertSee('USB-C adapter');
        $this->get(route('dashboard.quick-view', ['card' => 'products', 'search' => 'no-such-sku']))
            ->assertOk()->assertSee('No active products match these filters.');
    }

    public function test_hr_attendance_matches_recorded_hr_counts_and_dashboard_data_is_role_limited(): void
    {
        foreach (['present', 'late', 'absent', 'on_leave', 'unrecorded'] as $index => $status) {
            $employee = Employee::query()->create(['employee_number' => 'EMP-'.$index, 'first_name' => 'Alex', 'last_name' => 'Rivera']);
            if ($status !== 'unrecorded') {
                Attendance::query()->create(['employee_id' => $employee->id, 'attendance_date' => '2026-06-17', 'status' => $status]);
            }
        }

        $this->actingAs($this->userWithRole('hr_staff'))->get(route('dashboard', ['period' => 'month']))->assertOk()
            ->assertViewHas('attendance', ['recorded' => true, 'present' => 2, 'late' => 1, 'absent' => 1])
            ->assertViewMissing('payments')->assertViewMissing('salesTotal')->assertViewMissing('pendingTasks')->assertViewMissing('profit')
            ->assertDontSee('Sales activity')->assertDontSee('Top-selling products');
        $this->get(route('attendance.index'))->assertOk()->assertViewHas('presentCount', 2)
            ->assertViewHas('lateCount', 1)->assertViewHas('absentCount', 1);
        $this->actingAs($this->userWithRole('cashier'))->get(route('dashboard'))->assertOk()
            ->assertSee('Payments by method')->assertViewMissing('attendance')->assertViewMissing('profit')->assertViewMissing('pendingTasks')
            ->assertDontSee('Attendance today');
    }

    private function userWithRole(string $role): User
    {
        $user = User::factory()->create();
        $user->roles()->attach(Role::query()->where('name', $role)->sole());

        return $user;
    }

    private function recordSale(User $cashier, string $number, string $utc, int $subtotal, int $total, string $method, int $payment): Sale
    {
        $sale = Sale::query()->create([
            'sale_number' => $number, 'completed_at' => $utc, 'status' => 'completed', 'payment_status' => 'paid',
            'subtotal' => $subtotal, 'tax_amount' => $total - $subtotal, 'total' => $total, 'cashier_id' => $cashier->id,
        ]);
        $sale->payments()->create(['method' => $method, 'status' => 'completed', 'amount' => $payment, 'paid_at' => $utc]);

        return $sale;
    }

    private function recordItem(Sale $sale, Product $product, int $quantity, int $unitCost = 10): void
    {
        $sale->items()->create([
            'product_id' => $product->id, 'item_type' => 'product', 'description' => $product->name,
            'quantity' => $quantity, 'unit_cost' => $unitCost, 'unit_price' => 25, 'line_total' => $quantity * 25,
        ]);
    }
}
