<?php

namespace Tests\Feature;

use App\Models\Employee;
use App\Models\Permission;
use App\Models\Product;
use App\Models\Role;
use App\Models\Unit;
use App\Models\User;
use App\Services\Analytics\PredictionReader;
use App\Services\Analytics\WorkforceAnalyticsService;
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
        $this->get(route('analytics.index'))->assertOk()
            ->assertSee('No products qualify for a movement ranking yet')
            ->assertSee('Outside the rankings: 1 new');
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
            ->assertSee('Actual vs forecast revenue')->assertSee('Business Priorities')
            ->assertSee('Restock priorities')->assertSee('Service outlook')->assertSee('Workforce outlook')
            ->assertSee('data-analytics-dashboard-chart', false)
            ->assertSee('Products to restock')->assertSee('Forecast accuracy')->assertDontSee('Promotion savings recorded · last 90 days')
            ->assertSee('data-analytics-tabs', false)
            ->assertSee('role="tab" data-analytics-tab-link="overview"', false)
            ->assertSee('role="tab" data-analytics-tab-link="sales"', false)
            ->assertSee('role="tab" data-analytics-tab-link="inventory"', false)
            ->assertSee('role="tab" data-analytics-tab-link="services"', false)
            ->assertSee('role="tab" data-analytics-tab-link="workforce"', false)
            ->assertSee('data-panel-region="analytics"', false)
            ->assertSee('data-panel-loader', false);
        $this->get(route('analytics.index', ['period' => 30, 'inventory_view' => 'all']))->assertOk()
            ->assertSee('Restock Recommendations')->assertSee('Estimated days left')->assertSee('Suggested restock');
        $this->get(route('analytics.index'))->assertOk()->assertDontSee('Analytics test item');
        $this->get(route('analytics.index', ['inventory_view' => 'all']))->assertOk()->assertSee('Analytics test item')
            ->assertSee('View all products');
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
            ->assertSee('Restock Recommendations')->assertSee('Service Demand Forecast')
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

    public function test_product_movement_cards_rank_precise_values_and_open_the_stock_details_drawer(): void
    {
        $this->seed();
        $this->withoutVite();
        $user = $this->administrator();
        $unit = Unit::query()->firstOrFail();
        $generatedAt = now()->format('Y-m-d H:i:s');
        DB::table('predictions')->insert([
            'module' => 'system', 'entity_type' => 'module', 'metric' => 'generated',
            'period_start' => now()->toDateString(), 'period_end' => now()->toDateString(),
            'predicted_value' => null, 'lower_bound' => null, 'upper_bound' => null,
            'label' => null, 'generated_at' => $generatedAt,
        ]);

        $products = collect([
            ['Fast item one', 'fast_mover', 3.125], ['Fast item two', 'fast_mover', 2.5],
            ['Slow item one', 'slow_mover', 0.25], ['Slow item two', 'slow_mover', 0.75],
        ])->map(function (array $item, int $index) use ($unit, $generatedAt): Product {
            $product = Product::query()->create([
                'unit_id' => $unit->id, 'sku' => 'MOVE-TEST-'.$index, 'name' => $item[0],
                'stock_on_hand' => $index === 2 ? 0 : 20, 'reorder_level' => 5,
                'tracks_inventory' => true, 'is_active' => true,
            ]);
            DB::table('predictions')->insert([
                [
                    'module' => 'inventory', 'entity_type' => 'product', 'entity_id' => $product->id,
                    'metric' => $item[1], 'period_start' => now()->subDays(90)->toDateString(),
                    'period_end' => now()->subDay()->toDateString(), 'predicted_value' => $item[2],
                    'lower_bound' => null, 'upper_bound' => null, 'label' => $product->name,
                    'generated_at' => $generatedAt,
                ],
                [
                    'module' => 'inventory', 'entity_type' => 'product', 'entity_id' => $product->id,
                    'metric' => 'daily_usage', 'period_start' => now()->subDays(90)->toDateString(),
                    'period_end' => now()->subDay()->toDateString(), 'predicted_value' => $item[2],
                    'lower_bound' => null, 'upper_bound' => null, 'label' => $product->name,
                    'generated_at' => $generatedAt,
                ],
            ]);

            return $product;
        });
        $unrankedProducts = collect(['New movement item', 'No recent sales item', 'Limited movement item'])
            ->map(function (string $name, int $index) use ($unit): Product {
                $product = Product::query()->create([
                    'unit_id' => $unit->id, 'sku' => 'UNRANKED-'.$index, 'name' => $name,
                    'stock_on_hand' => 10, 'reorder_level' => 2, 'tracks_inventory' => true, 'is_active' => true,
                ]);
                if ($index > 0) {
                    $product->forceFill(['created_at' => now()->subDays(120)])->save();
                }
                if ($index > 0) {
                    $movementDays = $index === 1 ? range(30, 43) : [3, 9, 18];
                    foreach ($movementDays as $daysAgo) {
                        DB::table('inventory_movements')->insert([
                            'product_id' => $product->id, 'movement_type' => 'sale', 'quantity' => -1,
                            'created_at' => now()->subDays($daysAgo), 'updated_at' => now()->subDays($daysAgo),
                        ]);
                    }
                }

                return $product;
            });

        $this->actingAs($user)->get(route('analytics.index'))->assertOk()
            ->assertSee('Average daily units · 28-day average within 90-day history')
            ->assertSee('90-day history', false)
            ->assertSeeInOrder(['Fast item one', 'Fast item two'])
            ->assertSeeInOrder(['Slow item one', 'Slow item two'])
            ->assertSee('3.13')
            ->assertSee('0.25')
            ->assertSee('Out of stock · sales may be constrained')
            ->assertSee('Outside the rankings: 1 new · 1 with no recorded movement in the latest 28 days · 1 with limited movement history.')
            ->assertSee('data-stock-detail', false)
            ->assertSee(route('inventory.products.quick-view', $products[0]->id), false)
            ->assertSee('data-stock-drawer', false);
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
            ->assertSee('At least 14 days of recorded stock movement are needed for demand-based restock predictions')
            ->assertSee('At least 14 distinct days of service-job history')
            ->assertSee('Advanced · Forecast accuracy')->assertDontSee('Last generated Not enough data yet')
            ->assertDontSee('<th>Source</th>', false)->assertSee('data-analytics-tabs', false)
            ->assertSee('role="tab" data-analytics-tab-link="overview"', false);
    }

    public function test_each_analytics_tab_renders_as_an_independent_visible_panel(): void
    {
        $this->seed();
        $this->withoutVite();
        $this->actingAs($this->administrator());

        $expectedContent = [
            'overview' => 'Business Priorities',
            'sales' => 'Actual vs forecast',
            'inventory' => 'Restock Recommendations',
            'services' => 'Service Demand Forecast',
            'workforce' => 'Workforce availability',
        ];

        foreach ($expectedContent as $tab => $content) {
            $response = $this->get(route('analytics.index', ['tab' => $tab]))->assertOk();
            $response->assertSee($content);

            $document = new \DOMDocument;
            $previousLibxmlErrorState = libxml_use_internal_errors(true);
            $document->loadHTML($response->getContent());
            libxml_clear_errors();
            libxml_use_internal_errors($previousLibxmlErrorState);
            $xpath = new \DOMXPath($document);
            $panels = $xpath->query('//*[@data-analytics-tab-panel]');

            $this->assertCount(5, $panels);

            foreach ($panels as $panel) {
                $ancestor = $panel->parentNode;
                while ($ancestor instanceof \DOMElement) {
                    $this->assertFalse($ancestor->hasAttribute('data-analytics-tab-panel'));
                    $ancestor = $ancestor->parentNode;
                }
                $this->assertSame(
                    $panel->getAttribute('data-analytics-tab-panel') !== $tab,
                    $panel->hasAttribute('hidden'),
                );
            }
        }
    }

    public function test_inventory_restock_filter_paginates_and_supplier_delivery_uses_open_purchase_orders(): void
    {
        $this->seed();
        $this->withoutVite();
        $user = $this->administrator();
        $unit = Unit::query()->firstOrFail();
        $restockProduct = Product::query()->create([
            'unit_id' => $unit->id,
            'sku' => 'TEST-RESTOCK-001',
            'barcode' => 'RESTOCK-BARCODE-001',
            'name' => 'Restock Candidate',
            'stock_on_hand' => 4,
            'reorder_level' => 10,
            'tracks_inventory' => true,
            'is_active' => true,
        ]);
        for ($index = 1; $index <= 11; $index++) {
            Product::query()->create([
                'unit_id' => $unit->id,
                'sku' => sprintf('TEST-STOCK-%03d', $index),
                'name' => sprintf('Available Product %02d', $index),
                'stock_on_hand' => 20,
                'reorder_level' => 2,
                'tracks_inventory' => true,
                'is_active' => true,
            ]);
        }
        $generatedAt = now()->format('Y-m-d H:i:s');
        DB::table('predictions')->insert([
            ['module' => 'system', 'entity_type' => 'module', 'entity_id' => null, 'metric' => 'generated', 'predicted_value' => null, 'period_start' => now()->toDateString(), 'period_end' => now()->toDateString(), 'generated_at' => $generatedAt],
            ['module' => 'inventory', 'entity_type' => 'product', 'entity_id' => $restockProduct->id, 'metric' => 'daily_usage', 'predicted_value' => 1, 'period_start' => now()->toDateString(), 'period_end' => now()->toDateString(), 'generated_at' => $generatedAt],
        ]);
        $supplierId = DB::table('suppliers')->insertGetId(['supplier_code' => 'TEST-DELIVERY', 'name' => 'Analytics Test Supplier']);
        $purchaseOrderId = DB::table('purchase_orders')->insertGetId([
            'order_number' => 'TEST-ANALYTICS-PO-1', 'supplier_id' => $supplierId,
            'status' => 'ordered', 'ordered_at' => now()->toDateString(),
            'expected_at' => now()->addDays(3)->toDateString(), 'created_at' => now(), 'updated_at' => now(),
        ]);
        DB::table('purchase_order_items')->insert([
            'purchase_order_id' => $purchaseOrderId, 'product_id' => $restockProduct->id,
            'quantity_ordered' => 6, 'quantity_received' => 2, 'unit_cost' => 500,
            'line_total' => 3000, 'created_at' => now(), 'updated_at' => now(),
        ]);

        $this->actingAs($user)->get(route('analytics.index'))
            ->assertOk()->assertSee('Restock Candidate')->assertDontSee('Available Product 01')
            ->assertSee('Upcoming Supplier Deliveries')->assertSee('TEST-ANALYTICS-PO-1')
            ->assertSee('Analytics Test Supplier')->assertSee('4 pc')->assertSee('data-panel-load', false)
            ->assertSee(str_replace('&', '&amp;', route('purchasing.orders.create', ['product' => $restockProduct->id, 'quantity' => 2])), false);
        $this->get(route('analytics.index', ['inventory_view' => 'all', 'inventory_page_size' => 10]))
            ->assertOk()->assertSee('Available Product 01')->assertSee('Page 1 of')
            ->assertDontSee('Available Product 11');
        $this->get(route('analytics.index', ['inventory_view' => 'all', 'inventory_page_size' => 10, 'inventory_search' => 'TEST-STOCK-011']))
            ->assertOk()->assertSee('Available Product 11')->assertDontSee('Available Product 01');
        $this->get(route('analytics.index', ['inventory_view' => 'all', 'inventory_search' => 'RESTOCK-BARCODE-001']))
            ->assertOk()->assertSee('Restock Candidate')->assertDontSee('Available Product 01');
        $this->get(route('analytics.index', ['inventory_view' => 'restock', 'inventory_search' => 'no-matching-restock-product']))
            ->assertOk()->assertSee('No restock suggestions match this search.')
            ->assertSee('Products shown')->assertSee('name="inventory_view"', false)
            ->assertSee('View all products')->assertSee('Clear search')
            ->assertSee(route('analytics.index').'#inventory-forecast', false)
            ->assertSee('data-analytics-filter-url="'.route('analytics.index').'"', false);
    }

    public function test_restock_summary_filters_and_stock_statuses_use_available_stock_and_lead_time_quantity(): void
    {
        $this->seed();
        $this->withoutVite();
        $unit = Unit::query()->firstOrFail();
        $products = collect([
            ['sku' => 'TEST-OUT-001', 'name' => 'Out of stock device', 'stock' => 0, 'reorder' => 5],
            ['sku' => 'TEST-LOW-001', 'name' => 'Lead time restock device', 'stock' => 100, 'reorder' => 5],
            ['sku' => 'TEST-RESERVED-001', 'name' => 'Reserved stock device', 'stock' => 20, 'reorder' => 10],
            ['sku' => 'TEST-SUFFICIENT-001', 'name' => 'Sufficient stock device', 'stock' => 50, 'reorder' => 5],
        ])->map(fn (array $values): Product => Product::query()->create([
            'unit_id' => $unit->id,
            'sku' => $values['sku'],
            'name' => $values['name'],
            'stock_on_hand' => $values['stock'],
            'reorder_level' => $values['reorder'],
            'tracks_inventory' => true,
            'is_active' => true,
        ]));
        $generatedAt = now()->format('Y-m-d H:i:s');
        DB::table('predictions')->insert([
            ['module' => 'system', 'entity_type' => 'module', 'entity_id' => null, 'metric' => 'generated', 'predicted_value' => null, 'period_start' => now()->toDateString(), 'period_end' => now()->toDateString(), 'generated_at' => $generatedAt],
            ['module' => 'inventory', 'entity_type' => 'product', 'entity_id' => $products[1]->id, 'metric' => 'daily_usage', 'predicted_value' => 1, 'period_start' => now()->toDateString(), 'period_end' => now()->toDateString(), 'generated_at' => $generatedAt],
            ['module' => 'inventory', 'entity_type' => 'product', 'entity_id' => $products[1]->id, 'metric' => 'reorder_quantity', 'predicted_value' => 30, 'period_start' => now()->toDateString(), 'period_end' => now()->toDateString(), 'generated_at' => $generatedAt],
            ['module' => 'inventory', 'entity_type' => 'product', 'entity_id' => $products[2]->id, 'metric' => 'daily_usage', 'predicted_value' => 1, 'period_start' => now()->toDateString(), 'period_end' => now()->toDateString(), 'generated_at' => $generatedAt],
        ]);
        $customerId = DB::table('customers')->insertGetId(['customer_number' => 'TEST-RESERVE-CUSTOMER', 'name' => 'Reservation test customer']);
        $jobId = DB::table('service_jobs')->insertGetId([
            'job_number' => 'TEST-RESERVE-JOB', 'customer_id' => $customerId, 'device_type' => 'Service',
            'reported_problem' => 'Test reservation', 'created_at' => now(), 'updated_at' => now(),
        ]);
        DB::table('service_parts_used')->insert([
            'service_job_id' => $jobId, 'product_id' => $products[2]->id,
            'quantity' => 12, 'created_at' => now(), 'updated_at' => now(),
        ]);

        $user = $this->administrator();
        $this->actingAs($user)->get(route('analytics.index', ['inventory_view' => 'all', 'inventory_search' => 'TEST-OUT-001']))
            ->assertOk()->assertSee('Out of stock device')->assertSee('Out of stock')
            ->assertSee('Products needing restock')->assertSee('Urgent shortages')
            ->assertSee('data-restock-calculation', false);
        $urgentInventoryResponse = $this->get(route('analytics.index', ['inventory_view' => 'all', 'inventory_status' => 'urgent']))
            ->assertOk()->assertSee('Out of stock device');
        $urgentInventoryDocument = new \DOMDocument;
        $previousLibxmlErrorState = libxml_use_internal_errors(true);
        $urgentInventoryDocument->loadHTML($urgentInventoryResponse->getContent());
        libxml_clear_errors();
        libxml_use_internal_errors($previousLibxmlErrorState);
        $urgentInventoryPanel = (new \DOMXPath($urgentInventoryDocument))->query('//*[@data-analytics-tab-panel="inventory"]')->item(0);
        $this->assertInstanceOf(\DOMElement::class, $urgentInventoryPanel);
        $this->assertStringContainsString('Out of stock device', $urgentInventoryPanel->textContent);
        $this->assertStringNotContainsString('Lead time restock device', $urgentInventoryPanel->textContent);
        $this->get(route('analytics.index', ['inventory_view' => 'all', 'inventory_status' => 'low', 'inventory_search' => 'TEST-LOW-001']))
            ->assertOk()->assertSee('Lead time restock device')->assertSee('Lead-time demand plus reorder buffer')
            ->assertSee('30 pc')->assertSee('100 days');
        $this->get(route('analytics.index', ['inventory_view' => 'all', 'inventory_search' => 'TEST-RESERVED-001']))
            ->assertOk()->assertSee('8 pc')->assertSee('12 reserved')->assertSee('Urgent');
        $this->get(route('analytics.index', ['inventory_view' => 'all', 'inventory_status' => 'sufficient']))
            ->assertOk()->assertSee('Sufficient stock');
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

    public function test_workforce_tab_uses_scheduled_attendance_and_keeps_missing_logs_separate(): void
    {
        $this->seed();
        $this->withoutVite();
        $user = $this->administrator();
        $employee = Employee::factory()->create([
            'first_name' => 'Workforce',
            'last_name' => 'Test',
            'hired_at' => now('Asia/Manila')->subMonths(4)->toDateString(),
        ]);
        foreach (range(1, 5) as $weekday) {
            DB::table('work_schedules')->insert([
                'employee_id' => $employee->id,
                'weekday' => $weekday,
                'starts_at' => '09:00:00',
                'ends_at' => '18:00:00',
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }
        $recorded = 0;
        $approvedLeaveDate = null;
        $correctionDate = null;
        for ($offset = 30; $offset >= 1 && $recorded < 15; $offset--) {
            $date = now('Asia/Manila')->startOfDay()->subDays($offset);
            if ($date->isWeekend()) {
                continue;
            }
            DB::table('attendance')->insert([
                'employee_id' => $employee->id,
                'attendance_date' => $date->toDateString(),
                'status' => $recorded === 1 ? 'absent' : ($recorded === 2 ? 'late' : 'present'),
                'late_minutes' => $recorded === 2 ? 8 : 0,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
            if ($recorded === 1) {
                $approvedLeaveDate = $date->toDateString();
            } elseif ($recorded === 2) {
                $correctionDate = $date->toDateString();
            }
            $recorded++;
        }
        $leaveTypeId = DB::table('leave_types')->value('id') ?? DB::table('leave_types')->insertGetId([
            'code' => 'WORKFORCE-TEST',
            'name' => 'Workforce test leave',
            'days_per_year' => 1,
            'is_paid' => true,
            'is_active' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        DB::table('leave_requests')->insert([
            'employee_id' => $employee->id,
            'leave_type_id' => $leaveTypeId,
            'starts_on' => $approvedLeaveDate,
            'ends_on' => $approvedLeaveDate,
            'requested_days' => 1,
            'reason' => 'Approved test leave',
            'status' => 'approved',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        DB::table('attendance_corrections')->insert([
            'employee_id' => $employee->id,
            'attendance_date' => $correctionDate,
            'requested_values' => json_encode(['status' => 'present']),
            'reason' => 'Review corrected attendance',
            'status' => 'pending',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $this->actingAs($user)->get(route('analytics.index', ['tab' => 'workforce', 'attendance_period' => 30]))
            ->assertOk()
            ->assertSee('Workforce availability')
            ->assertSee('Recorded absences')
            ->assertSee('Workforce Test')
            ->assertSee('missing logs')
            ->assertSee('Expected employee workdays')
            ->assertSee('eligible scheduled workdays')
            ->assertSee('aggregate weekday attendance rates');

        $workforce = app(WorkforceAnalyticsService::class)->analyze(30);
        $employeeSummary = $workforce['employees']->sole();
        $this->assertGreaterThan(0, $employeeSummary->missing);
        $this->assertSame(1, $workforce['pending_corrections']);
        $this->assertSame($employeeSummary->present + $employeeSummary->absent + $employeeSummary->missing, $employeeSummary->scheduled);
        $this->assertSame(round($employeeSummary->present / $employeeSummary->scheduled * 100, 1), round($employeeSummary->rate, 1));
        $this->assertNotSame(round($employeeSummary->present / ($employeeSummary->present + $employeeSummary->absent) * 100, 1), round($employeeSummary->rate, 1));
    }

    public function test_workforce_tab_is_not_exposed_without_attendance_permission(): void
    {
        $this->seed();
        $this->withoutVite();
        $role = Role::query()->create(['name' => 'analytics_without_hr', 'label' => 'Analytics viewer']);
        $role->permissions()->attach(Permission::query()->where('name', 'analytics.view')->sole());
        $user = User::factory()->create();
        $user->roles()->attach($role);

        $this->actingAs($user)->get(route('analytics.index'))
            ->assertOk()
            ->assertDontSee('role="tab" data-analytics-tab-link="workforce"', false);
        $this->get(route('analytics.index', ['tab' => 'workforce']))
            ->assertOk()
            ->assertSee('data-analytics-tab-panel="overview"', false)
            ->assertDontSee('Employee attendance summary');
    }

    private function administrator(): User
    {
        $user = User::factory()->create();
        $user->roles()->attach(Role::query()->where('name', 'administrator')->sole());

        return $user;
    }
}
