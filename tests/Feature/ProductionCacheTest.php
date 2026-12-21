<?php

namespace Tests\Feature;

use App\Models\Role;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class ProductionCacheTest extends TestCase
{
    public function test_dashboard_analytics_and_sales_reports_render_after_database_cache_reads(): void
    {
        $this->withoutVite();
        $this->freezeTime();
        config([
            'database.default' => 'cache_regression',
            'database.connections.cache_regression' => ['driver' => 'sqlite', 'database' => ':memory:', 'foreign_key_constraints' => true],
            'cache.default' => 'database',
            'cache.stores.database.connection' => 'cache_regression',
            'cache.serializable_classes' => false,
        ]);
        $this->artisan('migrate')->assertSuccessful();
        $this->seed();

        $admin = User::factory()->create();
        $admin->roles()->attach(Role::query()->where('name', 'administrator')->sole());
        DB::table('sales')->insert([
            'sale_number' => 'CACHE-TEST',
            'cashier_id' => $admin->id,
            'status' => 'completed',
            'subtotal' => 1234,
            'total' => 1234,
            'completed_at' => now(),
        ]);
        DB::table('predictions')->insert([
            'module' => 'system',
            'metric' => 'generated',
            'entity_type' => 'module',
            'period_start' => today(),
            'period_end' => today(),
            'generated_at' => now(),
        ]);
        DB::table('predictions')->insert([
            'module' => 'sales',
            'metric' => 'revenue_28d',
            'entity_type' => 'module',
            'predicted_value' => 4321,
            'period_start' => today(),
            'period_end' => today()->addDays(27),
            'generated_at' => now(),
        ]);
        DB::table('predictions')->insert([
            'module' => 'sales',
            'metric' => 'forecast_daily',
            'entity_type' => 'module',
            'predicted_value' => 4321,
            'period_start' => today(),
            'period_end' => today(),
            'generated_at' => now(),
        ]);

        $this->actingAs($admin);
        $day = now(config('app.business_timezone'))->toDateString();
        for ($visit = 0; $visit < 2; $visit++) {
            $this->get(route('dashboard'))->assertOk()->assertSee('₱1,234.00')->assertSee('₱4,321.00');
            $this->get(route('analytics.index'))->assertOk()->assertSee('₱4,321.00');
            $this->getJson(route('reports.sales.data', ['from' => $day, 'to' => $day]))
                ->assertOk()->assertJsonPath('dailySales.0.sales_total', 1234);
        }

        $this->assertTrue(DB::table('cache')->where('key', 'like', '%dashboard-overview:v5:%')->exists());
        $this->assertTrue(DB::table('cache')->where('key', 'like', '%sales-report-margin:v2:%')->exists());

        $hr = User::factory()->create();
        $hr->roles()->attach(Role::query()->where('name', 'hr_staff')->sole());
        $this->actingAs($hr)->get(route('dashboard'))->assertOk()
            ->assertViewMissing('payments')->assertViewMissing('salesTotal')->assertViewMissing('profit')
            ->assertDontSee('₱1,234.00');
    }
}
