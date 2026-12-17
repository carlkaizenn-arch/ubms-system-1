<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('stock_counts', function (Blueprint $table): void {
            $table->id();
            $table->string('count_number', 80)->unique();
            $table->foreignId('location_id')->constrained('warehouse_locations')->restrictOnDelete();
            $table->string('status', 24)->default('counting');
            $table->text('reason')->nullable();
            $table->foreignId('created_by')->constrained('users')->restrictOnDelete();
            $table->timestamp('submitted_at')->nullable();
            $table->foreignId('approved_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('approved_at')->nullable();
            $table->timestamps();
            $table->index(['status', 'created_at'], 'stock_counts_status_created_index');
        });

        Schema::create('stock_count_items', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('stock_count_id')->constrained('stock_counts')->cascadeOnDelete();
            $table->foreignId('product_id')->constrained()->restrictOnDelete();
            $table->decimal('expected_quantity', 14, 3);
            $table->decimal('counted_quantity', 14, 3)->nullable();
            $table->foreignId('applied_movement_id')->nullable()->constrained('inventory_movements')->nullOnDelete();
            $table->timestamps();
            $table->unique(['stock_count_id', 'product_id'], 'stock_count_items_count_product_unique');
            $table->index(['product_id', 'stock_count_id'], 'stock_count_items_product_count_index');
        });
    }

    public function down(): void
    {
        throw new RuntimeException(
            'Stock count sessions and their approval audit trail are retained; rollback is disabled to prevent data loss.',
        );
    }
};
