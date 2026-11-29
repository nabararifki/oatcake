<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        if (! Schema::hasTable('tags') || ! Schema::hasColumn('tags', 'system_code')) {
            return;
        }

        DB::transaction(function (): void {
            $legacyModTags = DB::table('tags')
                ->where('system_code', 'MOD')
                ->get(['id', 'company_id']);

            foreach ($legacyModTags as $legacyTag) {
                $existingModEligible = DB::table('tags')
                    ->where('company_id', $legacyTag->company_id)
                    ->where('id', '!=', $legacyTag->id)
                    ->where(function ($query): void {
                        $query->where('system_code', 'MOD_ELIGIBLE')
                            ->orWhere('code', 'MOD_ELIGIBLE');
                    })
                    ->first(['id', 'system_code']);

                if ($existingModEligible !== null) {
                    if (Schema::hasTable('employee_tags')) {
                        $legacyEmployeeIds = DB::table('employee_tags')
                            ->where('tag_id', $legacyTag->id)
                            ->pluck('employee_id');

                        foreach ($legacyEmployeeIds as $employeeId) {
                            $alreadyLinked = DB::table('employee_tags')
                                ->where('employee_id', $employeeId)
                                ->where('tag_id', $existingModEligible->id)
                                ->exists();

                            if (! $alreadyLinked) {
                                DB::table('employee_tags')
                                    ->where('employee_id', $employeeId)
                                    ->where('tag_id', $legacyTag->id)
                                    ->update(['tag_id' => $existingModEligible->id]);
                            }
                        }

                        DB::table('employee_tags')
                            ->where('tag_id', $legacyTag->id)
                            ->delete();
                    }

                    if (Schema::hasTable('work_schedules') && Schema::hasColumn('work_schedules', 'duty_tag_id')) {
                        DB::table('work_schedules')
                            ->where('duty_tag_id', $legacyTag->id)
                            ->update(['duty_tag_id' => $existingModEligible->id]);
                    }

                    DB::table('tags')
                        ->where('id', $legacyTag->id)
                        ->delete();

                    if ($existingModEligible->system_code !== 'MOD_ELIGIBLE') {
                        DB::table('tags')
                            ->where('id', $existingModEligible->id)
                            ->update([
                                'system_code' => 'MOD_ELIGIBLE',
                                'updated_at' => now(),
                            ]);
                    }
                } else {
                    DB::table('tags')
                        ->where('id', $legacyTag->id)
                        ->update([
                            'system_code' => 'MOD_ELIGIBLE',
                            'code' => 'MOD_ELIGIBLE',
                            'name' => 'MOD Eligible',
                            'updated_at' => now(),
                        ]);
                }
            }

            foreach (['MOD_ELIGIBLE', 'VIEW_ALL_SCHEDULES', 'VIEW_ALL_ATTENDANCES'] as $systemCode) {
                $companyIds = DB::table('tags')
                    ->where('code', $systemCode)
                    ->whereNull('system_code')
                    ->pluck('company_id');

                foreach ($companyIds as $companyId) {
                    $alreadyExists = DB::table('tags')
                        ->where('company_id', $companyId)
                        ->where('system_code', $systemCode)
                        ->exists();

                    if (! $alreadyExists) {
                        DB::table('tags')
                            ->where('company_id', $companyId)
                            ->where('code', $systemCode)
                            ->whereNull('system_code')
                            ->update([
                                'system_code' => $systemCode,
                                'updated_at' => now(),
                            ]);
                    }
                }
            }
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        // Intentional non-destructive no-op to preserve merged MOD_ELIGIBLE assignments.
    }
};
