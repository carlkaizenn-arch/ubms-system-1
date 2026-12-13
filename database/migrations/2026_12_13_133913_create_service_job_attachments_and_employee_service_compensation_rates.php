<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('service_job_attachments', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('service_job_id')->constrained()->restrictOnDelete();
            $table->string('original_name', 255);
            $table->string('file_path', 512)->unique();
            $table->string('mime_type', 120);
            $table->unsignedBigInteger('size_bytes');
            $table->foreignId('uploaded_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('uploaded_at');
            $table->timestamps();
            $table->index(['service_job_id', 'uploaded_at']);
        });

        Schema::create('employee_service_compensation_rates', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('employee_id')->constrained()->restrictOnDelete();
            $table->foreignId('service_id')->constrained('services')->restrictOnDelete();
            $table->decimal('amount', 14, 2);
            $table->timestamps();
            $table->unique(['employee_id', 'service_id'], 'employee_service_rate_unique');
        });
    }

    public function down(): void
    {
        throw new RuntimeException(
            'Service-job attachments and employee compensation rates must be preserved; use a forward migration instead.',
        );
    }
};
