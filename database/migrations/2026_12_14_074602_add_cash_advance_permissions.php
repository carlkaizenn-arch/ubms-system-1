<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        DB::transaction(function (): void {
            $now = now();
            $permissions = [
                'cash_advances.view' => 'View employee cash advances',
                'cash_advances.request' => 'Request employee cash advances',
                'cash_advances.manage' => 'Approve, release, and record cash advances',
                'payroll.reverse' => 'Reverse finalized payroll',
            ];
            $rows = [];

            foreach ($permissions as $name => $label) {
                $rows[] = [
                    'name' => $name,
                    'module' => 'finance',
                    'label' => $label,
                    'created_at' => $now,
                    'updated_at' => $now,
                ];
            }

            DB::table('permissions')->insertOrIgnore($rows);

            $permissionIds = DB::table('permissions')
                ->whereIn('name', array_keys($permissions))
                ->pluck('id', 'name');
            $roleIds = DB::table('roles')
                ->whereIn('name', ['administrator', 'hr_staff'])
                ->pluck('id', 'name');
            $rolePermissions = [
                'administrator' => array_keys($permissions),
                'hr_staff' => ['cash_advances.view', 'cash_advances.request'],
            ];
            $assignments = [];

            foreach ($rolePermissions as $roleName => $permissionNames) {
                if (! $roleIds->has($roleName)) {
                    continue;
                }

                foreach ($permissionNames as $permissionName) {
                    $assignments[] = [
                        'permission_id' => $permissionIds[$permissionName],
                        'role_id' => $roleIds[$roleName],
                    ];
                }
            }

            if ($assignments !== []) {
                DB::table('permission_role')->insertOrIgnore($assignments);
            }
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        // Keep permission grants in place when rolling back application code.
    }
};
