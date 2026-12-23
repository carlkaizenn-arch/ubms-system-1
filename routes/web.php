<?php

use App\Http\Controllers\Admin\DatabaseInfoController;
use App\Http\Controllers\Admin\SystemSettingsController;
use App\Http\Controllers\Admin\UserController;
use App\Http\Controllers\AnalyticsController;
use App\Http\Controllers\Auth\AuthenticatedSessionController;
use App\Http\Controllers\Auth\ForgotPasswordLinkController;
use App\Http\Controllers\Auth\ResetPasswordController;
use App\Http\Controllers\DashboardController;
use App\Http\Controllers\DashboardQuickViewController;
use App\Http\Controllers\Finance\CashAdvanceController;
use App\Http\Controllers\Finance\ExpenseController;
use App\Http\Controllers\Finance\OverviewController as FinanceOverviewController;
use App\Http\Controllers\Finance\PurchasesController as FinancePurchasesController;
use App\Http\Controllers\Finance\ReceivablePaymentController;
use App\Http\Controllers\Finance\ReportController as FinanceReportController;
use App\Http\Controllers\Finance\TransactionsController;
use App\Http\Controllers\Hr\AttendanceController;
use App\Http\Controllers\Hr\EmployeeController;
use App\Http\Controllers\Hr\EmployeeDocumentController;
use App\Http\Controllers\Hr\LeaveConfigurationController;
use App\Http\Controllers\Hr\LeaveRequestController;
use App\Http\Controllers\Hr\PayrollController;
use App\Http\Controllers\Inventory\CategoryController;
use App\Http\Controllers\Inventory\InventoryMovementController;
use App\Http\Controllers\Inventory\InventorySettingsController;
use App\Http\Controllers\Inventory\ProductController;
use App\Http\Controllers\Inventory\StockAdjustmentController;
use App\Http\Controllers\Inventory\StockTransferController;
use App\Http\Controllers\Inventory\UnitController;
use App\Http\Controllers\Inventory\WarehouseController;
use App\Http\Controllers\Inventory\WarehouseInventoryController;
use App\Http\Controllers\NotificationCenterController;
use App\Http\Controllers\Purchasing\PurchaseHistoryController;
use App\Http\Controllers\Purchasing\PurchaseOrderController;
use App\Http\Controllers\Purchasing\SupplierController;
use App\Http\Controllers\Reports\SalesReportController;
use App\Http\Controllers\Sales\CustomerController;
use App\Http\Controllers\Sales\PromotionController;
use App\Http\Controllers\Sales\SaleController;
use App\Http\Controllers\Sales\SalePaymentController;
use App\Http\Controllers\Services\ServiceCatalogController;
use App\Http\Controllers\Services\ServiceJobAttachmentController;
use App\Http\Controllers\Services\ServiceJobController;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Route;

Route::get('/', function () {
    return redirect()->route(Auth::check() ? 'dashboard' : 'login');
});

Route::middleware('guest')->group(function (): void {
    Route::get('/login', [AuthenticatedSessionController::class, 'create'])->name('login');
    Route::post('/login', [AuthenticatedSessionController::class, 'store'])
        ->middleware('throttle:30,1,login')->name('login.store');

    Route::get('/forgot-password', [ForgotPasswordLinkController::class, 'create'])
        ->name('password.request');
    Route::post('/forgot-password', [ForgotPasswordLinkController::class, 'store'])
        ->middleware('throttle:10,1,password-email')->name('password.email');
    Route::get('/reset-password/{token}', [ResetPasswordController::class, 'create'])
        ->name('password.reset');
    Route::post('/reset-password', [ResetPasswordController::class, 'store'])
        ->middleware('throttle:10,1,password-update')->name('password.update');
});

Route::middleware('auth')->group(function (): void {
    Route::post('/logout', [AuthenticatedSessionController::class, 'destroy'])->name('logout');
    Route::get('/notifications', [NotificationCenterController::class, 'index'])->name('notifications.index');
    Route::patch('/notifications/{userNotification}/read', [NotificationCenterController::class, 'markRead'])
        ->whereNumber('userNotification')->name('notifications.read');
    Route::post('/notifications/read-all', [NotificationCenterController::class, 'markAllRead'])->name('notifications.read-all');
    Route::get('/company/logo', [SystemSettingsController::class, 'logo'])->name('company.logo');
    Route::get('/predictive-analytics', [AnalyticsController::class, 'index'])->name('analytics.index');
    Route::get('/predictive-analytics/alerts', [AnalyticsController::class, 'alerts'])->name('analytics.alerts');
    Route::post('/predictive-analytics/refresh', [AnalyticsController::class, 'refresh'])
        ->middleware('can:administer-ubms')->name('analytics.refresh');
});

