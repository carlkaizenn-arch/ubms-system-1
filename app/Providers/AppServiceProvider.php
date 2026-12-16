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
use App\Models\User;
use App\Observers\AnalyticsSummaryObserver;
use Illuminate\Auth\Notifications\ResetPassword;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Route;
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
        Gate::define('administer-ubms', fn (User $user): bool => $user->hasRole('administrator'));

        foreach ([
            'attachment', 'cashAdvance', 'category', 'document', 'employee', 'expense',
            'leaveHoliday', 'leaveRequest', 'leaveType', 'payroll', 'period', 'product',
            'purchaseOrder', 'sale', 'service', 'serviceJob', 'servicePartUsed',
            'transfer', 'unit', 'user', 'warehouse',
        ] as $parameter) {
            Route::bind($parameter, static function (string $value): string {
                // PostgreSQL rejects malformed and out-of-range bigint values before it can return an empty result.
                abort_unless(ctype_digit($value), 404);

                $id = ltrim($value, '0');
                abort_if(filter_var($id, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]) === false, 404);

                return $id;
            });
        }

        ResetPassword::createUrlUsing(fn (User $user, string $token): string => rtrim(
            (string) config('app.url'),
            '/',
        ).route('password.reset', [
            'token' => $token,
            'email' => $user->getEmailForPasswordReset(),
        ], false));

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
