<?php

namespace Tests\Feature;

use App\Models\Customer;
use App\Models\Payment;
use App\Models\Role;
use App\Models\Sale;
use App\Models\SaleItem;
use App\Models\ServiceJob;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class SalesReportingTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed();
    }

    public function test_report_summarizes_completed_sales_in_the_selected_period(): void
    {
        $reportUser = $this->userWithRole('hr_staff');
        $cashier = $this->userWithRole('cashier');
        $firstSale = $this->sale($cashier, 'RPT-001', 100, 'completed', '2026-03-10 10:00:00');
        $secondSale = $this->sale($cashier, 'RPT-002', 50, 'completed', '2026-03-10 12:00:00');
        $this->sale($cashier, 'RPT-003', 900, 'voided', '2026-03-10 13:00:00');
        $firstSale->update([
            'subtotal' => 110,
            'discount_amount' => 10,
        ]);
        $customer = Customer::query()->create([
            'customer_number' => 'RPT-CUS-001',
            'name' => 'Service report customer',
        ]);
        $serviceJob = ServiceJob::query()->create([
            'job_number' => 'RPT-JOB-001',
            'customer_id' => $customer->id,
            'device_type' => 'Installation',
            'reported_problem' => 'Service report fixture.',
            'service_price' => 50,
            'status' => 'completed',
            'payment_status' => 'paid',
            'created_by' => $cashier->id,
        ]);
        $secondSale->update(['service_job_id' => $serviceJob->id]);
        Payment::query()->create([
            'sale_id' => $firstSale->id,
            'method' => 'cash',
            'amount' => 100,
            'status' => 'completed',
            'paid_at' => '2026-03-10 10:00:00',
        ]);
        Payment::query()->create([
            'sale_id' => $secondSale->id,
            'method' => 'card',
            'amount' => 50,
            'status' => 'completed',
            'paid_at' => '2026-03-10 12:00:00',
        ]);
        SaleItem::query()->create([
            'sale_id' => $secondSale->id,
            'item_type' => 'service',
            'description' => 'Installation labor',
            'quantity' => 1,
            'unit_price' => 50,
            'unit_cost' => 0,
            'discount_amount' => 0,
            'line_total' => 50,
        ]);
        SaleItem::query()->create([
            'sale_id' => $firstSale->id,
            'item_type' => 'product',
            'description' => 'Test product',
            'quantity' => 2,
            'unit_price' => 50,
            'unit_cost' => 25,
            'discount_amount' => 0,
            'line_total' => 100,
        ]);

        $this->actingAs($reportUser)->get(route('reports.sales', [
            'from' => '2026-03-01',
            'to' => '2026-03-31',
        ]))
            ->assertOk()
            ->assertHeader('Cache-Control', 'no-store, private')
            ->assertSee('₱150.00')
            ->assertSee('Test product')
            ->assertSee('Cash')
            ->assertSee('Card')
            ->assertDontSee('Installation labor')
            ->assertDontSee('₱1,050.00');
    }

    public function test_empty_report_returns_zero_totals_and_groups_by_the_local_date_alias(): void
    {
        $reportUser = $this->userWithRole('hr_staff');
        $dailySalesSql = null;
        $dailySalesBindings = [];

        DB::listen(function (QueryExecuted $query) use (&$dailySalesSql, &$dailySalesBindings): void {
            $sql = strtolower($query->sql);

            if (str_contains($sql, 'as sale_date') && str_contains($sql, 'group by')) {
                $dailySalesSql = $sql;
                $dailySalesBindings = $query->bindings;
            }
        });

        $this->actingAs($reportUser)->getJson(route('reports.sales.data', [
            'from' => '2026-03-10',
            'to' => '2026-03-10',
        ]))
            ->assertOk()
            ->assertJsonPath('saleCount', 0)
            ->assertJsonPath('salesTotal', 0)
            ->assertJsonPath('averageSale', 0)
            ->assertJsonPath('dailySales', [])
            ->assertJsonPath('paymentBreakdown', [])
            ->assertJsonPath('topProducts', []);

        $this->assertNotNull($dailySalesSql);
        $this->assertStringContainsString('group by "sale_date"', $dailySalesSql);
        $this->assertSame(5, count($dailySalesBindings));
    }

    public function test_report_data_endpoint_returns_fresh_local_day_aggregates_without_caching(): void
    {
        config(['app.business_timezone' => 'Asia/Manila']);
        $reportUser = $this->userWithRole('hr_staff');
        $cashier = $this->userWithRole('cashier');
        $firstSale = $this->sale($cashier, 'RPT-LIVE-001', 100, 'completed', '2026-03-09 16:30:00');
        Payment::query()->create([
            'sale_id' => $firstSale->id,
            'method' => 'cash',
            'amount' => 100,
            'status' => 'completed',
            'paid_at' => '2026-03-09 16:30:00',
        ]);
        SaleItem::query()->create([
            'sale_id' => $firstSale->id,
            'item_type' => 'product',
            'description' => 'Test product',
            'quantity' => 2,
            'unit_price' => 50,
            'unit_cost' => 25,
            'discount_amount' => 0,
            'line_total' => 100,
        ]);
        $reportUrl = route('reports.sales.data', [
            'from' => '2026-03-10',
            'to' => '2026-03-10',
        ]);

        $this->actingAs($reportUser)->getJson($reportUrl)
            ->assertOk()
            ->assertHeader('Cache-Control', 'no-store, private')
            ->assertJsonPath('saleCount', 1)
            ->assertJsonPath('salesTotal', 100)
            ->assertJsonPath('dailySales.0.sale_date', '2026-03-10')
            ->assertJsonPath('dailySales.0.sales_total', 100)
            ->assertJsonPath('paymentBreakdown.0.payment_total', 100)
            ->assertJsonPath('topProducts.0.description', 'Test product');

        $secondSale = $this->sale($cashier, 'RPT-LIVE-002', 50, 'completed', '2026-03-10 01:00:00');
        Payment::query()->create([
            'sale_id' => $secondSale->id,
            'method' => 'card',
            'amount' => 50,
            'status' => 'completed',
            'paid_at' => '2026-03-10 01:00:00',
        ]);
        SaleItem::query()->create([
            'sale_id' => $secondSale->id,
            'item_type' => 'product',
            'description' => 'Test product',
            'quantity' => 1,
            'unit_price' => 50,
            'unit_cost' => 25,
            'discount_amount' => 0,
            'line_total' => 50,
        ]);

        $this->getJson($reportUrl)
            ->assertOk()
            ->assertHeader('Cache-Control', 'no-store, private')
            ->assertJsonPath('saleCount', 2)
            ->assertJsonPath('salesTotal', 150)
            ->assertJsonPath('averageSale', 75)
            ->assertJsonPath('dailySales.0.sale_count', 2)
            ->assertJsonPath('dailySales.0.sales_total', 150)
            ->assertJsonPath('topProducts.0.quantity_sold', 3)
            ->assertJsonPath('topProducts.0.sales_total', 150);
    }

    public function test_default_report_includes_sales_from_the_current_business_day(): void
    {
        config(['app.business_timezone' => 'Asia/Manila']);
        $this->travelTo(CarbonImmutable::parse('2026-12-12 00:30:00', 'Asia/Manila'));
        $cashier = $this->userWithRole('cashier');
        $reportUser = $this->userWithRole('hr_staff');
        $this->sale($cashier, 'RPT-SATURDAY', 125, 'completed', '2026-12-11 16:30:00');

        $this->actingAs($reportUser)->get(route('reports.sales'))
            ->assertOk()
            ->assertSee('Dec 1, 2026 – Dec 12, 2026')
            ->assertSee('Dec 12, 2026')
            ->assertSee('₱125.00');
    }

    public function test_user_without_report_permission_cannot_view_sales_report(): void
    {
        $this->actingAs($this->userWithRole('cashier'))
            ->get(route('reports.sales'))
            ->assertForbidden();

        $this->getJson(route('reports.sales.data'))
            ->assertForbidden();
    }

    public function test_report_rejects_a_start_date_after_the_end_date(): void
    {
        $this->actingAs($this->userWithRole('hr_staff'))
            ->get(route('reports.sales', [
                'from' => '2026-03-02',
                'to' => '2026-03-01',
            ]))
            ->assertSessionHasErrors('from');
    }

    private function sale(User $cashier, string $number, int $total, string $status, string $completedAt): Sale
    {
        return Sale::query()->create([
            'sale_number' => $number,
            'cashier_id' => $cashier->id,
            'status' => $status,
            'subtotal' => $total,
            'discount_amount' => 0,
            'tax_amount' => 0,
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