Route::middleware(['auth', 'permission:dashboard.view'])->group(function (): void {
    Route::get('/dashboard', DashboardController::class)->name('dashboard');
    Route::get('/dashboard/daily-summary', [DashboardController::class, 'dailySummary'])->name('dashboard.daily-summary');
    Route::get('/dashboard/quick-view/{card}', DashboardQuickViewController::class)
        ->whereIn('card', ['sales', 'employees', 'low-stock', 'products', 'profit', 'jobs'])->name('dashboard.quick-view');
});

Route::middleware(['auth', 'can:administer-ubms', 'permission:users.manage'])
    ->prefix('/admin/users')
    ->name('admin.users.')
    ->group(function (): void {
        Route::get('/', [UserController::class, 'index'])->name('index');
        Route::post('/', [UserController::class, 'store'])->name('store');
        Route::put('/{user}', [UserController::class, 'update'])->name('update');
    });

Route::get('/admin/db-info', DatabaseInfoController::class)
    ->middleware(['auth', 'can:administer-ubms', 'permission:users.manage'])
    ->name('admin.db-info');

Route::middleware(['auth', 'can:administer-ubms', 'permission:settings.manage'])
    ->prefix('/admin/settings')
    ->name('admin.settings.')
    ->group(function (): void {
        Route::get('/', [SystemSettingsController::class, 'index'])->name('index');
        Route::put('/', [SystemSettingsController::class, 'update'])->name('update');
    });

Route::get('/reports/sales', [SalesReportController::class, 'index'])
    ->middleware(['auth', 'permission:reports.view'])
    ->name('reports.sales');

Route::get('/reports/sales/data', [SalesReportController::class, 'data'])
    ->middleware(['auth', 'permission:reports.view'])
    ->name('reports.sales.data');

Route::middleware(['auth', 'permission:finance.view'])
    ->prefix('/finance')
    ->name('finance.')
    ->group(function (): void {
        Route::get('/', [FinanceOverviewController::class, 'index'])->name('overview');
        Route::get('/overview/data', [FinanceOverviewController::class, 'data'])->name('overview.data');
        Route::get('/transactions', [TransactionsController::class, 'index'])->name('transactions');
        Route::get('/transactions/{type}/{sale}', [TransactionsController::class, 'show'])
            ->whereIn('type', ['sale', 'payment', 'refund', 'receivable'])
            ->whereNumber('sale')
            ->name('transactions.show');
        Route::get('/sales-revenue', fn () => redirect()->route('finance.transactions', [...request()->query(), 'type' => 'sale']))->name('sales-revenue');
        Route::get('/purchases-payables', [FinancePurchasesController::class, 'index'])->name('purchases-payables');
        Route::get('/expenses', [ExpenseController::class, 'index'])->name('expenses');
        Route::get('/refunds', fn () => redirect()->route('finance.transactions', [...request()->query(), 'type' => 'refund']))->name('refunds');
        Route::get('/payments', fn () => redirect()->route('finance.transactions', [...request()->query(), 'type' => 'payment']))->name('payments');
        Route::get('/reports', [FinanceReportController::class, 'index'])->name('reports');

        Route::middleware('permission:cash_advances.view')
            ->prefix('/cash-advances')
            ->name('cash-advances.')
            ->group(function (): void {
                Route::get('/', [CashAdvanceController::class, 'index'])->name('index');
                Route::get('/{cashAdvance}/document', [CashAdvanceController::class, 'document'])
                    ->whereNumber('cashAdvance')
                    ->name('document');
                Route::get('/{cashAdvance}', [CashAdvanceController::class, 'show'])
                    ->whereNumber('cashAdvance')
                    ->name('show');

                Route::middleware('permission:cash_advances.request')->group(function (): void {
                    Route::get('/create', [CashAdvanceController::class, 'create'])->name('create');
                    Route::post('/', [CashAdvanceController::class, 'store'])->name('store');
                    Route::post('/{cashAdvance}/cancel', [CashAdvanceController::class, 'cancel'])
                        ->whereNumber('cashAdvance')
                        ->name('cancel');
                });

                Route::middleware('permission:cash_advances.manage')->group(function (): void {
                    Route::post('/{cashAdvance}/approve', [CashAdvanceController::class, 'approve'])
                        ->whereNumber('cashAdvance')
                        ->name('approve');
                    Route::post('/{cashAdvance}/reject', [CashAdvanceController::class, 'reject'])
                        ->whereNumber('cashAdvance')
                        ->name('reject');
                    Route::post('/{cashAdvance}/release', [CashAdvanceController::class, 'release'])
                        ->whereNumber('cashAdvance')
                        ->name('release');
                    Route::post('/{cashAdvance}/repayments', [CashAdvanceController::class, 'repay'])
                        ->whereNumber('cashAdvance')
                        ->name('repayments.store');
                });
            });

        Route::middleware('permission:finance.manage')->group(function (): void {
            Route::get('/receivables/{sale}/payments/create', [ReceivablePaymentController::class, 'create'])
                ->whereNumber('sale')
                ->name('receivables.payments.create');
            Route::post('/receivables/{sale}/payments', [ReceivablePaymentController::class, 'store'])
                ->whereNumber('sale')
                ->name('receivables.payments.store');
            Route::get('/expenses/create', [ExpenseController::class, 'create'])->name('expenses.create');
            Route::post('/expenses', [ExpenseController::class, 'store'])->name('expenses.store');
            Route::get('/expenses/{expense}/edit', [ExpenseController::class, 'edit'])->name('expenses.edit');
            Route::put('/expenses/{expense}', [ExpenseController::class, 'update'])->name('expenses.update');
            Route::delete('/expenses/{expense}', [ExpenseController::class, 'destroy'])->name('expenses.destroy');
        });
    });

