<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('predictions', function (Blueprint $table): void {
            $table->id();
            $table->string('module', 30);
            $table->string('entity_type', 30);
            $table->unsignedBigInteger('entity_id')->nullable();
            $table->string('metric', 60);
            $table->date('period_start');
            $table->date('period_end');
            $table->decimal('predicted_value', 22, 4)->nullable();
            $table->decimal('lower_bound', 22, 4)->nullable();
            $table->decimal('upper_bound', 22, 4)->nullable();
            $table->string('label')->nullable();
            $table->timestamp('generated_at');
            $table->index(['module', 'metric', 'entity_id', 'period_start'], 'predictions_module_metric_entity_period');
        });

        Schema::create('prediction_accuracy', function (Blueprint $table): void {
            $table->id();
            $table->string('module', 30);
            $table->string('series', 100);
            $table->date('validation_start');
            $table->date('validation_end');
            $table->unsignedSmallInteger('sample_size');
            $table->decimal('mae', 22, 4);
            $table->decimal('mape', 20, 4)->nullable();
            $table->timestamp('generated_at');
            $table->index(['module', 'series']);
        });

        Schema::create('analytics_alerts', function (Blueprint $table): void {
            $table->id();
            $table->string('module', 30);
            $table->string('entity_type', 30);
            $table->unsignedBigInteger('entity_id')->nullable();
            $table->text('message');
            $table->unsignedSmallInteger('priority');
            $table->timestamp('generated_at');
            $table->index(['module', 'priority']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('analytics_alerts');
        Schema::dropIfExists('prediction_accuracy');
        Schema::dropIfExists('predictions');
    }
};
