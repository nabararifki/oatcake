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
        $now = now();

        DB::table('leave_types')
            ->where('code', 'AL')
            ->update([
                'validity_months' => 18,
                'updated_at' => $now,
            ]);

        $alIds = DB::table('leave_types')
            ->where('code', 'AL')
            ->pluck('id')
            ->all();

        if ($alIds !== []) {
            DB::table('company_leave_type_settings')
                ->whereIn('leave_type_id', $alIds)
                ->where('validity_months', 12)
                ->update([
                    'validity_months' => 18,
                    'updated_at' => $now,
                ]);
        }
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        $now = now();

        $alIds = DB::table('leave_types')
            ->where('code', 'AL')
            ->pluck('id')
            ->all();

        if ($alIds !== []) {
            DB::table('company_leave_type_settings')
                ->whereIn('leave_type_id', $alIds)
                ->where('validity_months', 18)
                ->update([
                    'validity_months' => 12,
                    'updated_at' => $now,
                ]);
        }

        DB::table('leave_types')
            ->where('code', 'AL')
            ->where('validity_months', 18)
            ->update([
                'validity_months' => 12,
                'updated_at' => $now,
            ]);
    }
};