Route::middleware(['auth', 'permission:inventory.view'])
    ->prefix('/inventory/products')
    ->name('inventory.products.')
    ->group(function (): void {
        Route::get('/', [ProductController::class, 'index'])->name('index');
    });

Route::middleware(['auth', 'permission:inventory.view'])
    ->prefix('/inventory')
    ->name('inventory.')
    ->group(function (): void {
        Route::get('/stock-management', [WarehouseInventoryController::class, 'management'])->name('stock-management.index');
        Route::get('/stock-management/summary/{summary}', [WarehouseInventoryController::class, 'summaryQuickView'])
            ->whereIn('summary', ['tracked', 'low', 'out'])
            ->name('stock-management.summary');
        Route::get('/locations', [WarehouseController::class, 'locations'])->name('locations.index');
        Route::get('/settings', InventorySettingsController::class)->name('settings.index');
        Route::get('/warehouses', [WarehouseController::class, 'index'])->name('warehouses.index');
        Route::get('/warehouses/{warehouse}', [WarehouseController::class, 'show'])->whereNumber('warehouse')->name('warehouses.show');
        Route::get('/warehouse-inventory', [WarehouseInventoryController::class, 'index'])->name('warehouse-inventory.index');
        Route::get('/store-inventory', [WarehouseInventoryController::class, 'store'])->name('store-inventory.index');
        Route::get('/categories', [CategoryController::class, 'index'])->name('categories.index');
        Route::get('/units', [UnitController::class, 'index'])->name('units.index');
        Route::get('/transfers', [StockTransferController::class, 'index'])->name('transfers.index');
        Route::get('/transfers/{transfer}', [StockTransferController::class, 'show'])->whereNumber('transfer')->name('transfers.show');
        Route::get('/adjustments', [StockAdjustmentController::class, 'index'])->name('adjustments.index');
        Route::get('/movements', [InventoryMovementController::class, 'index'])->name('movements.index');
    });

