<?php

namespace App\Services\Analytics;

use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

class InventoryForecastService
{
    public function generate(ForecastSnapshot $snapshot, ForecastMath $math): void
    {
        [$from, $until] = $snapshot->window();
        $usage = [];
        foreach (DB::table('inventory_movements')
            ->whereIn('movement_type', ['sale', 'service_part'])->where('quantity', '<', 0)
            ->where('created_at', '>=', $from)->where('created_at', '<', $until)
            ->select('product_id', 'quantity', 'created_at')->orderBy('id')->cursor() as $movement) {
            $day = $snapshot->date($movement->created_at);
            $usage[$movement->product_id][$day] = ($usage[$movement->product_id][$day] ?? 0.0) - (float) $movement->quantity;
        }

        $leadTimes = [];
        $receipts = DB::table('purchase_receipt_items as item')
            ->join('purchase_receipts as receipt', 'receipt.id', '=', 'item.purchase_receipt_id')
            ->join('purchase_orders as purchase', 'purchase.id', '=', 'receipt.purchase_order_id')
            ->whereNotNull('purchase.ordered_at')->where('receipt.received_at', '>=', $from)->where('receipt.received_at', '<', $until)
            ->select('item.product_id', 'purchase.ordered_at')
            ->selectRaw('MIN(receipt.received_at) as received_at')
            ->groupBy('item.product_id', 'purchase.id', 'purchase.ordered_at');
        foreach ($receipts->cursor() as $receipt) {
            $days = CarbonImmutable::parse($receipt->ordered_at)->diffInDays($snapshot->date($receipt->received_at));
            if ($days >= 0) {
                $leadTimes[$receipt->product_id][] = $days;
            }
        }

        $evaluated = 0;
        $lowStock = 0;
        $movementRates = [];
        foreach (DB::table('products')->where('is_active', true)->where('tracks_inventory', true)
            ->select('id', 'name', 'stock_on_hand', 'reorder_level')->orderBy('id')->cursor() as $product) {
            $estimate = $math->estimate($usage[$product->id] ?? [], $snapshot->today);
            if ($estimate === null || $estimate['value'] <= 0) {
                continue;
            }

            $daily = $estimate['value'];
            $movementRates[] = ['id' => $product->id, 'name' => $product->name, 'daily' => $daily];
            $stock = max(0, (float) $product->stock_on_hand);
            $days = floor($stock / $daily);
            $evaluated++;
            $lowStock += (int) ($days <= 14);
            $snapshot->validateSeries('inventory', 'daily_usage:'.$product->id, $estimate);
            $snapshot->add('inventory', 'daily_usage', $daily, 'product', $product->id, $product->name);
            $snapshot->add('inventory', 'stockout_days', $days, 'product', $product->id, $product->name);
            $lead = $leadTimes[$product->id] ?? [];
            if ($lead !== []) {
                $quantity = $this->reorderQuantity($daily, array_sum($lead) / count($lead), (float) $product->reorder_level, $stock);
                $snapshot->add('inventory', 'reorder_quantity', $quantity, 'product', $product->id, $product->name);
            }
        }
        if ($evaluated > 0) {
            $snapshot->add('inventory', 'stockout_alert_count', $lowStock);
        }
        usort($movementRates, fn (array $first, array $second): int => [$first['daily'], $first['id']] <=> [$second['daily'], $second['id']]);
        // Use disjoint extremes so a small catalog never labels the same product both ways.
        $size = min(10, intdiv(count($movementRates), 2));
        if ($size > 0) {
            foreach (['slow_mover' => array_slice($movementRates, 0, $size),
                'fast_mover' => array_slice(array_reverse($movementRates), 0, $size)] as $metric => $products) {
                foreach ($products as $product) {
                    $snapshot->add('inventory', $metric, $product['daily'], 'product', $product['id'], $product['name']);
                }
            }
        }
    }

    public function reorderQuantity(float $daily, float $leadTime, float $safetyStock, float $onHand): float
    {
        return ceil(max(0, $daily * $leadTime + $safetyStock - $onHand) * 1000) / 1000;
    }
}
