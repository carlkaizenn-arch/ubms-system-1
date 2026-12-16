<?php

use Database\Seeders\RolePermissionSeeder;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        if (DB::table('roles')->exists()) {
            (new RolePermissionSeeder)->run(preserveExisting: true);
        }
    }

    public function down(): void
    {
        // Keep assigned roles and permissions when rolling back application code.
    }
};
