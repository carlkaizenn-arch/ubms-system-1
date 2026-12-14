<?php

namespace Database\Seeders;

use App\Models\Permission;
use App\Models\Role;
use Illuminate\Database\Seeder;

class RolePermissionSeeder extends Seeder
{
    public function run(): void
    {
        $permissions = [
            'dashboard.view' => ['dashboard', 'View dashboard'],
            'inventory.view' => ['inventory', 'View inventory'],
            'inventory.manage' => ['inventory', 'Manage inventory'],
            'inventory.adjust' => ['inventory', 'Adjust stock'],
            'purchasing.view' => ['purchasing', 'View purchasing'],
            'purchasing.manage' => ['purchasing', 'Manage purchase orders'],
            'purchasing.receive' => ['purchasing', 'Receive purchased goods'],
            'sales.view' => ['sales', 'View sales'],
            'sales.create' => ['sales', 'Create sales'],
            'sales.void' => ['sales', 'Void sales'],
            'sales.return' => ['sales', 'Process returns'],
            'customers.manage' => ['customers', 'Manage customers'],
            'services.view' => ['services', 'View service jobs'],
            'services.create' => ['services', 'Create service jobs'],
            'services.assign' => ['services', 'Assign technicians'],
            'services.update' => ['services', 'Update assigned service jobs'],
            'services.parts.record' => ['services', 'Record parts used'],
            'services.bill' => ['services', 'Bill completed service jobs'],
            'services.manage' => ['services', 'Manage service categories and rates'],
            'employees.view' => ['employees', 'View employee profiles'],
            'employees.manage' => ['employees', 'Manage employees'],
            'attendance.view' => ['attendance', 'View attendance'],
            'attendance.manage' => ['attendance', 'Manage attendance'],
            'leave.view' => ['leave', 'View leave requests'],
            'leave.request' => ['leave', 'Request personal leave'],
            'leave.manage' => ['leave', 'Review leave requests'],
            'payroll.view' => ['payroll', 'View payroll'],
            'payroll.manage' => ['payroll', 'Manage payroll'],
            'reports.view' => ['reports', 'View and export reports'],
            'analytics.view' => ['analytics', 'View analytics'],
            'finance.view' => ['finance', 'View finance records and reports'],
            'finance.manage' => ['finance', 'Manage finance expenses'],
            'cash_advances.view' => ['finance', 'View employee cash advances'],
            'cash_advances.request' => ['finance', 'Request employee cash advances'],
            'cash_advances.manage' => ['finance', 'Approve, release, and record cash advances'],
            'payroll.reverse' => ['payroll', 'Reverse finalized payroll'],
            'settings.manage' => ['settings', 'Manage system settings'],
            'users.manage' => ['users', 'Manage user accounts and roles'],
            'activity_logs.view' => ['activity_logs', 'View audit logs'],
        ];

        $permissionIds = [];

        foreach ($permissions as $name => [$module, $label]) {
            $permission = Permission::query()->updateOrCreate(
                ['name' => $name],
                ['module' => $module, 'label' => $label],
            );
            $permissionIds[$name] = $permission->id;
        }

        $allPermissions = array_values($permissionIds);
        $rolePermissions = [
            'administrator' => $allPermissions,
            'cashier' => $this->ids($permissionIds, [
                'dashboard.view',
                'inventory.view',
                'sales.view',
                'sales.create',
                'sales.void',
                'sales.return',
                'customers.manage',
                'services.view',
                'services.create',
                'services.assign',
                'services.update',
                'services.parts.record',
                'services.bill',
                'leave.request',
            ]),
            'hr_staff' => $this->ids($permissionIds, [
                'dashboard.view',
                'employees.view',
                'employees.manage',
                'attendance.view',
                'attendance.manage',
                'leave.view',
                'leave.request',
                'leave.manage',
                'payroll.view',
                'payroll.manage',
                'reports.view',
                'finance.view',
                'cash_advances.view',
                'cash_advances.request',
            ]),
        ];

        $labels = [
            'administrator' => ['Admin', 'Full access to business modules and system configuration.'],
            'cashier' => ['Cashier', 'Point-of-sale, customer, and service intake access.'],
            'hr_staff' => ['HR', 'Employee, attendance, leave, and payroll access.'],
        ];

        foreach ($rolePermissions as $name => $ids) {
            [$label, $description] = $labels[$name];
            $role = Role::query()->updateOrCreate(
                ['name' => $name],
                ['label' => $label, 'description' => $description, 'is_system' => true],
            );
            $role->permissions()->sync($ids);
        }
    }

    /**
     * @param  array<string, int>  $permissionIds
     * @param  list<string>  $names
     * @return list<int>
     */
    private function ids(array $permissionIds, array $names): array
    {
        return array_map(fn (string $name): int => $permissionIds[$name], $names);
    }
}
