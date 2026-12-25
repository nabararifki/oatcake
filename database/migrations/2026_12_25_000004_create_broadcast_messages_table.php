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
        Schema::create('broadcast_messages', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')
                ->constrained('companies')
                ->cascadeOnDelete();
            $table->foreignId('sender_user_id')
                ->constrained('users')
                ->cascadeOnDelete();
            $table->string('title', 150)->nullable();
            $table->text('body');
            $table->string('target_scope', 20);
            $table->foreignId('department_id')
                ->nullable()
                ->constrained('departments')
                ->nullOnDelete();
            $table->string('trigger_mode', 20);
            $table->date('valid_date');
            $table->timestampsTz();

            $table->index(['company_id', 'valid_date', 'trigger_mode'], 'broadcast_msgs_company_date_trigger_idx');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('broadcast_messages');
    }
};
