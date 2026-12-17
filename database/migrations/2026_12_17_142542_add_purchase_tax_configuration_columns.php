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
        Schema::table('suppliers', function (Blueprint $table): void {
            // Existing supplier records have not been verified for VAT registration.
            $table->boolean('vat_registered')->default(false);
            $table->string('default_tax_classification', 30)->default('non_vat');
            $table->string('default_pricing_mode', 20)->default('exclusive');
        });

        Schema::table('products', function (Blueprint $table): void {
            $table->string('purchase_tax_classification', 30)->nullable();
            $table->decimal('purchase_tax_rate', 5, 2)->nullable();
            $table->boolean('purchase_price_includes_tax')->nullable();
        });

        Schema::table('purchase_orders', function (Blueprint $table): void {
            $table->boolean('allow_vat')->default(false);
            $table->decimal('taxable_amount', 14, 2)->default(0);
            $table->decimal('zero_rated_amount', 14, 2)->default(0);
            $table->decimal('vat_exempt_amount', 14, 2)->default(0);
            $table->decimal('non_vat_amount', 14, 2)->default(0);
            $table->decimal('standard_vat_rate', 5, 2)->default(12);
        });

        Schema::table('purchase_order_items', function (Blueprint $table): void {
            $table->string('tax_classification', 30)->default('non_vat');
            $table->decimal('tax_rate', 5, 2)->default(0);
            $table->boolean('price_includes_tax')->default(false);
            $table->decimal('discount_amount', 14, 2)->default(0);
            $table->decimal('net_amount', 14, 2)->default(0);
            $table->decimal('tax_amount', 14, 2)->default(0);
            $table->decimal('total_amount', 14, 2)->default(0);
        });

        Schema::table('purchase_return_items', function (Blueprint $table): void {
            $table->decimal('net_amount', 14, 2)->default(0);
            $table->decimal('tax_amount', 14, 2)->default(0);
            $table->decimal('total_amount', 14, 2)->default(0);
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('purchase_order_items', function (Blueprint $table): void {
            $table->dropColumn(['tax_classification', 'tax_rate', 'price_includes_tax', 'discount_amount', 'net_amount', 'tax_amount', 'total_amount']);
        });

        Schema::table('purchase_return_items', function (Blueprint $table): void {
            $table->dropColumn(['net_amount', 'tax_amount', 'total_amount']);
        });

        Schema::table('purchase_orders', function (Blueprint $table): void {
            $table->dropColumn(['allow_vat', 'taxable_amount', 'zero_rated_amount', 'vat_exempt_amount', 'non_vat_amount']);
        });

        Schema::table('products', function (Blueprint $table): void {
            $table->dropColumn(['purchase_tax_classification', 'purchase_tax_rate', 'purchase_price_includes_tax']);
        });

        Schema::table('suppliers', function (Blueprint $table): void {
            $table->dropColumn(['vat_registered', 'default_tax_classification', 'default_pricing_mode']);
        });
    }
};
