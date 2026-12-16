<?php

namespace App\Services\Analytics;

use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

class CustomerRiskService
{
    public function generate(ForecastSnapshot $snapshot, ForecastMath $math): void
    {
        $payments = DB::table('payments')->where('status', 'completed')
            ->select('sale_id')->selectRaw('SUM(amount) as total, MAX(paid_at) as settled_at')->groupBy('sale_id');
        $customers = DB::table('sales as sale')->join('customers as customer', 'customer.id', '=', 'sale.customer_id')
            ->leftJoinSub($payments, 'payment', 'payment.sale_id', '=', 'sale.id')
            ->whereIn('sale.status', ['completed', 'pending_payment'])->whereIn('sale.payment_status', ['unpaid', 'partial'])
            ->select('customer.id', 'customer.name', 'sale.created_at')
            ->selectRaw('sale.total - COALESCE(payment.total, 0) as balance')->orderBy('sale.id');

        $open = [];
        foreach ($customers->cursor() as $customer) {
            if ((float) $customer->balance > 0) {
                $open[$customer->id]['invoices'][] = $customer;
            }
        }

        if ($open === []) {
            return;
        }

        [$from, $until] = $snapshot->window();
        $history = [];
        foreach (DB::table('sales as sale')->joinSub($payments, 'payment', 'payment.sale_id', '=', 'sale.id')
            ->where('sale.status', 'completed')->where('sale.payment_status', 'paid')
            ->whereIntegerInRaw('sale.customer_id', array_keys($open))->whereNotNull('sale.created_at')
            ->where('payment.settled_at', '>=', $from)->where('payment.settled_at', '<', $until)
            ->select('sale.customer_id', 'sale.created_at', 'payment.settled_at')->orderBy('sale.id')->cursor() as $sale) {
            if ($sale->settled_at >= $sale->created_at) {
                $history[$sale->customer_id][$snapshot->date($sale->settled_at)][] =
                    CarbonImmutable::parse($sale->created_at)->diffInDays($sale->settled_at);
            }
        }

        $assessed = 0;
        $atRisk = 0;
        foreach ($open as $id => $customer) {
            $invoices = $customer['invoices'];
            $name = $invoices[0]->name;
            $balance = array_sum(array_column($invoices, 'balance'));
            $snapshot->add('customers', 'unpaid_balance', $balance, 'customer', $id, $name);

            $daily = array_map(fn (array $days): float => array_sum($days) / count($days), $history[$id] ?? []);
            $estimate = $math->estimate($daily, $snapshot->today, calendar: false);
            if ($estimate === null) {
                continue;
            }

            $score = 0.0;
            $exposure = 0.0;
            $datedInvoices = 0;
            $expected = max(1.0, $estimate['value']);
            foreach ($invoices as $invoice) {
                if ($invoice->created_at === null) {
                    continue;
                }
                $datedInvoices++;
                $age = max(0, CarbonImmutable::parse($snapshot->date($invoice->created_at), $snapshot->today->tzName)->diffInDays($snapshot->today));
                $score = max($score, $this->riskScore($age, $expected));
                if ($age + 7 >= $expected) {
                    $exposure += (float) $invoice->balance;
                }
            }
            if ($datedInvoices === 0) {
                continue;
            }
            $assessed++;
            $atRisk += (int) ($score >= 100);
            $snapshot->add('customers', 'late_payment_risk', $score, 'customer', $id, $name);
            $snapshot->add('customers', 'likely_overdue_balance', $exposure, 'customer', $id, $name, end: $snapshot->today->addDays(6));
            $snapshot->validateSeries('customers', 'settlement_days:'.$id, $estimate);
        }
        if ($assessed > 0) {
            $snapshot->add('customers', 'late_risk_count', $atRisk);
        }
    }

    public function riskScore(float $ageDays, float $typicalSettlementDays): float
    {
        return min(100.0, max(0.0, $ageDays) / max(1.0, $typicalSettlementDays) * 100);
    }
}
