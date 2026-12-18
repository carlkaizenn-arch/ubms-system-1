<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('services', function (Blueprint $table): void {
            $table->string('pricing_method', 30)->default('fixed')->after('default_price');
        });

        Schema::create('service_job_lines', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('service_job_id')->constrained()->cascadeOnDelete();
            $table->foreignId('service_id')->nullable()->constrained()->nullOnDelete();
            $table->string('job_type', 80);
            $table->string('category', 80);
            $table->string('service_code', 60)->nullable();
            $table->string('service_name');
            $table->string('pricing_method', 30);
            $table->decimal('quantity', 12, 3)->default(1);
            $table->decimal('width', 12, 3)->nullable();
            $table->decimal('height', 12, 3)->nullable();
            $table->decimal('unit_rate', 14, 2);
            $table->decimal('line_amount', 14, 2);
            $table->decimal('discount_amount', 14, 2)->default(0);
            $table->decimal('line_total', 14, 2);
            $table->timestamps();
            $table->index(['service_job_id', 'id']);
        });

        $now = now();
        $offerings = [
            ['LFP-TARPAULIN', 'Tarpaulin', 'Large Format Printing', 'printing', 'measurement'],
            ['LFP-PANAFLEX', 'Panaflex', 'Large Format Printing', 'printing', 'measurement'],
            ['LFP-STICKER', 'Sticker', 'Large Format Printing', 'printing', 'measurement'],
            ['LFP-CANVAS', 'Canvas', 'Large Format Printing', 'printing', 'measurement'],
            ['DPP-DOCUMENT', 'Document Print', 'Document & Photo Printing', 'printing', 'per_page'],
            ['DPP-A3', 'A3 Print', 'Document & Photo Printing', 'printing', 'per_page'],
            ['DPP-PHOTO', 'Photo Print', 'Document & Photo Printing', 'printing', 'per_piece'],
            ['CST-SINTRA', 'Sintra Board', 'Custom Products', 'custom_products', 'measurement'],
            ['CST-PVC-ID', 'PVC ID', 'Custom Products', 'custom_products', 'per_piece'],
            ['CST-MUG', 'Customized Mug', 'Custom Products', 'custom_products', 'per_piece'],
            ['CST-ID-LACE', 'ID Lace', 'Custom Products', 'custom_products', 'per_piece'],
            ['CARD-BUSINESS', 'Business Card', 'Cards & Stationery', 'printing', 'per_piece'],
            ['CARD-INVITATION', 'Invitation', 'Cards & Stationery', 'printing', 'per_piece'],
            ['CARD-LAMINATION', 'Lamination', 'Cards & Stationery', 'printing', 'per_page'],
            ['TSHIRT-FULL-SUB', 'Full Sublimation', 'T-Shirt Printing', 'printing', 'per_piece'],
            ['TSHIRT-A4-SUB', 'A4 Sublimation', 'T-Shirt Printing', 'printing', 'per_piece'],
            ['TSHIRT-DTF', 'DTF Print', 'T-Shirt Printing', 'printing', 'per_piece'],
            ['TSHIRT-DARK-TRANSFER', 'Dark Transfer', 'T-Shirt Printing', 'printing', 'per_piece'],
            ['DESIGN-LOGO', 'Logo Design', 'Design Services', 'design', 'fixed'],
            ['DESIGN-INVITATION', 'Invitation Design', 'Design Services', 'design', 'fixed'],
            ['DESIGN-GRAPHIC', 'Graphic Design', 'Design Services', 'design', 'fixed'],
        ];
        foreach ($offerings as [$code, $name, $category, $jobType, $pricingMethod]) {
            DB::table('services')->insertOrIgnore([
                'service_code' => $code,
                'name' => $name,
                'category' => $category,
                'job_type' => $jobType,
                'description' => null,
                'default_price' => 0,
                'pricing_method' => $pricingMethod,
                'estimated_minutes' => null,
                'is_active' => true,
                'created_at' => $now,
                'updated_at' => $now,
            ]);
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('service_job_lines');
        Schema::table('services', function (Blueprint $table): void {
            $table->dropColumn('pricing_method');
        });
    }
};
