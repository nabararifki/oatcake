<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        if (! Schema::hasColumn('leave_requests', 'roster_snapshot')) {
            Schema::table('leave_requests', function (Blueprint $table): void {
                $table->jsonb('roster_snapshot')->nullable()->after('smart_metrics');
            });
        }

        if (Schema::hasTable('leave_types')) {
            DB::table('leave_types')
                ->where('code', 'DP')
                ->whereIn(DB::raw('LOWER(name)'), ['day of payment', 'day of payment (dp)'])
                ->update([
                    'name' => 'Day Off Payment (DP)',
                    'updated_at' => now(),
                ]);
        }
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        if (Schema::hasColumn('leave_requests', 'roster_snapshot')) {
            Schema::table('leave_requests', function (Blueprint $table): void {
                $table->dropColumn('roster_snapshot');
            });
        }
    }
};
