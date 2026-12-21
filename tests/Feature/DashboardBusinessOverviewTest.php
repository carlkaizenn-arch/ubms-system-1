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
use Illuminate\Support\Facades\DB;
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
        $response->assertSee('Good morning,')->assertSee('No completed sales were recorded yesterday.')
            ->assertSee('Sales forecast will be available once enough transaction history is recorded.')
            ->assertSee('All caught up! No urgent business actions today.');
        preg_match_all('/<label\\b[^>]*data-dashboard-custom[^>]*>/', $response->getContent(), $dateFilters);
        $this->assertCount(2, $dateFilters[0]);
        $this->assertStringContainsString('hidden', $dateFilters[0][0]);
        $this->assertStringContainsString('hidden', $dateFilters[0][1]);
        $this->getJson(route('dashboard', ['period' => 'quarter']))->assertUnprocessable()->assertJsonValidationErrors('period');
    }

    public function test_daily_summary_uses_discounted_net_sales_and_full_reversal_date(): void
    {
        $admin = $this->userWithRole('administrator');
        $this->recordSale($admin, 'PREVIOUS-DAY', '2026-06-15 02:00:00', 10000, 11200, 'cash', 11200);
        $yesterday = $this->recordSale($admin, 'ANALYTICS-DEMO-YESTERDAY', '2026-06-16 02:00:00', 13500, 15120, 'cash', 15120);
        $yesterday->update(['discount_amount' => 1500]);
        $reversed = $this->recordSale($admin, 'OLDER-REFUND', '2026-06-10 02:00:00', 1000, 1120, 'cash', 1120);
        $reversed->update(['status' => 'refunded', 'voided_at' => '2026-06-16 03:00:00']);
        $reversed->payments()->update(['status' => 'refunded']);
        $this->recordSale($admin, 'CANCELLED-YESTERDAY', '2026-06-16 05:00:00', 9999, 11198, 'cash', 11198, 'cancelled');
        $firstName = preg_replace('/^(?:mr|mrs|ms|miss|dr)\.?\s+/i', '', $admin->name);
        $firstName = explode(' ', (string) $firstName)[0];

        $response = $this->actingAs($admin)->get(route('dashboard'));

        $response->assertOk()
            ->assertSee('Yesterday, High End recorded')
            ->assertSee('₱12,500.00')
            ->assertSee('Increased 25.0% compared with the previous day.')
            ->assertSee('Includes identifiable generated test/demo sales.')
            ->assertSee('Good morning, '.$firstName.'!')
            ->assertViewHas('dailyBusinessSummary.yesterday_net_sales', 12500.0);
    }

    public function test_daily_summary_uses_zero_baseline_without_dividing_by_zero(): void
    {
        $admin = $this->userWithRole('administrator');
        $this->recordSale($admin, 'FIRST-SALES-DAY', '2026-06-16 02:00:00', 500, 560, 'cash', 560);
        $forecastRows = [];
        for ($day = 0; $day < 7; $day++) {
            $forecastDate = CarbonImmutable::parse('2026-06-17', 'Asia/Manila')->addDays($day)->toDateString();
            $forecastRows[] = [
                'module' => 'sales', 'entity_type' => 'module', 'entity_id' => null, 'metric' => 'forecast_daily',
                'period_start' => $forecastDate, 'period_end' => $forecastDate, 'predicted_value' => 250,
                'generated_at' => '2026-06-17 02:00:00',
            ];
        }
        DB::table('predictions')->insert($forecastRows);
        DB::table('predictions')->insert([
            'module' => 'system', 'entity_type' => 'module', 'metric' => 'generated',
            'period_start' => '2026-06-17', 'period_end' => '2026-06-17',
            'generated_at' => '2026-06-17 02:00:00',
        ]);

        $this->actingAs($admin)->get(route('dashboard'))->assertOk()
            ->assertSee('Up from no net sales the previous day.')
            ->assertViewHas('dailyBusinessSummary.comparison_percent', null)
            ->assertViewHas('dailyBusinessSummary.forecast_next_seven_days', 1750.0)
            ->assertSee('Estimated sales for the next seven days (VAT-inclusive forecast)');
    }

    public function test_daily_alerts_are_limited_and_link_to_filtered_records(): void
    {
        $admin = $this->userWithRole('administrator');
        $product = Product::query()->create([
            'unit_id' => Unit::query()->firstOrFail()->id, 'sku' => 'ALERT-LOW', 'name' => 'Alert low stock',
            'stock_on_hand' => 0, 'reorder_level' => 2, 'tracks_inventory' => true,
        ]);
        $supplier = Supplier::query()->create(['supplier_code' => 'ALERT-SUP', 'name' => 'Alert Supplier']);
        $order = PurchaseOrder::query()->create([
            'order_number' => 'ALERT-PO', 'supplier_id' => $supplier->id, 'status' => 'ordered', 'expected_at' => '2026-06-17',
        ]);
        $order->items()->create(['product_id' => $product->id, 'quantity_ordered' => 4, 'unit_cost' => 10, 'line_total' => 40]);
        $customer = Customer::query()->create(['customer_number' => 'ALERT-CUSTOMER', 'name' => 'Alert Customer']);
        $pendingJob = ServiceJob::query()->create([
            'job_number' => 'ALERT-JOB', 'customer_id' => $customer->id, 'device_type' => 'Printer', 'reported_problem' => 'Setup', 'status' => 'pending',
        ]);
        $completedJob = $pendingJob->replicate()->fill(['job_number' => 'DONE-JOB', 'status' => 'completed']);
        $completedJob->save();
        DB::table('predictions')->insert([
            'module' => 'system', 'entity_type' => 'module', 'metric' => 'generated',
            'period_start' => '2026-06-17', 'period_end' => '2026-06-17', 'generated_at' => '2026-06-17 03:00:00',
        ]);
        DB::table('predictions')->insert([
            'module' => 'inventory', 'entity_type' => 'product', 'entity_id' => $product->id, 'metric' => 'stockout_days',
            'period_start' => '2026-06-17', 'period_end' => '2026-06-17', 'predicted_value' => 5,
            'generated_at' => '2026-06-17 03:00:00',
        ]);

        $this->actingAs($admin)->get(route('dashboard'))
            ->assertOk()
            ->assertSee('Predicted stockouts')
            ->assertSee('Low stock')
            ->assertSee('Deliveries expected today')
            ->assertSee('View all business insights')
            ->assertSee(route('analytics.index', ['tab' => 'inventory'], false), false)
            ->assertSee(route('inventory.stock-management.index', ['stock' => 'low'], false), false)
            ->assertSee('/inventory/stock-management?tab=incoming&amp;expected=today', false)
            ->assertSee(route('services.index', ['status' => 'open'], false), false)
            ->assertViewHas('dailyBusinessSummary.alerts', fn (array $alerts): bool => count($alerts) === 4
                && in_array('services', array_column($alerts, 'key'), true)
                && ! in_array('slow-moving', array_column($alerts, 'key'), true));

        $this->get(route('inventory.stock-management.index', ['tab' => 'incoming', 'expected' => 'today']))
            ->assertOk()->assertSee('ALERT-PO')->assertDontSee('No approved purchase orders');
        $this->get(route('inventory.products.index', ['sales_activity' => 'no_sales_60d']))
            ->assertOk()->assertSee('Alert low stock')->assertSee('no completed sale in the last 60 days');
        $this->get(route('services.index', ['status' => 'open']))
            ->assertOk()->assertSee('ALERT-JOB')->assertDontSee('DONE-JOB');
    }

    public function test_slow_moving_alert_links_to_the_products_without_recent_sales_filter(): void
    {
        $admin = $this->userWithRole('administrator');
        Product::query()->create([
            'unit_id' => Unit::query()->firstOrFail()->id,
            'sku' => 'SLOW-MOVING',
            'name' => 'Slow moving stock',
            'stock_on_hand' => 5,
            'reorder_level' => 1,
            'tracks_inventory' => true,
        ]);

        $this->actingAs($admin)->get(route('dashboard'))
            ->assertOk()
            ->assertSee('No sales in 60 days')
            ->assertSee(route('inventory.products.index', ['sales_activity' => 'no_sales_60d'], false), false);
    }

    public function test_daily_summary_endpoint_is_admin_only_and_returns_fresh_manila_date(): void
    {
        $this->actingAs($this->userWithRole('cashier'))->get(route('dashboard.daily-summary'))->assertForbidden();
        $admin = $this->userWithRole('administrator');

        $this->actingAs($admin)->getJson(route('dashboard.daily-summary'))
            ->assertOk()
            ->assertJsonPath('today', '2026-06-17')
            ->assertJsonPath('greeting', 'Good morning')
            ->assertJsonPath('can_see_finance', true);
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

    private function recordSale(User $cashier, string $number, string $utc, int $subtotal, int $total, string $method, int $payment, string $status = 'completed'): Sale
    {
        $sale = Sale::query()->create([
            'sale_number' => $number, 'completed_at' => $utc, 'status' => $status, 'payment_status' => 'paid',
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
