<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('service_jobs', function (Blueprint $table): void {
            $table->string('service_category', 80)->nullable();
            $table->string('additional_charge_description', 255)->nullable();
            $table->decimal('additional_charge_amount', 14, 2)->default(0);
        });
    }

    public function down(): void
    {
        throw new RuntimeException(
            'Service-job category and charge data must be preserved; use a forward migration instead.',
        );
    }
};