Route::middleware(['auth', 'permission:inventory.manage'])
    ->prefix('/inventory')
    ->name('inventory.')
    ->group(function (): void {
        Route::get('/warehouses/create', [WarehouseController::class, 'create'])->name('warehouses.create');
        Route::post('/warehouses', [WarehouseController::class, 'store'])->name('warehouses.store');
        Route::get('/warehouses/{warehouse}/edit', [WarehouseController::class, 'edit'])->name('warehouses.edit');
        Route::put('/warehouses/{warehouse}', [WarehouseController::class, 'update'])->name('warehouses.update');
        Route::delete('/warehouses/{warehouse}', [WarehouseController::class, 'destroy'])->name('warehouses.destroy');
        Route::get('/transfers/create', [StockTransferController::class, 'create'])->name('transfers.create');
        Route::get('/transfers/availability', [StockTransferController::class, 'availability'])->name('transfers.availability');
        Route::post('/transfers', [StockTransferController::class, 'store'])->name('transfers.store');
        Route::post('/transfers/{transfer}/dispatch', [StockTransferController::class, 'dispatch'])->name('transfers.dispatch');
        Route::post('/transfers/{transfer}/receive', [StockTransferController::class, 'receive'])->name('transfers.receive');
        Route::post('/transfers/{transfer}/complete', [StockTransferController::class, 'complete'])->name('transfers.complete');
        Route::post('/transfers/{transfer}/cancel', [StockTransferController::class, 'cancel'])->name('transfers.cancel');
        Route::get('/categories/create', [CategoryController::class, 'create'])->name('categories.create');
        Route::post('/categories', [CategoryController::class, 'store'])->name('categories.store');
        Route::get('/categories/{category}/edit', [CategoryController::class, 'edit'])->name('categories.edit');
        Route::put('/categories/{category}', [CategoryController::class, 'update'])->name('categories.update');
        Route::get('/units/create', [UnitController::class, 'create'])->name('units.create');
        Route::post('/units', [UnitController::class, 'store'])->name('units.store');
        Route::get('/units/{unit}/edit', [UnitController::class, 'edit'])->name('units.edit');
        Route::put('/units/{unit}', [UnitController::class, 'update'])->name('units.update');
    });

Route::middleware(['auth', 'permission:inventory.adjust'])
    ->prefix('/inventory')
    ->name('inventory.')
    ->group(function (): void {
        Route::get('/adjustments/create', [StockAdjustmentController::class, 'create'])->name('adjustments.create');
        Route::get('/adjustments/current-stock', [StockAdjustmentController::class, 'currentStock'])->name('adjustments.current-stock');
        Route::post('/adjustments', [StockAdjustmentController::class, 'store'])->name('adjustments.store');
    });

Route::post('/inventory/transfers/{transfer}/approve', [StockTransferController::class, 'approve'])
    ->middleware(['auth', 'permission:inventory.transfer.approve'])->name('inventory.transfers.approve');

Route::middleware(['auth', 'permission:inventory.manage'])
    ->prefix('/inventory/products')
    ->name('inventory.products.')
    ->group(function (): void {
        Route::get('/create', [ProductController::class, 'create'])->name('create');
        Route::post('/', [ProductController::class, 'store'])->name('store');
        Route::get('/{product}/edit', [ProductController::class, 'edit'])->name('edit');
        Route::put('/{product}', [ProductController::class, 'update'])->name('update');
        Route::delete('/{product}', [ProductController::class, 'destroy'])->name('destroy');
    });

Route::get('/inventory/products/{product}', [ProductController::class, 'show'])
    ->middleware(['auth', 'permission:inventory.view'])
    ->name('inventory.products.show');

Route::get('/inventory/products/{product}/quick-view', [ProductController::class, 'quickView'])
    ->middleware(['auth', 'permission:inventory.view'])
    ->name('inventory.products.quick-view');

Route::middleware(['auth', 'permission:employees.view'])
    ->prefix('/employees')
    ->name('employees.')
    ->group(function (): void {
        Route::get('/', [EmployeeController::class, 'index'])->name('index');
    });

Route::middleware(['auth', 'permission:employees.manage'])
    ->prefix('/employees')
    ->name('employees.')
    ->group(function (): void {
        Route::get('/create', [EmployeeController::class, 'create'])->name('create');
        Route::post('/', [EmployeeController::class, 'store'])->name('store');
        Route::get('/{employee}/edit', [EmployeeController::class, 'edit'])->name('edit');
        Route::put('/{employee}', [EmployeeController::class, 'update'])->name('update');
        Route::get('/{employee}/documents/{document}/view', [EmployeeDocumentController::class, 'view'])
            ->whereNumber('document')
            ->name('documents.view');
        Route::get('/{employee}/documents/{document}/download', [EmployeeDocumentController::class, 'download'])
            ->whereNumber('document')
            ->name('documents.download');
        Route::put('/{employee}/documents/{document}', [EmployeeDocumentController::class, 'replace'])
            ->whereNumber('document')
            ->name('documents.replace');
        Route::delete('/{employee}/documents/{document}', [EmployeeDocumentController::class, 'destroy'])
            ->whereNumber('document')
            ->name('documents.destroy');
    });

