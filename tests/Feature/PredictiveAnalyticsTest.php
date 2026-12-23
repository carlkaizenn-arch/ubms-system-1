<?php

namespace Tests\Feature;

use App\Models\Permission;
use App\Models\Product;
use App\Models\Role;
use App\Models\Unit;
use App\Models\User;
use App\Services\Analytics\PredictionReader;
use Database\Seeders\LocalAnalyticsDemoSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

class PredictiveAnalyticsTest extends TestCase
{
    use RefreshDatabase;

    public function test_saved_sales_and_inventory_forecasts_are_shared_by_the_pages(): void
    {
        $this->seed();
        $this->withoutVite();
        $user = $this->administrator();
        $product = Product::query()->create([
            'unit_id' => Unit::query()->firstOrFail()->id, 'sku' => 'TEST-ANALYTICS',
            'name' => 'Analytics test item', 'stock_on_hand' => 10, 'reorder_level' => 2,
            'tracks_inventory' => true, 'is_active' => true,
        ]);
        $today = now('Asia/Manila')->startOfDay();
        for ($offset = 35; $offset >= 1; $offset--) {
            $date = $today->copy()->subDays($offset)->addHours(12)->utc();
            $saleId = DB::table('sales')->insertGetId([
                'sale_number' => "TEST-ANALYTICS-$offset", 'cashier_id' => $user->id,
                'status' => 'completed', 'total' => 100, 'completed_at' => $date,
                'promotion_discount_amount' => $offset === 35 ? 5 : 0,
            ]);
            if ($offset === 35) {
                DB::table('sale_items')->insert([
                    'sale_id' => $saleId, 'item_type' => 'product', 'description' => 'Discounted test item',
                    'quantity' => 1, 'unit_price' => 20, 'unit_cost' => 10,
                    'promotion_discount_amount' => 7, 'line_total' => 13,
                ]);
            }
            DB::table('inventory_movements')->insert([
                'product_id' => $product->id, 'movement_type' => 'sale', 'quantity' => -2, 'created_at' => $date,
            ]);
        }

        $this->actingAs($user)->get(route('dashboard'))->assertOk()->assertSee('Not generated yet');
        $this->assertDatabaseEmpty('predictions');
        $this->artisan('analytics:generate')->assertSuccessful();
        $this->travel(11)->seconds();

        $this->assertDatabaseHas('predictions', ['module' => 'sales', 'metric' => 'revenue_28d', 'predicted_value' => 2800]);
        $this->assertDatabaseHas('predictions', ['module' => 'sales', 'metric' => 'promotion_savings_history_90d', 'predicted_value' => 12]);
        $this->assertDatabaseHas('predictions', ['module' => 'sales', 'metric' => 'forecast_transactions_daily', 'predicted_value' => 1]);
        $this->assertDatabaseHas('predictions', ['module' => 'inventory', 'metric' => 'stockout_days', 'entity_id' => $product->id, 'predicted_value' => 5]);
        $this->assertDatabaseHas('prediction_accuracy', ['module' => 'sales', 'series' => 'daily_revenue', 'mae' => 0, 'mape' => 0]);
        $this->get(route('dashboard'))->assertOk()->assertSee('₱2,800.00');
        $this->get(route('reports.sales'))->assertOk()->assertSee('Actual completed sales and forecast');
        $this->get(route('inventory.products.index'))->assertOk()->assertSee('Days until stockout')->assertSee('Suggested reorder');
        $this->get(route('analytics.index'))->assertOk()->assertSee('Expected transactions')
            ->assertSee('Expected revenue')->assertSee('Next 7 days')->assertSee('Actual vs forecast')
            ->assertSee('Products to restock')->assertSee('Forecast accuracy')->assertDontSee('Promotion savings recorded · last 90 days')
            ->assertDontSee('analytics-tabs', false)
            ->assertSee('data-panel-region="analytics"', false)
            ->assertSee('data-panel-loader', false);
        $this->get(route('analytics.index', ['period' => 30]))->assertOk()->assertSee('Demand · 30d');
        $this->get(route('analytics.index'))->assertOk()->assertSee('Analytics test item')
            ->assertSee('data-panel-load', false)
            ->assertSee(str_replace('&', '&amp;', route('purchasing.orders.create', ['product' => $product->id, 'quantity' => 1])), false);
        DB::table('suppliers')->insert(['supplier_code' => 'TEST-SUPPLIER', 'name' => 'Test supplier']);
        $this->get(route('purchasing.orders.create', ['product' => $product->id, 'quantity' => 3]))
            ->assertOk()->assertSee('Analytics test item · TEST-ANALYTICS')->assertSee('value="3.000" data-order-quantity', false);
    }

