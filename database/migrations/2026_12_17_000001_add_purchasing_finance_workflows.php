<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('purchase_orders', function (Blueprint $table): void {
            $table->string('submission_key', 64)->nullable()->unique();
            $table->timestamp('cancelled_at')->nullable();
            $table->foreignId('cancelled_by')->nullable()->constrained('users')->nullOnDelete();
            $table->string('cancellation_reason', 500)->nullable();
            $table->decimal('discount_amount', 14, 2)->default(0);
            $table->decimal('tax_rate', 5, 2)->default(0);
            $table->unsignedSmallInteger('payment_terms_days')->default(0);
            $table->foreignId('receiving_location_id')->nullable()->constrained('warehouse_locations')->restrictOnDelete();
        });

        Schema::table('purchase_receipts', function (Blueprint $table): void {
            $table->string('delivery_reference', 120)->nullable();
            $table->string('idempotency_key', 64)->nullable()->unique();
        });

        Schema::create('supplier_payments', function (Blueprint $table): void {
            $table->id();
            $table->string('payment_number', 60)->unique();
            $table->string('idempotency_key', 64)->unique();
            $table->foreignId('supplier_id')->constrained()->restrictOnDelete();
            $table->foreignId('purchase_order_id')->constrained()->restrictOnDelete();
            $table->decimal('amount', 14, 2);
            $table->string('method', 40);
            $table->string('reference_number', 120)->nullable();
            $table->timestamp('paid_at');
            $table->foreignId('recorded_by')->nullable()->constrained('users')->nullOnDelete();
            $table->text('notes')->nullable();
            $table->timestamps();
            $table->index(['supplier_id', 'paid_at']);
            $table->index(['purchase_order_id', 'paid_at']);
        });

        Schema::create('purchase_returns', function (Blueprint $table): void {
            $table->id();
            $table->string('return_number', 60)->unique();
            $table->string('idempotency_key', 64)->nullable()->unique();
            $table->foreignId('purchase_order_id')->constrained()->restrictOnDelete();
            $table->foreignId('location_id')->constrained('warehouse_locations')->restrictOnDelete();
            $table->foreignId('returned_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('returned_at');
            $table->string('reason', 500);
            $table->timestamps();
            $table->index(['purchase_order_id', 'returned_at']);
        });

        Schema::create('purchase_return_items', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('purchase_return_id')->constrained()->restrictOnDelete();
            $table->foreignId('purchase_order_item_id')->constrained()->restrictOnDelete();
            $table->foreignId('product_id')->constrained()->restrictOnDelete();
            $table->decimal('quantity', 14, 3);
            $table->decimal('unit_cost', 14, 2);
            $table->decimal('line_total', 14, 2);
            $table->timestamps();
            $table->index(['purchase_order_item_id', 'purchase_return_id'], 'purchase_return_items_order_item_index');
        });
    }

    public function down(): void
    {
        throw new LogicException('Purchasing receipts, payments, and returns are permanent financial audit records.');
    }
};