Route::middleware(['auth', 'permission:attendance.view'])
    ->prefix('/hr/attendance')
    ->name('attendance.')
    ->group(function (): void {
        Route::get('/', [AttendanceController::class, 'index'])->name('index');
    });

Route::post('/hr/attendance', [AttendanceController::class, 'store'])
    ->middleware(['auth', 'permission:attendance.manage'])
    ->name('attendance.store');

Route::post('/hr/attendance/{employee}/punch', [AttendanceController::class, 'punch'])
    ->middleware(['auth', 'permission:attendance.manage'])->name('attendance.punch');

Route::middleware('auth')
    ->prefix('/hr/leave')
    ->name('leave.')
    ->group(function (): void {
        Route::get('/', [LeaveRequestController::class, 'index'])->name('index');
        Route::post('/requests', [LeaveRequestController::class, 'store'])->name('requests.store');
        Route::post('/requests/{leaveRequest}/manager-review', [LeaveRequestController::class, 'managerReview'])
            ->name('requests.manager-review');
        Route::post('/requests/{leaveRequest}/hr-review', [LeaveRequestController::class, 'hrReview'])
            ->middleware('permission:leave.manage')
            ->name('requests.hr-review');
        Route::post('/requests/{leaveRequest}/cancel', [LeaveRequestController::class, 'cancel'])
            ->name('requests.cancel');
    });

Route::middleware(['auth', 'permission:leave.manage'])
    ->prefix('/hr/leave')
    ->name('leave.')
    ->group(function (): void {
        Route::post('/types', [LeaveConfigurationController::class, 'storeType'])->name('types.store');
        Route::put('/types/{leaveType}', [LeaveConfigurationController::class, 'updateType'])->name('types.update');
        Route::post('/balances', [LeaveConfigurationController::class, 'storeBalance'])->name('balances.store');
        Route::post('/holidays', [LeaveConfigurationController::class, 'storeHoliday'])->name('holidays.store');
        Route::put('/holidays/{leaveHoliday}', [LeaveConfigurationController::class, 'updateHoliday'])
            ->name('holidays.update');
        Route::delete('/holidays/{leaveHoliday}', [LeaveConfigurationController::class, 'destroyHoliday'])
            ->name('holidays.destroy');
    });

Route::get('/hr/payroll/{payroll}/payslip', [PayrollController::class, 'payslip'])
    ->middleware('auth')
    ->name('payroll.payslip');

Route::middleware(['auth', 'permission:payroll.view'])
    ->prefix('/hr/payroll')
    ->name('payroll.')
    ->group(function (): void {
        Route::get('/', [PayrollController::class, 'index'])->name('index');
    });

Route::middleware(['auth', 'permission:payroll.manage'])
    ->prefix('/hr/payroll')
    ->name('payroll.')
    ->group(function (): void {
        Route::post('/periods', [PayrollController::class, 'storePeriod'])->name('periods.store');
        Route::post('/periods/{period}/cancel', [PayrollController::class, 'cancelPeriod'])->name('periods.cancel');
        Route::get('/{payroll}/edit', [PayrollController::class, 'edit'])->name('edit');
        Route::put('/{payroll}', [PayrollController::class, 'update'])->name('update');
        Route::post('/{payroll}/paid', [PayrollController::class, 'markPaid'])->name('paid');
    });

Route::post('/hr/payroll/periods/{period}/approve', [PayrollController::class, 'approvePeriod'])
    ->middleware(['auth', 'permission:payroll.approve'])->name('payroll.periods.approve');

Route::post('/hr/payroll/{payroll}/reverse', [PayrollController::class, 'reverse'])
    ->middleware(['auth', 'permission:payroll.reverse'])
    ->name('payroll.reverse');

