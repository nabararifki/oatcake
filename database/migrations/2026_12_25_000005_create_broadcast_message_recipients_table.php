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
        Schema::create('broadcast_message_recipients', function (Blueprint $table) {
            $table->id();
            $table->foreignId('broadcast_message_id')
                ->constrained('broadcast_messages')
                ->cascadeOnDelete();
            $table->foreignId('company_id')
                ->constrained('companies')
                ->cascadeOnDelete();
            $table->foreignId('user_id')
                ->constrained('users')
                ->cascadeOnDelete();
            $table->string('status', 20)->default('pending');
            $table->string('delivery_mode', 30)->nullable();
            $table->foreignId('user_notification_id')
                ->nullable()
                ->constrained('user_notifications')
                ->nullOnDelete();
            $table->timestampTz('delivered_at')->nullable();
            $table->timestampTz('read_at')->nullable();
            $table->timestampsTz();

            $table->unique(['broadcast_message_id', 'user_id'], 'broadcast_recip_msg_user_unique');
            $table->index(['user_id', 'status'], 'broadcast_recip_user_status_idx');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('broadcast_message_recipients');
    }
};
