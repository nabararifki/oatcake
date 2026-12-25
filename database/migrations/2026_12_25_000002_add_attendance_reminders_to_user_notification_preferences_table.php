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
        Schema::table('user_notification_preferences', function (Blueprint $table) {
            $table->boolean('clock_in_reminder_enabled')->default(true)->after('web_push_preferences');
            $table->smallInteger('clock_in_reminder_offset_minutes')->default(-15)->after('clock_in_reminder_enabled');
            $table->boolean('clock_out_reminder_enabled')->default(false)->after('clock_in_reminder_offset_minutes');
            $table->smallInteger('clock_out_reminder_offset_minutes')->default(0)->after('clock_out_reminder_enabled');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('user_notification_preferences', function (Blueprint $table) {
            $table->dropColumn([
                'clock_in_reminder_enabled',
                'clock_in_reminder_offset_minutes',
                'clock_out_reminder_enabled',
                'clock_out_reminder_offset_minutes',
            ]);
        });
    }
};
