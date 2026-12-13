<?php

use App\Models\Company;
use App\Models\Tag;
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
        if (! Schema::hasTable('companies') || ! Schema::hasTable('tags')) {
            return;
        }

        $hasSystemCodeCol = Schema::hasColumn('tags', 'system_code');

        Company::withoutGlobalScopes()
            ->orderBy('id')
            ->each(function (Company $company) use ($hasSystemCodeCol): void {
                $existing = null;

                if ($hasSystemCodeCol) {
                    $existing = Tag::withoutGlobalScopes()
                        ->where('company_id', $company->id)
                        ->where('system_code', Tag::SYSTEM_CODE_VIEW_ALL_LEAVES)
                        ->first();
                }

                if ($existing === null) {
                    $existing = Tag::withoutGlobalScopes()
                        ->where('company_id', $company->id)
                        ->where('code', Tag::SYSTEM_CODE_VIEW_ALL_LEAVES)
                        ->first();
                }

                if ($existing !== null) {
                    if ($hasSystemCodeCol && ($existing->system_code === null || trim($existing->system_code) === '')) {
                        $existing->system_code = Tag::SYSTEM_CODE_VIEW_ALL_LEAVES;
                        $existing->save();
                    }

                    return;
                }

                $payload = [
                    'company_id' => $company->id,
                    'code' => Tag::SYSTEM_CODE_VIEW_ALL_LEAVES,
                    'name' => 'Akses Lihat Seluruh Cuti',
                    'badge_color' => '#7C3AED',
                ];

                if ($hasSystemCodeCol) {
                    $payload['system_code'] = Tag::SYSTEM_CODE_VIEW_ALL_LEAVES;
                }

                Tag::withoutGlobalScopes()->create($payload);
            });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        if (! Schema::hasTable('tags') || ! Schema::hasColumn('tags', 'system_code')) {
            return;
        }

        DB::table('tags')
            ->where('system_code', Tag::SYSTEM_CODE_VIEW_ALL_LEAVES)
            ->whereNotExists(function ($query): void {
                $query->select(DB::raw(1))
                    ->from('employee_tags')
                    ->whereColumn('employee_tags.tag_id', 'tags.id');
            })
            ->delete();
    }
};
