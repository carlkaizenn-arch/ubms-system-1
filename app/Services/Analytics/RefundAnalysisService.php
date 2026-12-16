<?php

namespace App\Services\Analytics;

use Illuminate\Support\Facades\DB;

class RefundAnalysisService
{
    public function generate(ForecastSnapshot $snapshot, ForecastMath $math): void
    {
        [$from, $until] = $snapshot->window();
        $history = [];
        $sales = DB::table('sale_items as item')->join('sales as sale', 'sale.id', '=', 'item.sale_id')
            ->where('item.item_type', 'product')->whereNotNull('item.product_id')->whereNotNull('sale.checkout_token')
            ->whereIn('sale.status', ['completed', 'refunded'])
            ->where('sale.completed_at', '>=', $from)->where('sale.completed_at', '<', $until)
            ->select('item.product_id', 'item.description', 'item.quantity', 'sale.status', 'sale.completed_at')
            ->orderBy('item.id');

        foreach ($sales->cursor() as $item) {
            $day = $snapshot->date($item->completed_at);
            $product = &$history[$item->product_id];
            $product['name'] = $item->description;
            $product['sold'][$day] = ($product['sold'][$day] ?? 0) + (float) $item->quantity;
            $product['refunded'][$day] = ($product['refunded'][$day] ?? 0) + ($item->status === 'refunded' ? (float) $item->quantity : 0);
            unset($product);
        }
        foreach ($history as $id => $product) {
            $rates = [];
            foreach ($product['sold'] as $day => $quantity) {
                if ($quantity > 0) {
                    $rates[$day] = $product['refunded'][$day] / $quantity * 100;
                }
            }
            $estimate = $math->estimate($rates, $snapshot->today, calendar: false);
            if ($estimate !== null) {
                $snapshot->add('refunds', 'refund_rate', $estimate['value'], 'product', $id, $product['name']);
                $snapshot->validateSeries('refunds', 'refund_rate:'.$id, $estimate);
            }
        }
        if ($history === []) {
            $snapshot->add('refunds', 'source_unavailable', null, label: 'No POS refund history is available for this window');
        }
    }
}
