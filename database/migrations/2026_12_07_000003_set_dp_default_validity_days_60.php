<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        DB::table('leave_types')
            ->where('code', 'DP')
            ->update([
                'validity_days' => 60,
                'updated_at' => now(),
            ]);
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        DB::table('leave_types')
            ->where('code', 'DP')
            ->where('validity_days', 60)
            ->update([
                'validity_days' => null,
                'updated_at' => now(),
            ]);
    }
};