    public function test_refresh_preserves_history_and_hides_outdated_snapshots(): void
    {
        $this->seed();
        $user = $this->administrator();
        $ownedSnapshotAt = now()->subDay()->format('Y-m-d H:i:s');
        $unrelatedAt = now()->subDays(2)->format('Y-m-d H:i:s');

        DB::table('predictions')->insert([
            [
                'module' => 'system', 'entity_type' => 'module', 'metric' => 'generated',
                'period_start' => now()->toDateString(), 'period_end' => now()->toDateString(),
                'entity_id' => null, 'predicted_value' => null, 'lower_bound' => null, 'upper_bound' => null, 'label' => null,
                'generated_at' => $ownedSnapshotAt,
            ],
            [
                'module' => 'sales', 'entity_type' => 'module', 'metric' => 'stale_owned_metric',
                'period_start' => now()->subDay()->toDateString(), 'period_end' => now()->subDay()->toDateString(),
                'entity_id' => null, 'lower_bound' => null, 'upper_bound' => null, 'label' => null,
                'predicted_value' => 10, 'generated_at' => $ownedSnapshotAt,
            ],
            [
                'module' => 'sales', 'entity_type' => 'module', 'metric' => 'unrelated_metric',
                'period_start' => now()->subDays(2)->toDateString(), 'period_end' => now()->subDays(2)->toDateString(),
                'entity_id' => null, 'lower_bound' => null, 'upper_bound' => null, 'label' => null,
                'predicted_value' => 20, 'generated_at' => $unrelatedAt,
            ],
        ]);
        DB::table('prediction_accuracy')->insert([
            ['module' => 'sales', 'series' => 'stale_owned_accuracy', 'validation_start' => now()->subDays(4)->toDateString(), 'validation_end' => now()->subDays(2)->toDateString(), 'sample_size' => 3, 'mae' => 1, 'generated_at' => $ownedSnapshotAt],
            ['module' => 'sales', 'series' => 'unrelated_accuracy', 'validation_start' => now()->subDays(5)->toDateString(), 'validation_end' => now()->subDays(3)->toDateString(), 'sample_size' => 3, 'mae' => 2, 'generated_at' => $unrelatedAt],
        ]);
        DB::table('analytics_alerts')->insert([
            ['module' => 'sales', 'entity_type' => 'module', 'message' => 'Stale owned alert', 'priority' => 20, 'generated_at' => $ownedSnapshotAt],
            ['module' => 'sales', 'entity_type' => 'module', 'message' => 'Unrelated preserved alert', 'priority' => 10, 'generated_at' => $unrelatedAt],
        ]);

        $reader = app(PredictionReader::class);
        $this->assertTrue($reader->rows($user, 'sales', ['unrelated_metric'])->isEmpty());
        $this->artisan('analytics:generate')->assertSuccessful();
        $this->travel(2)->seconds();
        $this->artisan('analytics:generate')->assertSuccessful();

        $this->assertDatabaseHas('predictions', ['metric' => 'stale_owned_metric', 'generated_at' => $ownedSnapshotAt]);
        $this->assertDatabaseHas('predictions', ['metric' => 'unrelated_metric', 'generated_at' => $unrelatedAt]);
        $this->assertDatabaseHas('prediction_accuracy', ['series' => 'stale_owned_accuracy', 'generated_at' => $ownedSnapshotAt]);
        $this->assertDatabaseHas('prediction_accuracy', ['series' => 'unrelated_accuracy', 'generated_at' => $unrelatedAt]);
        $this->assertDatabaseHas('analytics_alerts', ['message' => 'Stale owned alert', 'generated_at' => $ownedSnapshotAt]);
        $this->assertDatabaseHas('analytics_alerts', ['message' => 'Unrelated preserved alert', 'generated_at' => $unrelatedAt]);
        $this->assertSame(3, DB::table('predictions')->where('module', 'system')->where('metric', 'generated')->count());
        $this->assertTrue($reader->rows($user, 'sales', ['unrelated_metric'])->isEmpty());
        $this->assertTrue($reader->rows($user, 'sales', ['stale_owned_metric'])->isEmpty());
        $this->assertFalse($reader->accuracy($user)->get('sales', collect())->contains('series', 'unrelated_accuracy'));
        $this->assertFalse($reader->accuracy($user)->get('sales', collect())->contains('series', 'stale_owned_accuracy'));
        $this->assertFalse($reader->alerts($user)->contains('message', 'Unrelated preserved alert'));
        $this->assertFalse($reader->alerts($user)->contains('message', 'Stale owned alert'));

        $duplicates = DB::table('predictions')
            ->where('generated_at', $reader->generatedAt())
            ->select('module', 'entity_type', 'entity_id', 'metric', 'period_start', 'period_end')
            ->groupBy('module', 'entity_type', 'entity_id', 'metric', 'period_start', 'period_end')
            ->havingRaw('COUNT(*) > 1')
            ->get();
        $this->assertCount(0, $duplicates);
    }