Route::middleware(['auth', 'permission:sales.create'])
    ->prefix('/sales')
    ->name('sales.')
    ->group(function (): void {
        Route::get('/promotions', [PromotionController::class, 'index'])->name('promotions.index');
        Route::post('/promotions', [PromotionController::class, 'store'])->name('promotions.store');
        Route::put('/promotions/{promotion}', [PromotionController::class, 'update'])->whereNumber('promotion')->name('promotions.update');
        Route::patch('/promotions/{promotion}/status', [PromotionController::class, 'updateStatus'])->whereNumber('promotion')->name('promotions.status');
        Route::get('/create', [SaleController::class, 'create'])->name('create');
        Route::get('/pos/products', [SaleController::class, 'products'])->name('pos.products');
        Route::get('/pos/promotions', [SaleController::class, 'promotions'])->name('pos.promotions');
        Route::get('/pos/customers', [SaleController::class, 'customers'])->name('pos.customers');
        Route::post('/', [SaleController::class, 'store'])->name('store');
    });

Route::middleware(['auth', 'permission:sales.view'])
    ->prefix('/sales')
    ->name('sales.')
    ->group(function (): void {
        Route::get('/', [SaleController::class, 'index'])->name('index');
        Route::get('/{sale}', [SaleController::class, 'show'])->name('show');
    });

Route::post('/sales/{sale}/payments', [SalePaymentController::class, 'store'])
    ->middleware(['auth', 'permission:sales.create'])
    ->name('sales.payments.store');

Route::post('/sales/{sale}/reversal', [SaleController::class, 'reverse'])
    ->middleware(['auth', 'permission:sales.void'])->name('sales.reverse');

Route::middleware(['auth', 'permission:purchasing.manage'])
    ->prefix('/purchasing')
    ->name('purchasing.')
    ->group(function (): void {
        Route::post('/suppliers', [SupplierController::class, 'store'])->name('suppliers.store');
        Route::get('/suppliers/create', [SupplierController::class, 'create'])->name('suppliers.create');
        Route::get('/suppliers/{supplier}/edit', [SupplierController::class, 'edit'])->whereNumber('supplier')->name('suppliers.edit');
        Route::put('/suppliers/{supplier}', [SupplierController::class, 'update'])->whereNumber('supplier')->name('suppliers.update');
        Route::get('/orders/create', [PurchaseOrderController::class, 'create'])->name('orders.create');
        Route::post('/orders', [PurchaseOrderController::class, 'store'])->name('orders.store');
        Route::post('/orders/{purchaseOrder}/submit', [PurchaseOrderController::class, 'submitDraft'])->whereNumber('purchaseOrder')->name('orders.submit');
        Route::post('/orders/{purchaseOrder}/cancel', [PurchaseOrderController::class, 'cancel'])->whereNumber('purchaseOrder')->name('orders.cancel');
    });

Route::middleware(['auth', 'permission:purchasing.view'])
    ->prefix('/purchasing')
    ->name('purchasing.')
    ->group(function (): void {
        Route::get('/suppliers', [SupplierController::class, 'index'])->name('suppliers.index');
        Route::get('/orders', [PurchaseOrderController::class, 'index'])->name('orders.index');
        Route::get('/orders/{purchaseOrder}', [PurchaseOrderController::class, 'show'])->name('orders.show');
        Route::get('/history', [PurchaseHistoryController::class, 'index'])->name('history.index');
    });

Route::get('/purchasing/orders/{purchaseOrder}/receipts/create', [PurchaseOrderController::class, 'receiptForm'])
    ->middleware(['auth', 'permission:purchasing.receive'])->name('purchasing.orders.receipts.create');
Route::get('/purchasing/orders/{purchaseOrder}/payments/create', [PurchaseOrderController::class, 'paymentForm'])
    ->middleware(['auth', 'permission:finance.manage'])->name('purchasing.orders.payments.create');
Route::post('/purchasing/orders/{purchaseOrder}/payments', [PurchaseOrderController::class, 'pay'])
    ->middleware(['auth', 'permission:finance.manage'])->name('purchasing.orders.payments.store');
Route::get('/purchasing/orders/{purchaseOrder}/returns/create', [PurchaseOrderController::class, 'returnForm'])
    ->middleware(['auth'])->name('purchasing.orders.returns.create');
