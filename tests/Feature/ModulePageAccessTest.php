<?php

namespace Tests\Feature;

use App\Models\Role;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\TestWith;
use Tests\TestCase;

class ModulePageAccessTest extends TestCase
{
    use RefreshDatabase;

    private const PAGES = [
        'shared' => ['dashboard', 'analytics.index', 'analytics.alerts'],
        'cashier' => [
            'sales.index', 'sales.create', 'sales.pos.products', 'sales.pos.customers',
            'customers.index', 'services.index', 'services.create', 'services.status-updates',
            'inventory.products.index', 'inventory.categories.index', 'inventory.units.index',
            'inventory.warehouses.index', 'inventory.store-inventory.index',
            'inventory.warehouse-inventory.index', 'inventory.movements.index', 'inventory.transfers.index',
            'inventory.adjustments.index',
        ],
        'hr_staff' => [
            'employees.index', 'employees.create', 'attendance.index', 'payroll.index', 'leave.index',
            'reports.sales', 'reports.sales.data', 'finance.overview', 'finance.overview.data',
            'finance.payments', 'finance.refunds', 'finance.expenses', 'finance.purchases-payables',
            'finance.reports', 'finance.sales-revenue', 'finance.cash-advances.index',
            'finance.cash-advances.create',
        ],
        'administrator' => [
            'admin.settings.index', 'admin.users.index', 'admin.db-info',
            'finance.expenses.create', 'inventory.products.create', 'inventory.categories.create',
            'inventory.units.create', 'inventory.warehouses.create',
            'inventory.adjustments.create', 'inventory.transfers.create', 'services.catalog.index',
            'purchasing.orders.index', 'purchasing.orders.create', 'purchasing.suppliers.index',
        ],
    ];

    private const CREATE_ACTIONS = [
        'cashier' => ['sales.store', 'customers.store', 'services.store'],
        'hr_staff' => ['employees.store', 'attendance.store', 'payroll.periods.store'],
        'administrator' => [
            'finance.expenses.store', 'inventory.products.store', 'inventory.adjustments.store',
            'inventory.transfers.store', 'purchasing.orders.store', 'purchasing.suppliers.store',
            'services.catalog.store',
        ],
    ];

    #[TestWith(['administrator'])]
    #[TestWith(['cashier'])]
    #[TestWith(['hr_staff'])]
    public function test_main_pages_render_or_deny_access_with_no_business_records(string $role): void
    {
        $this->seed();
        $this->withoutVite();
        $user = User::factory()->create();
        $user->roles()->attach(Role::query()->where('name', $role)->sole());
        $this->actingAs($user);

        foreach (self::PAGES as $audience => $routes) {
            $status = in_array($audience, ['shared', $role], true) || $role === 'administrator' ? 200 : 403;

            foreach ($routes as $route) {
                $parameters = $route === 'services.status-updates' ? ['since' => now()->subMinute()->toIso8601String()] : [];
                $this->assertSame($status, $this->get(route($route, $parameters))->getStatusCode(), "$role visiting $route");
            }
        }
    }

    #[TestWith(['administrator'])]
    #[TestWith(['cashier'])]
    #[TestWith(['hr_staff'])]
    public function test_main_create_actions_reject_empty_input_or_deny_access(string $role): void
    {
        $this->seed();
        $user = User::factory()->create();
        $user->roles()->attach(Role::query()->where('name', $role)->sole());
        $this->actingAs($user);

        foreach (self::CREATE_ACTIONS as $audience => $routes) {
            $status = $audience === $role || $role === 'administrator' ? 422 : 403;

            foreach ($routes as $route) {
                $this->assertSame($status, $this->postJson(route($route), [])->getStatusCode(), "$role submitting $route");
            }
        }
    }

    public function test_invalid_record_ids_return_not_found(): void
    {
        $this->seed();
        $admin = User::factory()->create();
        $admin->roles()->attach(Role::query()->where('name', 'administrator')->sole());
        $this->actingAs($admin);

        foreach (['inventory.products.show', 'sales.show', 'services.show', 'payroll.payslip'] as $route) {
            $this->get(route($route, 'invalid'))->assertNotFound();
            $this->get(route($route, '9223372036854775808'))->assertNotFound();
        }

        $this->putJson(route('admin.users.update', $admin->id.'e0'), [])->assertNotFound();
    }
}
