<?php

namespace Database\Seeders;

use App\Models\Company;
use App\Models\Tag;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\Schema;

class DefaultTagSeeder extends Seeder
{
    /**
     * Default system employment classification and access-control tags automatically seeded for every hotel property.
     *
     * @var list<array{system_code: string, code: string, name: string, badge_color: string}>
     */
    public const DEFAULT_TAGS = [
        [
            'system_code' => 'OJT',
            'code' => 'OJT',
            'name' => 'On the Job Training',
            'badge_color' => '#14B8A6',
        ],
        [
            'system_code' => 'HOD',
            'code' => 'HOD',
            'name' => 'Head of Department',
            'badge_color' => '#4F46E5',
        ],
        [
            'system_code' => 'MOD_ELIGIBLE',
            'code' => 'MOD_ELIGIBLE',
            'name' => 'MOD Eligible',
            'badge_color' => '#D97706',
        ],
        [
            'system_code' => 'DW',
            'code' => 'DAILY_WORKER',
            'name' => 'Daily Worker',
            'badge_color' => '#0EA5E9',
        ],
        [
            'system_code' => 'CAS',
            'code' => 'CASUAL',
            'name' => 'Casual',
            'badge_color' => '#8B5CF6',
        ],
        [
            'system_code' => 'VIEW_ALL_SCHEDULES',
            'code' => 'VIEW_ALL_SCHEDULES',
            'name' => 'Akses Lihat Seluruh Jadwal',
            'badge_color' => '#0284C7',
        ],
        [
            'system_code' => 'VIEW_ALL_ATTENDANCES',
            'code' => 'VIEW_ALL_ATTENDANCES',
            'name' => 'Akses Lihat Seluruh Presensi',
            'badge_color' => '#059669',
        ],
        [
            'system_code' => 'VIEW_ALL_LEAVES',
            'code' => 'VIEW_ALL_LEAVES',
            'name' => 'Akses Lihat Seluruh Cuti',
            'badge_color' => '#7C3AED',
        ],
    ];

    /**
     * Seed default system employment tags for a specific company idempotently.
     */
    public static function seedForCompany(Company $company): void
    {
        $hasSystemCodeCol = Schema::hasColumn('tags', 'system_code');

        foreach (self::DEFAULT_TAGS as $tag) {
            $existing = null;

            if ($hasSystemCodeCol) {
                $existing = Tag::withoutGlobalScopes()
                    ->where('company_id', $company->id)
                    ->where('system_code', $tag['system_code'])
                    ->first();
            }

            if ($existing === null) {
                $existing = Tag::withoutGlobalScopes()
                    ->where('company_id', $company->id)
                    ->whereIn('code', array_unique([$tag['code'], $tag['system_code']]))
                    ->first();
            }

            if ($existing !== null) {
                if ($hasSystemCodeCol && $existing->system_code === null) {
                    $existing->system_code = $tag['system_code'];
                    $existing->save();
                }

                continue;
            }

            $payload = [
                'company_id' => $company->id,
                'code' => $tag['code'],
                'name' => $tag['name'],
                'badge_color' => $tag['badge_color'],
            ];

            if ($hasSystemCodeCol) {
                $payload['system_code'] = $tag['system_code'];
            }

            Tag::withoutGlobalScopes()->create($payload);
        }
    }

    /**
     * Run the database seeds across all existing companies.
     */
    public function run(): void
    {
        Company::query()->each(function (Company $company): void {
            self::seedForCompany($company);
        });
    }
}
