<?php

namespace Tests\Feature;

use App\Models\Product;
use App\Models\Role;
use App\Models\Sale;
use App\Models\SystemSetting;
use App\Models\Unit;
use App\Models\User;
use DateTimeInterface;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class DashboardForecastTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed();
    }

    public function test_dashboard_groups_completed_sales_on_the_business_day_boundary(): void
    {
        config(['app.timezone' => 'UTC', 'app.business_timezone' => 'Asia/Manila']);
        $this->travelTo(Carbon::parse('2026-12-15 01:00:00', 'Asia/Manila'));
        $administrator = $this->userWithDashboardPermission();
        $this->createSale($administrator, 'BEFORE-MIDNIGHT', 25.50, now('UTC')->subMinutes(61));
        $this->createSale($administrator, 'AT-MIDNIGHT', 14.20, now('UTC')->subHour());
        $this->createSale($administrator, 'AFTER-MIDNIGHT', 9.99, now('UTC')->subMinutes(59));

        $this->actingAs($administrator)->get(route('dashboard'))
            ->assertOk()
            ->assertViewHas('salesTotal', 24.19);
        $this->get(route('dashboard', ['period' => 'week']))
            ->assertOk()
            ->assertViewHas('dailySales', fn (array $days): bool => array_column($days, 'total') === [25.5, 24.19]);
    }

    public function test_dashboard_labels_active_employee_supporting_text_correctly(): void
    {
        $this->actingAs($this->userWithDashboardPermission())->get(route('dashboard'))
            ->assertOk()
            ->assertSee('On the active employee roster')
            ->assertDontSee('registered customers');
    }

    public function test_dashboard_query_count_stays_constant_as_inventory_grows(): void
    {
        $administrator = $this->userWithDashboardPermission();
        Cache::store('file')->forget('system-settings.company-profile');
        SystemSetting::companyProfile();

        $this->actingAs($administrator)->get(route('dashboard'))->assertOk();
        $connection = DB::connection();
        $connection->enableQueryLog();
        $connection->flushQueryLog();
        $this->actingAs($administrator)->get(route('dashboard'))->assertOk();
        $smallCatalogQueryCount = count($connection->getQueryLog());

        $unitId = Unit::query()->where('abbreviation', 'pc')->value('id');
        for ($index = 1; $index <= 20; $index++) {
            Product::query()->create([
                'unit_id' => $unitId,
                'sku' => 'QUERY-COUNT-'.$index,
                'name' => 'Query count item '.$index,
                'purchase_price' => 50,
                'selling_price' => 100,
                'stock_on_hand' => 1,
                'reorder_level' => 2,
                'tracks_inventory' => true,
                'is_active' => true,
            ]);
        }

        $connection->flushQueryLog();
        $this->actingAs($administrator)->get(route('dashboard'))->assertOk();

        $this->assertSame($smallCatalogQueryCount, count($connection->getQueryLog()));
    }

    private function userWithDashboardPermission(): User
    {
        $role = Role::query()->where('name', 'administrator')->firstOrFail();
        $user = User::factory()->create();
        $user->roles()->attach($role);

        return $user;
    }

    private function createSale(
        User $cashier,
        string $saleNumber,
        float $total,
        DateTimeInterface $completedAt,
        string $status = 'completed',
    ): Sale {
        return Sale::query()->create([
            'sale_number' => $saleNumber,
            'cashier_id' => $cashier->id,
            'status' => $status,
            'subtotal' => $total,
            'total' => $total,
            'payment_status' => 'paid',
            'completed_at' => $completedAt,
        ]);
    }
}
