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
        Schema::create('attendance_reminder_logs', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')
                ->constrained('companies')
                ->cascadeOnDelete();
            $table->foreignId('work_schedule_id')
                ->constrained('work_schedules')
                ->cascadeOnDelete();
            $table->foreignId('user_id')
                ->constrained('users')
                ->cascadeOnDelete();
            $table->string('reminder_type', 20);
            $table->timestampTz('scheduled_for_at');
            $table->timestampTz('sent_at');
            $table->timestampsTz();

            $table->unique(['work_schedule_id', 'reminder_type'], 'att_reminder_logs_schedule_type_unique');
            $table->index(['company_id', 'user_id'], 'att_reminder_logs_company_user_idx');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('attendance_reminder_logs');
    }
};
