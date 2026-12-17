<?php

namespace App\Services\Purchasing;

use Illuminate\Support\Facades\DB;

class SupplierPayableLedger
{
    public function receivedValue(int $purchaseOrderId): int
    {
        return (int) round((float) DB::table('purchase_receipt_items')
            ->join('purchase_order_items', 'purchase_order_items.id', '=', 'purchase_receipt_items.purchase_order_item_id')
            ->join('purchase_orders', 'purchase_orders.id', '=', 'purchase_order_items.purchase_order_id')
            ->where('purchase_order_items.purchase_order_id', $purchaseOrderId)
            ->selectRaw('COALESCE(SUM(CASE WHEN purchase_order_items.total_amount > 0 AND purchase_order_items.quantity_ordered > 0 THEN purchase_receipt_items.quantity * purchase_order_items.total_amount / purchase_order_items.quantity_ordered ELSE purchase_receipt_items.quantity * purchase_receipt_items.unit_cost * COALESCE(1.0 * purchase_orders.total / NULLIF(purchase_orders.subtotal, 0), 0) END), 0) as total')
            ->value('total') * 100);
    }

    public function returnValue(int $purchaseOrderId): int
    {
        return (int) round((float) DB::table('purchase_return_items')
            ->join('purchase_returns', 'purchase_returns.id', '=', 'purchase_return_items.purchase_return_id')
            ->where('purchase_returns.purchase_order_id', $purchaseOrderId)
            ->sum(DB::raw('CASE WHEN purchase_return_items.total_amount > 0 THEN purchase_return_items.total_amount ELSE purchase_return_items.line_total END')) * 100);
    }

    public function paidValue(int $purchaseOrderId): int
    {
        return (int) round((float) DB::table('supplier_payments')
            ->where('purchase_order_id', $purchaseOrderId)->sum('amount') * 100);
    }

    public function balance(int $purchaseOrderId): int
    {
        return $this->receivedValue($purchaseOrderId)
            - $this->returnValue($purchaseOrderId)
            - $this->paidValue($purchaseOrderId);
    }

    public function supplierBalance(int $supplierId): int
    {
        return $this->supplierBalances([$supplierId])[$supplierId] ?? 0;
    }

    public function totalBalance(): int
    {
        return $this->balanceQuery()->select('po.supplier_id')
            ->selectRaw('SUM(COALESCE(received.received_value, 0) - COALESCE(returned.returned_value, 0) - COALESCE(paid.paid_value, 0)) as balance')
            ->groupBy('po.supplier_id')->pluck('balance', 'po.supplier_id')
            ->sum(fn ($amount): int => max(0, (int) round((float) $amount * 100)));
    }

    /** @param list<int> $supplierIds
     * @return array<int, int>
     */
    public function supplierBalances(array $supplierIds): array
    {
        if ($supplierIds === []) {
            return [];
        }

        return $this->balanceQuery()->whereIn('po.supplier_id', $supplierIds)->select('po.supplier_id')
            ->selectRaw('SUM(COALESCE(received.received_value, 0) - COALESCE(returned.returned_value, 0) - COALESCE(paid.paid_value, 0)) as balance')
            ->groupBy('po.supplier_id')->pluck('balance', 'po.supplier_id')
            ->map(fn ($amount): int => (int) round((float) $amount * 100))->all();
    }

    private function balanceQuery()
    {
        $received = DB::table('purchase_receipt_items')
            ->join('purchase_order_items', 'purchase_order_items.id', '=', 'purchase_receipt_items.purchase_order_item_id')
            ->join('purchase_orders as receipt_orders', 'receipt_orders.id', '=', 'purchase_order_items.purchase_order_id')
            ->select('purchase_order_items.purchase_order_id')
            ->selectRaw('SUM(CASE WHEN purchase_order_items.total_amount > 0 AND purchase_order_items.quantity_ordered > 0 THEN purchase_receipt_items.quantity * purchase_order_items.total_amount / purchase_order_items.quantity_ordered ELSE purchase_receipt_items.quantity * purchase_receipt_items.unit_cost * COALESCE(1.0 * receipt_orders.total / NULLIF(receipt_orders.subtotal, 0), 0) END) as received_value')
            ->groupBy('purchase_order_items.purchase_order_id');
        $returned = DB::table('purchase_return_items')
            ->join('purchase_returns', 'purchase_returns.id', '=', 'purchase_return_items.purchase_return_id')
            ->select('purchase_returns.purchase_order_id')->selectRaw('SUM(CASE WHEN purchase_return_items.total_amount > 0 THEN purchase_return_items.total_amount ELSE purchase_return_items.line_total END) as returned_value')
            ->groupBy('purchase_returns.purchase_order_id');
        $paid = DB::table('supplier_payments')->select('purchase_order_id')->selectRaw('SUM(amount) as paid_value')
            ->groupBy('purchase_order_id');

        return DB::table('purchase_orders as po')
            ->leftJoinSub($received, 'received', 'received.purchase_order_id', '=', 'po.id')
            ->leftJoinSub($returned, 'returned', 'returned.purchase_order_id', '=', 'po.id')
            ->leftJoinSub($paid, 'paid', 'paid.purchase_order_id', '=', 'po.id');
    }
}
