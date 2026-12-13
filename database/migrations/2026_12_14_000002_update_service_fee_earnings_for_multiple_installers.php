<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('employee_service_fee_earnings', function (Blueprint $table): void {
            $table->dropUnique('employee_service_fee_earnings_service_job_id_unique');
            $table->unique(
                ['service_job_id', 'employee_id'],
                'employee_service_fee_earnings_job_employee_unique',
            );
        });
    }

    public function down(): void
    {
        throw new RuntimeException(
            'Per-employee installation compensation history must be preserved; use a forward migration instead.',
        );
    }
};
