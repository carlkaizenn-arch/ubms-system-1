<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('sales', function (Blueprint $table): void {
            $table->foreignId('promotion_id')->nullable()->after('discount_amount')->constrained('promotions')->nullOnDelete();
            $table->string('promotion_name', 120)->nullable()->after('promotion_id');
            $table->decimal('promotion_discount_amount', 14, 2)->default(0)->after('promotion_name');
        });

        Schema::table('sale_items', function (Blueprint $table): void {
            $table->foreignId('promotion_id')->nullable()->after('discount_amount')->constrained('promotions')->nullOnDelete();
            $table->string('promotion_name', 120)->nullable()->after('promotion_id');
            $table->decimal('promotion_discount_amount', 14, 2)->default(0)->after('promotion_name');
        });
    }

    public function down(): void
    {
        Schema::table('sale_items', function (Blueprint $table): void {
            $table->dropConstrainedForeignId('promotion_id');
            $table->dropColumn(['promotion_name', 'promotion_discount_amount']);
        });

        Schema::table('sales', function (Blueprint $table): void {
            $table->dropConstrainedForeignId('promotion_id');
            $table->dropColumn(['promotion_name', 'promotion_discount_amount']);
        });
    }
};
