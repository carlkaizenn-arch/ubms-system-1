<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('sales', function (Blueprint $table): void {
            $table->foreignId('approved_by')->nullable()->constrained('users')->nullOnDelete();
            $table->string('discount_program')->nullable();
            $table->text('discount_credential')->nullable();
        });
        Schema::table('sale_items', fn (Blueprint $table) => $table->boolean('vat_exempt')->default(false));
    }

    public function down(): void
    {
        Schema::table('sale_items', fn (Blueprint $table) => $table->dropColumn('vat_exempt'));
        Schema::table('sales', function (Blueprint $table): void {
            $table->dropConstrainedForeignId('approved_by');
            $table->dropColumn(['discount_program', 'discount_credential']);
        });
    }
};