    public function test_demo_snapshot_connects_the_remaining_modules(): void
    {
        $this->seed();
        $this->withoutVite();
        $this->app->detectEnvironment(fn (): string => 'local');
        try {
            $this->seed(LocalAnalyticsDemoSeeder::class);
            $this->seed(LocalAnalyticsDemoSeeder::class);
        } finally {
            $this->app->detectEnvironment(fn (): string => 'testing');
        }
        $this->artisan('analytics:generate')->assertSuccessful();
        $this->assertDatabaseCount('customers', 1);
        $this->assertDatabaseHas('predictions', ['module' => 'purchasing', 'metric' => 'late_delivery_rate', 'predicted_value' => 100]);
        $this->assertDatabaseHas('predictions', ['module' => 'finance', 'metric' => 'cash_flow_30d']);
        $this->assertDatabaseHas('predictions', ['module' => 'inventory', 'metric' => 'reorder_quantity']);
        $this->assertDatabaseHas('predictions', ['module' => 'customers', 'metric' => 'unpaid_balance']);
        $this->assertDatabaseHas('predictions', ['module' => 'customers', 'metric' => 'late_payment_risk', 'predicted_value' => 100]);
        $this->assertDatabaseHas('analytics_alerts', ['module' => 'customers', 'entity_type' => 'customer']);
        $this->assertDatabaseHas('predictions', ['module' => 'refunds', 'metric' => 'source_unavailable', 'predicted_value' => null]);
        $this->assertDatabaseHas('predictions', ['module' => 'technicians', 'metric' => 'completion_hours', 'predicted_value' => 2]);
        $this->assertDatabaseHas('predictions', ['module' => 'technicians', 'metric' => 'forecast_workload', 'predicted_value' => 7]);
        $this->assertDatabaseHas('predictions', ['module' => 'technicians', 'metric' => 'service_demand', 'label' => 'Repair jobs', 'predicted_value' => 7]);

        $this->actingAs($this->administrator());
        $this->get(route('analytics.index'))->assertOk()
            ->assertSee('Demand and restock suggestions')->assertSee('Predicted jobs next week')
            ->assertDontSee('Late-payment risk')->assertDontSee('Refund rate per product')
            ->assertDontSee('Expected completion hours by job type');
        foreach ([
            'purchasing.suppliers.index' => 'Usually late',
            'purchasing.orders.index' => 'Purchasing predictions',
            'finance.overview' => 'Net profit',
            'customers.index' => 'Demo Retail Customer',
            'finance.refunds' => 'Full POS refunds',
            'services.index' => 'Predicted jobs next week',
        ] as $route => $copy) {
            $this->followingRedirects()->get(route($route))->assertOk()->assertSee($copy);
        }
    }

