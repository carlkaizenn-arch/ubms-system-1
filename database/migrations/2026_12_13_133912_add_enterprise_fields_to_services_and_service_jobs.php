<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('services', function (Blueprint $table): void {
            $table->string('job_type', 20)->default('repair');
            $table->index(['job_type', 'is_active'], 'services_type_active_index');
        });

        Schema::table('service_jobs', function (Blueprint $table): void {
            $table->text('device_condition')->nullable();
            $table->text('accessories_received')->nullable();
            $table->text('diagnosis')->nullable();
            $table->text('site_requirements')->nullable();
            $table->decimal('service_discount', 14, 2)->default(0);
        });

        Schema::table('employees', function (Blueprint $table): void {
            $table->json('service_specializations')->nullable();
        });
    }

    public function down(): void
    {
        throw new RuntimeException(
            'Service catalog, job, and employee configuration data must be preserved; use a forward migration instead.',
        );
    }
};
