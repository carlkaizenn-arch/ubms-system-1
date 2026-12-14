<?php

namespace App\Providers;

use App\Models\ActivityLog;
use App\Models\Attendance;
use App\Models\CashAdvance;
use App\Models\CashAdvanceTransaction;
use App\Models\Customer;
use App\Models\Employee;
use App\Models\Expense;
use App\Models\InventoryMovement;
use App\Models\Payment;
use App\Models\Product;
use App\Models\PurchaseOrder;
use App\Models\PurchaseOrderItem;
use App\Models\PurchaseReceipt;
use App\Models\PurchaseReceiptItem;
use App\Models\Sale;
use App\Models\SaleItem;
use App\Models\ServiceAssignment;
use App\Models\ServiceJob;
use App\Models\ServiceJobInstalledUnit;
use App\Models\ServiceJobUpdate;
use App\Models\ServicePartUsed;
use App\Models\SystemSetting;
use App\Observers\AnalyticsSummaryObserver;
use Illuminate\Support\Facades\View;
use Illuminate\Support\ServiceProvider;
use Illuminate\View\View as ViewInstance;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        //
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        foreach ([
            ActivityLog::class,
            Attendance::class,
            CashAdvance::class,
            CashAdvanceTransaction::class,
            Customer::class,
            Employee::class,
            Expense::class,
            InventoryMovement::class,
            Payment::class,
            Product::class,
            PurchaseOrder::class,
            PurchaseOrderItem::class,
            PurchaseReceipt::class,
            PurchaseReceiptItem::class,
            Sale::class,
            SaleItem::class,
            ServiceAssignment::class,
            ServiceJob::class,
            ServiceJobInstalledUnit::class,
            ServiceJobUpdate::class,
            ServicePartUsed::class,
        ] as $model) {
            $model::observe(AnalyticsSummaryObserver::class);
        }

        View::composer(['layouts.app', 'sales.show'], function (ViewInstance $view): void {
            $view->with('companyProfile', SystemSetting::companyProfile());
        });
    }
}
