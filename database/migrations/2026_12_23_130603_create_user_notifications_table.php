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
        Schema::create('user_notifications', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $table->string('event_key', 160);
            $table->string('active_key', 160)->nullable();
            $table->string('severity', 20);
            $table->string('module', 40);
            $table->string('title', 180);
            $table->text('description');
            $table->string('action_url', 2048)->nullable();
            $table->string('entity_type', 80)->nullable();
            $table->unsignedBigInteger('entity_id')->nullable();
            $table->timestamp('read_at')->nullable();
            $table->timestamp('resolved_at')->nullable();
            $table->timestamps();
            $table->unique(['user_id', 'active_key'], 'user_notifications_active_unique');
            $table->index(['user_id', 'read_at', 'created_at'], 'user_notifications_unread_recent');
            $table->index(['user_id', 'module', 'resolved_at'], 'user_notifications_module_state');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('user_notifications');
    }
};
