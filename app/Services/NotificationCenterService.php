<?php

namespace App\Services;

use App\Models\Attendance;
use App\Models\InventoryMovement;
use App\Models\PayrollPeriod;
use App\Models\Product;
use App\Models\PurchaseOrder;
use App\Models\Sale;
use App\Models\ServiceJob;
use App\Models\User;
use App\Models\UserNotification;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

class NotificationCenterService
{
    /** @var list<string> */
    private const MODULES = ['inventory', 'purchasing', 'sales', 'services', 'finance', 'attendance', 'payroll', 'analytics'];

    /**
     * Reconcile actual unresolved conditions into user-scoped notification history.
     *
     * @return array{notifications:list<array<string,mixed>>,unread_count:int}
     */
    public function forUser(User $user, string $filter = 'all'): array
    {
        $this->refreshFor($user);

        return $this->listForUser($user, $filter);
    }

    public function refreshFor(User $user): void
    {
        $events = $this->eventsFor($user);
        $keys = [];

        DB::transaction(function () use ($user, $events, &$keys): void {
            $rows = [];
            foreach ($events as $event) {
                $activeKey = $event['module'].':'.$event['event_key'];
                $keys[] = $activeKey;
                $rows[] = [
                    'user_id' => $user->id, 'event_key' => $event['event_key'], 'active_key' => $activeKey,
                    'severity' => $event['severity'], 'module' => $event['module'], 'title' => $event['title'],
                    'description' => $event['description'], 'action_url' => $event['action_url'],
                    'entity_type' => $event['entity_type'], 'entity_id' => $event['entity_id'],
                    'resolved_at' => null, 'created_at' => now(), 'updated_at' => now(),
                ];
            }
            if ($rows !== []) {
                UserNotification::query()->upsert($rows, ['user_id', 'active_key'], [
                    'event_key', 'severity', 'module', 'title', 'description', 'action_url',
                    'entity_type', 'entity_id', 'resolved_at', 'updated_at',
                ]);
            }

            $stale = UserNotification::query()->where('user_id', $user->id)
                ->whereIn('module', self::MODULES)->whereNotNull('active_key');
            if ($keys !== []) {
                $stale->whereNotIn('active_key', $keys);
            }
            $stale->update(['active_key' => null, 'resolved_at' => now()]);
        });
    }

    /** @return array{notifications:list<array<string,mixed>>,unread_count:int} */
    public function listForUser(User $user, string $filter = 'all'): array
    {
        $base = $user->businessNotifications()->whereIn('module', $this->accessibleModules($user));
        $unreadCount = (clone $base)->whereNull('read_at')->count();
        $notifications = $base
            ->when($filter === 'unread', fn ($query) => $query->whereNull('read_at'))
            ->when($filter === 'alerts', fn ($query) => $query->whereIn('severity', ['critical', 'warning']))
            ->latest('created_at')->limit(40)
            ->get(['id', 'severity', 'module', 'title', 'description', 'action_url', 'created_at', 'read_at', 'resolved_at'])
            ->map(fn (UserNotification $notification): array => [
                'id' => $notification->id,
                'severity' => $notification->severity,
                'module' => $notification->module,
                'title' => $notification->title,
                'description' => $notification->description,
                'action_url' => $notification->action_url,
                'created_at' => $notification->created_at?->diffForHumans() ?? '',
                'read_at' => $notification->read_at?->toIso8601String(),
                'resolved_at' => $notification->resolved_at?->toIso8601String(),
            ])->all();

        return ['notifications' => $notifications, 'unread_count' => $unreadCount];
    }

