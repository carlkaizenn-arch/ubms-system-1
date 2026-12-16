<?php

namespace App\Services\Analytics;

use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

class PurchasingForecastService
{
    public function generate(ForecastSnapshot $snapshot, ForecastMath $math): void
    {
        $orders = DB::table('purchase_orders as purchase')
            ->join('suppliers as supplier', 'supplier.id', '=', 'purchase.supplier_id')
            ->whereIn('purchase.status', ['ordered', 'partially_received', 'received'])
            ->where(fn ($query) => $query->where('purchase.ordered_at', '>=', $snapshot->today->subDays(180)->toDateString())
                ->orWhereIn('purchase.status', ['ordered', 'partially_received']))
            ->select('purchase.id', 'purchase.supplier_id', 'purchase.ordered_at', 'purchase.expected_at',
                'purchase.total', 'purchase.status', 'supplier.name')
            ->orderBy('purchase.ordered_at')->orderBy('purchase.id');
        $firstReceipts = DB::table('purchase_receipts')
            ->select('purchase_order_id')->selectRaw('MIN(received_at) as received_at')->groupBy('purchase_order_id');
        $suppliers = [];
        foreach ($orders->leftJoinSub($firstReceipts, 'receipt', 'receipt.purchase_order_id', '=', 'purchase.id')
            ->addSelect('receipt.received_at')->cursor() as $order) {
            if ($order->ordered_at >= $snapshot->today->subDays(180)->toDateString()
                && $order->ordered_at < $snapshot->today->toDateString()) {
                $suppliers[$order->supplier_id]['dates'][$order->ordered_at] = true;
            }
            if ($order->status !== 'received') {
                $suppliers[$order->supplier_id]['commitment'] = ($suppliers[$order->supplier_id]['commitment'] ?? 0) + (float) $order->total;
            }
            if ($order->expected_at && $order->received_at) {
                $received = $snapshot->date($order->received_at);
                $suppliers[$order->supplier_id]['late'][$received][] = (int) ($received > $order->expected_at);
            }
            $suppliers[$order->supplier_id]['name'] = $order->name;
        }

        foreach ($suppliers as $id => $supplier) {
            $dates = array_keys($supplier['dates'] ?? []);
            $gaps = $this->orderGaps($dates);
            $cadence = $math->estimate($gaps, $snapshot->today, calendar: false);
            if ($cadence !== null) {
                $next = CarbonImmutable::parse(end($dates), $snapshot->today->tzName)
                    ->addDays((int) ceil($cadence['value']))->max($snapshot->today);
                $snapshot->add('purchasing', 'next_order', $cadence['value'], 'supplier', $id, $supplier['name'], $next);
                $snapshot->validateSeries('purchasing', 'order_interval:'.$id, $cadence);
            }
            if (isset($supplier['commitment'])) {
                $snapshot->add('purchasing', 'purchase_commitment', $supplier['commitment'], 'supplier', $id, $supplier['name']);
            }
            $late = array_map(fn (array $day): float => array_sum($day) / count($day) * 100, $supplier['late'] ?? []);
            $rate = $math->estimate($late, $snapshot->today, calendar: false);
            if ($rate !== null) {
                $snapshot->add('purchasing', 'late_delivery_rate', $rate['value'], 'supplier', $id, $supplier['name']);
                $snapshot->validateSeries('purchasing', 'late_delivery_rate:'.$id, $rate);
            }
        }
    }

    /** @param list<string> $dates */
    public function orderGaps(array $dates): array
    {
        sort($dates);
        $gaps = [];
        foreach (array_slice($dates, 1) as $offset => $date) {
            $gaps[$date] = CarbonImmutable::parse($dates[$offset])->diffInDays($date);
        }

        return $gaps;
    }
}
