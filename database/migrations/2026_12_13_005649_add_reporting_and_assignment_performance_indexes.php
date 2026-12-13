<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::table('expenses', function (Blueprint $table): void {
            $table->index(['status', 'incurred_on'], 'expenses_status_incurred_index');
        });

        Schema::table('purchase_orders', function (Blueprint $table): void {
            $table->index(['status', 'id'], 'purchase_orders_status_id_index');
        });

        Schema::table('payments', function (Blueprint $table): void {
            $table->index(['status', 'paid_at'], 'payments_status_paid_at_index');
        });

        Schema::table('service_jobs', function (Blueprint $table): void {
            $table->index(['updated_at', 'id'], 'service_jobs_updated_id_index');
        });

        Schema::table('service_assignments', function (Blueprint $table): void {
            $table->index(['employee_id', 'ended_at'], 'service_assignments_employee_ended_index');
            $table->index(['service_job_id', 'ended_at'], 'service_assignments_job_ended_index');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('service_assignments', function (Blueprint $table): void {
            $table->dropIndex('service_assignments_job_ended_index');
            $table->dropIndex('service_assignments_employee_ended_index');
        });

        Schema::table('service_jobs', function (Blueprint $table): void {
            $table->dropIndex('service_jobs_updated_id_index');
        });

        Schema::table('payments', function (Blueprint $table): void {
            $table->dropIndex('payments_status_paid_at_index');
        });

        Schema::table('purchase_orders', function (Blueprint $table): void {
            $table->dropIndex('purchase_orders_status_id_index');
        });

        Schema::table('expenses', function (Blueprint $table): void {
            $table->dropIndex('expenses_status_incurred_index');
        });
    }
};
