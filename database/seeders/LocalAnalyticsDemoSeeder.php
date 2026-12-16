<?php

namespace Database\Seeders;

use App\Models\User;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use LogicException;

class LocalAnalyticsDemoSeeder extends Seeder
{
    public function run(): void
    {
        if (! app()->environment('local') || DB::connection()->getDriverName() !== 'sqlite') {
            throw new LogicException('The analytics demo seeder requires the local environment and a SQLite database.');
        }

        DB::transaction(function (): void {
            if (DB::table('customers')->where('customer_number', 'ANALYTICS-DEMO')->exists()) {
                return;
            }

            $cashier = User::query()->create([
                'name' => 'Analytics demo cashier', 'email' => 'analytics-demo@example.test',
                'password' => Str::random(40), 'is_active' => false,
            ]);
            $customer = DB::table('customers')->insertGetId(['customer_number' => 'ANALYTICS-DEMO', 'name' => 'Demo Retail Customer']);
            $supplier = DB::table('suppliers')->insertGetId([
                'supplier_code' => 'ANALYTICS-DEMO', 'name' => 'Demo Electronics Supplier', 'payment_terms_days' => 15,
            ]);
            $unit = DB::table('units')->insertGetId(['name' => 'Demo analytics piece', 'abbreviation' => 'demo-pc']);
            $product = DB::table('products')->insertGetId([
                'sku' => 'ANALYTICS-DEMO', 'name' => 'Demo power adapter', 'unit_id' => $unit,
                'selling_price' => 500, 'purchase_price' => 275, 'stock_on_hand' => 12, 'reorder_level' => 5,
            ]);
            $employee = DB::table('employees')->insertGetId([
                'employee_number' => 'ANALYTICS-DEMO', 'first_name' => 'Demo', 'last_name' => 'Technician', 'status' => 'active',
            ]);

            $today = now(config('app.business_timezone'))->startOfDay();
            for ($offset = 49; $offset > 0; $offset--) {
                $day = $today->copy()->subDays($offset);
                $stamp = $day->copy()->addHours(13)->utc();
                $number = "ANALYTICS-DEMO-$offset";
                $quantity = 1 + $offset % 4;
                $total = $quantity * 500;
                $unpaid = $offset % 7 === 0;
                $sale = DB::table('sales')->insertGetId([
                    'sale_number' => $number, 'customer_id' => $customer, 'cashier_id' => $cashier->id,
                    'status' => $unpaid ? 'pending_payment' : 'completed',
                    'payment_status' => $unpaid ? 'unpaid' : 'paid', 'subtotal' => $total, 'total' => $total,
                    'completed_at' => $unpaid ? null : $stamp, 'created_at' => $stamp,
                ]);
                DB::table('sale_items')->insert([
                    'sale_id' => $sale, 'product_id' => $product, 'item_type' => 'product', 'description' => 'Demo power adapter',
                    'quantity' => $quantity, 'unit_price' => 500, 'unit_cost' => 275, 'line_total' => $total,
                ]);
                if (! $unpaid) {
                    DB::table('payments')->insert(['sale_id' => $sale, 'method' => 'cash', 'amount' => $total, 'paid_at' => $stamp]);
                    DB::table('inventory_movements')->insert([
                        'product_id' => $product, 'movement_type' => 'sale', 'quantity' => -$quantity, 'created_at' => $stamp,
                    ]);
                }
                DB::table('expenses')->insert([
                    'expense_number' => $number, 'category' => 'Demo shop supplies', 'description' => 'Sample operating expense',
                    'amount' => 40 + $offset % 11, 'incurred_on' => $day->toDateString(),
                ]);
                $job = DB::table('service_jobs')->insertGetId([
                    'job_number' => $number, 'customer_id' => $customer, 'device_type' => 'Laptop', 'reported_problem' => 'Demo charging issue',
                    'job_type' => 'repair', 'status' => 'completed', 'created_at' => $stamp->copy()->subHours(2),
                    'scheduled_at' => $stamp->copy()->subHours(2), 'completed_at' => $stamp, 'updated_at' => $stamp,
                    'sale_id' => $offset % 4 === 0 ? $sale : null,
                ]);
                DB::table('service_assignments')->insert([
                    'service_job_id' => $job, 'employee_id' => $employee,
                    'assigned_at' => $stamp->copy()->subHours(2), 'ended_at' => $stamp,
                ]);

                if ($offset > 3) {
                    $purchase = DB::table('purchase_orders')->insertGetId([
                        'order_number' => $number, 'supplier_id' => $supplier, 'status' => 'received',
                        'ordered_at' => $day->toDateString(), 'expected_at' => $day->copy()->addDay()->toDateString(), 'total' => 2750,
                    ]);
                    $item = DB::table('purchase_order_items')->insertGetId([
                        'purchase_order_id' => $purchase, 'product_id' => $product,
                        'quantity_ordered' => 10, 'quantity_received' => 10, 'unit_cost' => 275, 'line_total' => 2750,
                    ]);
                    $receipt = DB::table('purchase_receipts')->insertGetId([
                        'receipt_number' => $number, 'purchase_order_id' => $purchase, 'received_at' => $stamp->copy()->addDays(2),
                    ]);
                    DB::table('purchase_receipt_items')->insert([
                        'purchase_receipt_id' => $receipt, 'purchase_order_item_id' => $item,
                        'product_id' => $product, 'quantity' => 10, 'unit_cost' => 275,
                    ]);
                }
            }
        });
    }
}