    public function test_analytics_is_read_only_and_finance_predictions_are_private(): void
    {
        $this->seed();
        Queue::fake();
        DB::table('analytics_alerts')->insert([
            'module' => 'finance', 'entity_type' => 'module', 'message' => 'Confidential finance alert',
            'priority' => 100, 'generated_at' => now(),
        ]);
        $cashier = User::factory()->create();
        $cashier->roles()->attach(Role::query()->where('name', 'cashier')->sole());

        $this->actingAs($cashier)->get(route('analytics.index'))->assertOk()->assertDontSee('Finance predictions');
        $this->getJson(route('analytics.alerts'))->assertOk()->assertJsonMissing(['message' => 'Confidential finance alert']);
        $this->post(route('analytics.refresh'))->assertForbidden();
        Queue::assertNothingPushed();
        $this->actingAs($this->administrator())->post(route('analytics.refresh'))->assertRedirect(route('analytics.index'));
        Queue::assertNothingPushed();
    }

    public function test_empty_tabs_explain_their_data_requirements_once(): void
    {
        $this->seed();
        $this->actingAs($this->administrator());

        $response = $this->get(route('analytics.index'))->assertOk()
            ->assertSee('Not generated yet')->assertSee('Completed sales on at least 14 distinct days')
            ->assertSee('Active tracked products need at least 14 days of recorded stock usage')
            ->assertSee('At least 14 distinct days of service-job history')
            ->assertSee('Advanced · Forecast accuracy')->assertDontSee('Last generated Not enough data yet')
            ->assertDontSee('<th>Source</th>', false)->assertDontSee('analytics-tabs', false);
    }

    public function test_alerts_without_source_ids_still_render(): void
    {
        $this->seed();
        $this->withoutVite();
        $generatedAt = now()->format('Y-m-d H:i:s');
        DB::table('predictions')->insert([
            'module' => 'system', 'entity_type' => 'module', 'metric' => 'generated',
            'period_start' => now()->toDateString(), 'period_end' => now()->toDateString(),
            'generated_at' => $generatedAt,
        ]);
        DB::table('analytics_alerts')->insert([
            ['module' => 'inventory', 'entity_type' => 'product', 'message' => 'Product stock alert', 'priority' => 100, 'generated_at' => $generatedAt],
            ['module' => 'technicians', 'entity_type' => 'job', 'message' => 'Technician workload alert', 'priority' => 100, 'generated_at' => $generatedAt],
        ]);

        $this->actingAs($this->administrator())->get(route('analytics.index'))
            ->assertOk()->assertDontSee('Product stock alert')->assertDontSee('Technician workload alert');
        $this->getJson(route('analytics.alerts'))->assertOk()
            ->assertJsonFragment(['message' => 'Product stock alert', 'url' => null])
            ->assertJsonFragment(['message' => 'Technician workload alert', 'url' => null]);
    }

    public function test_service_viewers_without_assignment_permission_keep_access_to_the_analytics_page(): void
    {
        $this->seed();
        $role = Role::query()->create(['name' => 'service_viewer', 'label' => 'Service viewer']);
        $role->permissions()->attach(Permission::query()->where('name', 'services.view')->sole());
        $user = User::factory()->create();
        $user->roles()->attach($role);

        $this->actingAs($user)->get(route('analytics.index'))->assertOk()
            ->assertSee('Service demand forecast is not ready')->assertSee('View service jobs')
            ->assertDontSee('technician assignment permission');
    }

    private function administrator(): User
    {
        $user = User::factory()->create();
        $user->roles()->attach(Role::query()->where('name', 'administrator')->sole());

        return $user;
    }
}
