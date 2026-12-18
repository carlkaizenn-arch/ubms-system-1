<?php

namespace Tests\Feature;

use App\Models\Permission;
use App\Models\Product;
use App\Models\Role;
use App\Models\Unit;
use App\Models\User;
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
        $this->assertDatabaseHas('predictions', ['module' => 'inventory', 'metric' => 'stockout_days', 'entity_id' => $product->id, 'predicted_value' => 5]);
        $this->assertDatabaseHas('prediction_accuracy', ['module' => 'sales', 'series' => 'daily_revenue', 'mae' => 0, 'mape' => 0]);
        $this->get(route('dashboard'))->assertOk()->assertSee('₱2,800.00');
        $this->get(route('reports.sales'))->assertOk()->assertSee('Actual completed sales and forecast');
        $this->get(route('inventory.products.index'))->assertOk()->assertSee('Days until stockout')->assertSee('Suggested reorder');
        $this->get(route('analytics.index'))->assertOk()->assertSee('Forecast accuracy')
            ->assertSee('Next 7 days')->assertSee('Next 30 days')->assertSee('Actual completed sales and 30-day forecast')
            ->assertSee('Promotion savings recorded · last 90 days')
            ->assertDontSee('Next 90 days');
        $this->get(route('analytics.index', ['tab' => 'inventory']))->assertOk()->assertSee('Analytics test item');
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

        $this->actingAs($this->administrator());
        $this->get(route('analytics.index', ['tab' => 'inventory']))->assertOk()
            ->assertSee('Suggested reorder')->assertDontSee('Late delivery rate');
        $this->get(route('analytics.index', ['tab' => 'money']))->assertOk()
            ->assertSee('30-day operating cash-flow estimate')->assertSee('Late-payment risk')
            ->assertSee('does not model refund payouts')->assertDontSee('Refund rate per product');
        $this->get(route('analytics.index', ['tab' => 'service-jobs']))->assertOk()
            ->assertSee('Predicted jobs next week')->assertDontSee('Expected completion hours by job type');
        foreach ([
            'purchasing.suppliers.index' => 'Usually late',
            'purchasing.orders.index' => 'Purchasing predictions',
            'finance.overview' => 'Finance predictions',
            'finance.payments' => 'Unpaid balance',
            'customers.index' => 'Demo Retail Customer',
            'finance.refunds' => 'Refund rate per product',
            'services.index' => 'Predicted jobs next week',
        ] as $route => $copy) {
            $this->get(route($route))->assertOk()->assertSee($copy);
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
        $this->get(route('analytics.index', ['tab' => 'money']))->assertOk()->assertDontSee('Finance predictions');
        $this->getJson(route('analytics.alerts'))->assertOk()->assertJsonMissing(['message' => 'Confidential finance alert']);
        $this->post('/predictive-analytics/refresh')->assertNotFound();
        Queue::assertNothingPushed();
        $this->actingAs($this->administrator())->post('/predictive-analytics/refresh')->assertNotFound();
        Queue::assertNothingPushed();
    }

    public function test_empty_tabs_explain_their_data_requirements_once(): void
    {
        $this->seed();
        $this->actingAs($this->administrator());

        foreach ([
            'sales' => 'completed sales on at least 14 distinct days',
            'inventory' => 'stock usage on at least 14 days per active product',
            'money' => 'paid-invoice history on at least 14 days per customer',
            'service-jobs' => 'at least 14 days of past scheduled assignments per active technician',
        ] as $tab => $requirement) {
            $response = $this->get(route('analytics.index', ['tab' => $tab]))->assertOk()
                ->assertSee('Not generated yet')->assertSee($requirement)->assertSee('Advanced')
                ->assertDontSee('Last generated Not enough data yet')->assertDontSee('<th>Source</th>', false);
            $this->assertSame(1, substr_count($response->getContent(), 'analytics-availability'));
        }
    }

    public function test_alerts_without_source_ids_still_render(): void
    {
        $this->seed();
        $this->withoutVite();
        DB::table('analytics_alerts')->insert([
            ['module' => 'inventory', 'entity_type' => 'product', 'message' => 'Product stock alert', 'priority' => 100, 'generated_at' => now()],
            ['module' => 'technicians', 'entity_type' => 'job', 'message' => 'Technician workload alert', 'priority' => 100, 'generated_at' => now()],
        ]);

        $this->actingAs($this->administrator())->get(route('analytics.index'))
            ->assertOk()->assertSee('Product stock alert')->assertSee('Technician workload alert');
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
            ->assertSee('requires technician assignment permission')->assertSee('View service job history')
            ->assertDontSee('Predicted jobs next week');
    }

    private function administrator(): User
    {
        $user = User::factory()->create();
        $user->roles()->attach(Role::query()->where('name', 'administrator')->sole());

        return $user;
    }
}
