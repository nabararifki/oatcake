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
        if (! Schema::hasColumn('tags', 'system_code')) {
            Schema::table('tags', function (Blueprint $table) {
                $table->string('system_code', 50)->nullable()->after('code');
                $table->unique(['company_id', 'system_code'], 'tags_company_system_code_unique');
            });
        }

        $backfillMap = [
            'HOD' => 'HOD',
            'DAILY_WORKER' => 'DW',
            'CASUAL' => 'CAS',
            'OJT' => 'OJT',
            'MOD' => 'MOD',
        ];

        foreach ($backfillMap as $code => $systemCode) {
            $companyIds = DB::table('tags')
                ->where('code', $code)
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
                        ->where('code', $code)
                        ->whereNull('system_code')
                        ->update(['system_code' => $systemCode]);
                }
            }
        }
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        if (Schema::hasColumn('tags', 'system_code')) {
            Schema::table('tags', function (Blueprint $table) {
                $table->dropUnique('tags_company_system_code_unique');
                $table->dropColumn('system_code');
            });
        }
    }
};
