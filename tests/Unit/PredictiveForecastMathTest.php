<?php

namespace Tests\Unit;

use App\Services\Analytics\CustomerRiskService;
use App\Services\Analytics\FinanceForecastService;
use App\Services\Analytics\ForecastMath;
use App\Services\Analytics\InventoryForecastService;
use App\Services\Analytics\PurchasingForecastService;
use App\Services\Analytics\TechnicianForecastService;
use Carbon\CarbonImmutable;
use PHPUnit\Framework\TestCase;

class PredictiveForecastMathTest extends TestCase
{
    public function test_moving_average_holds_out_two_weeks_and_reports_errors(): void
    {
        $math = new ForecastMath;
        $start = CarbonImmutable::parse('2026-10-01', 'UTC');
        $series = [];
        for ($day = 0; $day < 28; $day++) {
            $series[$start->addDays($day)->toDateString()] = 100.0;
        }
        $this->assertNull($math->estimate(array_slice($series, 0, 13, true), $start->addDays(28)));
        $result = $math->estimate($series, $start->addDays(28));
        $this->assertSame(100.0, $result['value']);
        $this->assertSame('2026-10-15', $result['validation']['validation_start']);
        $this->assertSame(14, $result['validation']['sample_size']);
        $this->assertEquals(0, $result['validation']['mae']);
        $this->assertEquals(0, $result['validation']['mape']);
        $zero = $math->estimate(array_fill_keys(array_keys($series), 0.0), $start->addDays(28));
        $this->assertNull($zero['validation']['mape']);
    }

    public function test_inventory_reorder_nets_stock_against_lead_time_and_safety_stock(): void
    {
        $forecast = new InventoryForecastService;
        $this->assertSame(8.0, $forecast->reorderQuantity(3, 4, 2, 6));
        $this->assertSame(0.0, $forecast->reorderQuantity(3, 4, 2, 20));
    }

    public function test_supplier_cadence_uses_chronological_order_gaps(): void
    {
        $gaps = (new PurchasingForecastService)->orderGaps(['2026-10-08', '2026-10-01', '2026-10-11']);
        $this->assertEquals(['2026-10-08' => 7, '2026-10-11' => 3], $gaps);
    }

    public function test_finance_projection_deducts_supplier_obligations_once(): void
    {
        $this->assertSame(-250.0, (new FinanceForecastService)->projectCashFlow(25, 1000));
    }

    public function test_customer_risk_compares_invoice_age_to_typical_settlement(): void
    {
        $risk = new CustomerRiskService;
        $this->assertSame(50.0, $risk->riskScore(5, 10));
        $this->assertSame(100.0, $risk->riskScore(12, 10));
    }

    public function test_completion_duration_handles_the_next_day(): void
    {
        $this->assertSame(2.5, (new TechnicianForecastService)->completionHours('2026-10-02 23:00:00', '2026-10-03 01:30:00'));
    }
}