    /** @return list<string> */
    public function accessibleModules(User $user): array
    {
        $permissions = [
            'inventory' => ['inventory.view'],
            'purchasing' => ['purchasing.view', 'purchasing.receive'],
            'sales' => ['sales.view'],
            'services' => ['services.view'],
            'finance' => ['finance.view'],
            'attendance' => ['attendance.view'],
            'payroll' => ['payroll.view'],
            'analytics' => ['analytics.view'],
        ];

        return array_keys(array_filter($permissions, fn (array $required): bool => $user->hasRole('administrator') || collect($required)->contains(fn (string $permission): bool => $user->hasPermission($permission))));
    }

    /** @return list<array{event_key:string,severity:string,module:string,title:string,description:string,action_url:?string,entity_type:?string,entity_id:?int}> */
    private function eventsFor(User $user): array
    {
        $events = [];
        $today = Carbon::now((string) config('app.business_timezone', 'Asia/Manila'))->toDateString();
        $can = fn (string $permission): bool => $user->hasRole('administrator') || $user->hasPermission($permission);
        $add = static function (array &$events, string $module, string $key, string $severity, string $title, string $description, ?string $url, ?string $type, ?int $id): void {
            $events[] = [
                'event_key' => $key, 'severity' => $severity, 'module' => $module,
                'title' => $title, 'description' => $description, 'action_url' => $url,
                'entity_type' => $type, 'entity_id' => $id,
            ];
        };

        if ($can('inventory.view')) {
            $products = Product::query()->where('is_active', true)->where('tracks_inventory', true);
            $availableStockSql = "(SELECT COALESCE(SUM(ib.quantity), 0) FROM inventory_balances ib JOIN warehouse_locations wl ON wl.id = ib.location_id WHERE ib.product_id = products.id AND wl.location_type IN ('store', 'warehouse')) - (SELECT COALESCE(SUM(sp.quantity), 0) FROM service_parts_used sp JOIN warehouse_locations wls ON wls.id = sp.warehouse_location_id WHERE sp.product_id = products.id AND wls.location_type IN ('store', 'warehouse') AND sp.inventory_movement_id IS NULL AND sp.removed_at IS NULL)";
            foreach ((clone $products)->whereRaw($availableStockSql.' <= 0')->limit(40)->get(['id', 'name', 'sku']) as $product) {
                $add($events, 'inventory', 'out:'.$product->id, 'critical', 'Out of stock', $product->name.' ('.$product->sku.') has no stock available.', route('inventory.stock-management.index', ['stock' => 'out']), 'product', $product->id);
            }
            foreach ((clone $products)->whereRaw($availableStockSql.' > 0 AND '.$availableStockSql.' <= products.reorder_level')->limit(40)->get(['id', 'name', 'sku']) as $product) {
                $add($events, 'inventory', 'low:'.$product->id, 'warning', 'Low stock', $product->name.' ('.$product->sku.') is at or below its reorder level.', route('inventory.stock-management.index', ['stock' => 'low']), 'product', $product->id);
            }
            foreach (InventoryMovement::query()->with('product:id,name')->where('movement_type', 'adjustment')->where('created_at', '>=', now()->subDay())->whereHas('product', fn ($query) => $query->where('reorder_level', '>', 0)->whereRaw('ABS(inventory_movements.quantity) >= products.reorder_level'))->limit(25)->get(['id', 'product_id', 'quantity']) as $movement) {
                $add($events, 'inventory', 'adjustment:'.$movement->id, 'warning', 'Significant stock adjustment', ($movement->product?->name ?? 'Product').' adjusted by '.abs((float) $movement->quantity).'.', route('inventory.movements.index'), 'inventory_movement', $movement->id);
            }
        }

        if ($can('purchasing.view') || $can('purchasing.receive')) {
            foreach (PurchaseOrder::query()->whereIn('status', ['ordered', 'partially_received'])->whereHas('items', fn ($query) => $query->whereColumn('quantity_received', '<', 'quantity_ordered'))->orderBy('expected_at')->limit(40)->get(['id', 'order_number', 'expected_at']) as $order) {
                $overdue = $order->expected_at !== null && $order->expected_at < $today;
                $orderUrl = $can('purchasing.receive')
                    ? route('purchasing.orders.receipts.create', $order)
                    : route('purchasing.orders.show', $order);
                $add($events, 'purchasing', 'receipt:'.$order->id, $overdue ? 'critical' : 'information', $overdue ? 'Overdue supplier delivery' : 'Purchase order awaiting receipt', $order->order_number.($overdue ? ' is past its expected delivery date.' : ' has items waiting for stock receipt.'), $orderUrl, 'purchase_order', $order->id);
            }
        }

        if ($can('services.view')) {
            foreach (ServiceJob::query()->with('customer:id,name')->where('status', 'completed')->where('payment_status', '!=', 'paid')->limit(40)->get(['id', 'job_number', 'customer_id']) as $job) {
                $add($events, 'services', 'payment:'.$job->id, 'warning', 'Completed service ready for payment', $job->job_number.' for '.($job->customer?->name ?? 'customer').' has an outstanding balance.', route('services.show', $job), 'service_job', $job->id);
            }
            foreach (ServiceJob::query()->whereIn('status', ['pending', 'assigned', 'scheduled', 'in_progress'])->whereNotNull('expected_completion_at')->where('expected_completion_at', '<', now())->limit(40)->get(['id', 'job_number']) as $job) {
                $add($events, 'services', 'overdue:'.$job->id, 'critical', 'Overdue service job', $job->job_number.' passed its expected completion time.', route('services.show', $job), 'service_job', $job->id);
            }
        }

        if ($can('sales.view')) {
            foreach (Sale::query()->whereIn('status', ['voided', 'refunded'])->where('updated_at', '>=', now()->subDays(14))->limit(40)->get(['id', 'sale_number', 'status']) as $sale) {
                $add($events, 'sales', 'reversal:'.$sale->id, 'warning', 'Sale void or refund recorded', $sale->sale_number.' was '.$sale->status.'.', route('sales.show', $sale), 'sale', $sale->id);
            }
            foreach (DB::table('payments')->where('status', 'failed')->where('updated_at', '>=', now()->subDays(14))->limit(40)->get(['id', 'sale_id']) as $payment) {
                $sale = Sale::query()->find($payment->sale_id);
                if ($sale !== null) {
                    $add($events, 'sales', 'failed-payment:'.$payment->id, 'critical', 'Payment needs attention', 'A payment for '.$sale->sale_number.' failed and needs review.', route('sales.show', $sale), 'payment', (int) $payment->id);
                }
            }
        }

        if ($can('finance.view')) {
            foreach (Sale::query()->whereIn('status', ['completed', 'pending_payment'])->where('payment_status', '!=', 'paid')->limit(40)->get(['id', 'sale_number']) as $sale) {
                $add($events, 'finance', 'receivable:'.$sale->id, 'warning', 'Outstanding customer balance', $sale->sale_number.' has a balance awaiting payment.', route('finance.transactions.show', ['type' => 'receivable', 'sale' => $sale]), 'sale', $sale->id);
            }
            foreach (PurchaseOrder::query()->withSum('supplierPayments as paid_total', 'amount')->whereIn('status', ['ordered', 'partially_received', 'received'])->limit(40)->get(['id', 'order_number', 'total', 'payment_terms_days', 'ordered_at']) as $order) {
                if ((float) $order->total <= (float) $order->paid_total) {
                    continue;
                }
                $dueDate = $order->ordered_at?->copy()->addDays((int) $order->payment_terms_days);
                $overdue = $dueDate !== null && $dueDate->toDateString() < $today;
                $add($events, 'finance', 'payable:'.$order->id, $overdue ? 'critical' : 'warning', $overdue ? 'Overdue supplier payable' : 'Supplier balance outstanding', $order->order_number.' has an unpaid balance.', route('finance.purchases-payables'), 'purchase_order', $order->id);
            }
        }

        if ($can('attendance.view')) {
            foreach (Attendance::query()->with('employee:id,first_name,last_name')->whereNotNull('time_in')->whereNull('time_out')->whereDate('attendance_date', '<', $today)->whereDate('attendance_date', '>=', Carbon::parse($today)->subDays(7)->toDateString())->limit(40)->get(['id', 'employee_id', 'attendance_date']) as $attendance) {
                $add($events, 'attendance', 'missing-timeout:'.$attendance->id, 'warning', 'Missing time-out record', ($attendance->employee?->fullName() ?? 'An employee').' has no time-out for '.$attendance->attendance_date->format('M j').'.', route('attendance.index', ['date' => $attendance->attendance_date->toDateString()]), 'attendance', $attendance->id);
            }
            foreach (DB::table('attendance_corrections')->where('status', 'pending')->limit(40)->get(['id', 'attendance_date']) as $correction) {
                $add($events, 'attendance', 'correction:'.$correction->id, 'information', 'Attendance correction requested', 'A correction for '.$correction->attendance_date.' is waiting for review.', route('attendance.index', ['date' => $correction->attendance_date]), 'attendance_correction', (int) $correction->id);
            }
        }

        if ($can('payroll.manage')) {
            foreach (PayrollPeriod::query()->where('status', 'draft')->whereHas('payrolls', fn ($query) => $query->where('payment_status', 'unpaid')->whereNull('reversed_at'))->limit(20)->get(['id', 'name']) as $period) {
                $add($events, 'payroll', 'ready:'.$period->id, 'information', 'Payroll ready for processing', $period->name.' has draft payroll entries ready for review.', route('payroll.index'), 'payroll_period', $period->id);
            }
        }
        if ($can('payroll.view')) {
            foreach (PayrollPeriod::query()->where('status', 'approved')->whereHas('payrolls', fn ($query) => $query->where('payment_status', 'unpaid')->whereNull('reversed_at'))->withCount(['payrolls as pending_payment_count' => fn ($query) => $query->where('payment_status', 'unpaid')->whereNull('reversed_at')])->limit(20)->get(['id', 'name']) as $period) {
                $add($events, 'payroll', 'pending:'.$period->id, 'warning', 'Salary payments pending', $period->pending_payment_count.' approved salary payment(s) are awaiting processing for '.$period->name.'.', route('payroll.index'), 'payroll_period', $period->id);
            }
        }

        if ($can('analytics.view')) {
            $latestForecastAt = DB::table('predictions')->where('module', 'system')->where('metric', 'generated')->max('generated_at');
            if ($latestForecastAt !== null) {
                foreach (DB::table('analytics_alerts')->where('generated_at', $latestForecastAt)->orderByDesc('priority')->limit(40)->get(['module', 'entity_type', 'entity_id', 'message', 'priority']) as $alert) {
                    $severity = (int) $alert->priority >= 90 ? 'critical' : ((int) $alert->priority >= 70 ? 'warning' : 'information');
                    $conditionKey = implode(':', [
                        'alert', $alert->module, $alert->entity_type,
                        $alert->entity_id === null ? 'module' : (string) $alert->entity_id,
                    ]);
                    $actionUrl = route('analytics.index');
                    if ($alert->module === 'inventory' && $alert->entity_type === 'product' && $alert->entity_id !== null && $can('inventory.view')) {
                        $productSku = Product::query()->whereKey($alert->entity_id)->value('sku');
                        if ($productSku !== null) {
                            $actionUrl = route('analytics.index', [
                                'inventory_view' => 'all',
                                'inventory_search' => $productSku,
                            ]).'#inventory-forecast';
                        }
                    }
                    $add($events, 'analytics', $conditionKey, $severity, 'Predictive insight', $alert->message,
                        $actionUrl, $alert->entity_type, $alert->entity_id === null ? null : (int) $alert->entity_id);
                }
            }
        }

        return $events;
    }
}