Route::post('/purchasing/orders/{purchaseOrder}/returns', [PurchaseOrderController::class, 'returnGoods'])
    ->middleware(['auth'])->name('purchasing.orders.returns.store');

Route::middleware(['auth', 'permission:customers.manage'])
    ->prefix('/customers')
    ->name('customers.')
    ->group(function (): void {
        Route::get('/', [CustomerController::class, 'index'])->name('index');
        Route::post('/', [CustomerController::class, 'store'])->name('store');
    });

Route::middleware(['auth', 'permission:services.create'])
    ->prefix('/services')
    ->name('services.')
    ->group(function (): void {
        Route::get('/create', [ServiceJobController::class, 'create'])->name('create');
        Route::post('/', [ServiceJobController::class, 'store'])->name('store');
    });

Route::get('/services/available-employees', [ServiceJobController::class, 'availableEmployees'])
    ->middleware(['auth', 'permission:services.assign'])
    ->name('services.available-employees');

Route::middleware(['auth', 'permission:services.view'])
    ->prefix('/services')
    ->name('services.')
    ->group(function (): void {
        Route::get('/', [ServiceJobController::class, 'index'])->name('index');
        Route::get('/status-updates', [ServiceJobController::class, 'statusUpdates'])->name('status-updates');
    });

Route::put('/services/{serviceJob}/billing', [ServiceJobController::class, 'updateBilling'])
    ->middleware(['auth', 'permission:services.bill'])
    ->name('services.billing.update');

Route::middleware(['auth', 'permission:services.manage'])
    ->prefix('/services/catalog')
    ->name('services.catalog.')
    ->group(function (): void {
        Route::get('/', [ServiceCatalogController::class, 'index'])->name('index');
        Route::post('/', [ServiceCatalogController::class, 'store'])->name('store');
        Route::put('/{service}', [ServiceCatalogController::class, 'update'])->whereNumber('service')->name('update');
    });

Route::get('/services/{serviceJob}', [ServiceJobController::class, 'show'])
    ->middleware('auth')
    ->name('services.show');

Route::get('/services/{serviceJob}/availability', [ServiceJobController::class, 'scheduledAvailability'])
    ->middleware(['auth', 'permission:services.assign'])->name('services.availability');
Route::patch('/services/{serviceJob}', [ServiceJobController::class, 'updateIntake'])
    ->middleware(['auth', 'permission:services.update'])->name('services.intake.update');

Route::post('/services/{serviceJob}/assignments', [ServiceJobController::class, 'assign'])
    ->middleware(['auth', 'permission:services.assign'])
    ->name('services.assignments.store');
Route::put('/services/{serviceJob}/schedule', [ServiceJobController::class, 'schedule'])
    ->middleware(['auth', 'permission:services.assign'])
    ->name('services.schedule');
Route::post('/services/{serviceJob}/updates', [ServiceJobController::class, 'update'])
    ->middleware('auth')
    ->name('services.updates.store');
Route::post('/services/{serviceJob}/attachments', [ServiceJobAttachmentController::class, 'store'])
    ->middleware('auth')
    ->name('services.attachments.store');
Route::get('/services/{serviceJob}/attachments/{attachment}', [ServiceJobAttachmentController::class, 'download'])
    ->whereNumber('attachment')
    ->middleware('auth')
    ->name('services.attachments.download');
Route::post('/services/{serviceJob}/parts', [ServiceJobController::class, 'recordPart'])
    ->middleware(['auth', 'permission:services.parts.record'])
    ->name('services.parts.store');
Route::delete('/services/{serviceJob}/parts/{servicePartUsed}', [ServiceJobController::class, 'removePart'])
    ->middleware(['auth', 'permission:services.parts.record'])
    ->name('services.parts.destroy');
Route::post('/services/{serviceJob}/sales-order', [ServiceJobController::class, 'createOrder'])
    ->middleware(['auth', 'permission:services.bill'])
    ->name('services.orders.store');
Route::post('/services/{serviceJob}/release', [ServiceJobController::class, 'release'])
    ->middleware(['auth', 'permission:services.bill'])
    ->name('services.release');

Route::post('/purchasing/orders/{purchaseOrder}/receipts', [PurchaseOrderController::class, 'receive'])
    ->middleware(['auth', 'permission:purchasing.receive'])
    ->name('purchasing.orders.receipts.store');
