<?php

namespace Tests\Feature;

use App\Models\Company;
use App\Models\Department;
use App\Models\Employee;
use App\Models\Tag;
use App\Models\User;
use App\Models\WorkSchedule;
use App\Services\UserQrPayloadResolver;
use Database\Seeders\DefaultTagSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use RuntimeException;
use Tests\TestCase;

class V161SystemTagCodesTest extends TestCase
{
    use RefreshDatabase;

    private function loadMigration(): object
    {
        return require database_path('migrations/2026_12_28_000003_v161_rename_system_tag_codes.php');
    }

    private function createCompanyFixture(string $code = 'TAG-HTL'): array
    {
        $company = Company::create([
            'code' => $code,
            'name' => "Hotel {$code}",
            'latitude' => -7.9048250,
            'longitude' => 110.0572110,
            'geofence_radius' => 150,
            'timezone' => 'Asia/Jakarta',
            'is_active' => true,
        ]);

        $dept = Department::withoutGlobalScopes()->create([
            'company_id' => $company->id,
            'code' => 'FO',
            'name' => 'Front Office',
            'is_operational' => true,
            'min_staff_per_shift' => 1,
        ]);

        $admin = User::create([
            'company_id' => $company->id,
            'name' => 'Admin HR',
            'username' => 'admin.'.strtolower($code),
            'email' => 'admin.'.strtolower($code).'@oatcake.test',
            'password' => Hash::make('Password123!'),
            'role' => 'admin_hr',
            'is_active' => true,
        ]);

        $staff = User::create([
            'company_id' => $company->id,
            'name' => 'Staff Member',
            'username' => 'staff.'.strtolower($code),
            'email' => 'staff.'.strtolower($code).'@oatcake.test',
            'password' => Hash::make('Password123!'),
            'role' => 'user',
            'is_active' => true,
        ]);

        $employee = Employee::withoutGlobalScopes()->create([
            'company_id' => $company->id,
            'user_id' => $staff->id,
            'department_id' => $dept->id,
            'position' => 'GSA',
            'join_date' => '2025-01-01',
            'status' => 'active',
        ]);

        return compact('company', 'dept', 'admin', 'staff', 'employee');
    }

    public function test_migration_renames_system_tag_codes_in_place_and_is_idempotent(): void
    {
        $fixture = $this->createCompanyFixture('MIG-IDEM');
        $company = $fixture['company'];

        // Simulate legacy pre-v1.6.1 codes on existing rows
        $casTag = Tag::withoutGlobalScopes()
            ->where('company_id', $company->id)
            ->where('system_code', 'CAS')
            ->firstOrFail();
        $dwTag = Tag::withoutGlobalScopes()
            ->where('company_id', $company->id)
            ->where('system_code', 'DW')
            ->firstOrFail();

        DB::table('tags')->where('id', $casTag->id)->update(['code' => 'CASUAL']);
        DB::table('tags')->where('id', $dwTag->id)->update(['code' => 'DAILY_WORKER']);

        $casIdBefore = $casTag->id;
        $dwIdBefore = $dwTag->id;

        $migration = $this->loadMigration();
        $migration->up();

        $this->assertSame('CAS', DB::table('tags')->where('id', $casIdBefore)->value('code'));
        $this->assertSame('Casual', DB::table('tags')->where('id', $casIdBefore)->value('name'));
        $this->assertSame('DW', DB::table('tags')->where('id', $dwIdBefore)->value('code'));
        $this->assertSame('Daily Worker', DB::table('tags')->where('id', $dwIdBefore)->value('name'));

        // Idempotent when re-run
        $migration->up();
        $this->assertSame('CAS', DB::table('tags')->where('id', $casIdBefore)->value('code'));
        $this->assertSame('DW', DB::table('tags')->where('id', $dwIdBefore)->value('code'));

        // Idempotent on empty tags table
        DB::table('employee_tags')->delete();
        DB::table('work_schedules')->delete();
        DB::table('tags')->delete();
        $migration->up();
        $this->assertSame(0, DB::table('tags')->count());
    }

    public function test_relations_duty_tag_and_qr_resolver_preserve_ids_and_emit_cas_and_dw(): void
    {
        $fixture = $this->createCompanyFixture('QR-TAG');
        $company = $fixture['company'];
        $employee = $fixture['employee'];
        $staff = $fixture['staff'];

        $casTag = Tag::withoutGlobalScopes()
            ->where('company_id', $company->id)
            ->where('system_code', 'CAS')
            ->firstOrFail();
        $dwTag = Tag::withoutGlobalScopes()
            ->where('company_id', $company->id)
            ->where('system_code', 'DW')
            ->firstOrFail();

        // Simulate pre-v1.6.1 codes with active employee pivot, work schedule duty_tag_id, and QR template fields
        DB::table('tags')->where('id', $casTag->id)->update(['code' => 'CASUAL']);
        DB::table('tags')->where('id', $dwTag->id)->update(['code' => 'DAILY_WORKER']);

        $employee->tags()->sync([$casTag->id, $dwTag->id]);
        $schedule = WorkSchedule::withoutGlobalScopes()->create([
            'company_id' => $company->id,
            'employee_id' => $employee->id,
            'shift_id' => null,
            'schedule_date' => '2026-12-28',
            'custom_start_time' => '08:00:00',
            'custom_end_time' => '16:00:00',
            'duty_tag_id' => $dwTag->id,
            'status' => 'published',
        ]);

        $company->update([
            'qr_enabled' => true,
            'qr_template_fields' => [
                ['type' => 'tag', 'tag_id' => $casTag->id, 'default_value' => ''],
                ['type' => 'static_string', 'value' => '|'],
                ['type' => 'tag', 'tag_id' => $dwTag->id, 'default_value' => ''],
            ],
        ]);

        $this->loadMigration()->up();

        // IDs and relations remain completely intact
        $this->assertEqualsCanonicalizing(
            [$casTag->id, $dwTag->id],
            $employee->fresh()->tags()->withoutGlobalScopes()->pluck('tags.id')->all()
        );
        $this->assertSame($dwTag->id, (int) $schedule->fresh()->duty_tag_id);
        $this->assertSame($casTag->id, (int) $company->fresh()->qr_template_fields[0]['tag_id']);
        $this->assertSame($dwTag->id, (int) $company->fresh()->qr_template_fields[2]['tag_id']);

        // UserQrPayloadResolver immediately outputs the new codes CAS|DW
        $resolved = app(UserQrPayloadResolver::class)->resolveForUser($staff->fresh(), $company->fresh());
        $this->assertTrue($resolved['is_configured']);
        $this->assertSame('CAS|DW', $resolved['resolved_payload']);
    }

    public function test_system_tag_protections_and_rbac_work_with_cas_and_dw_codes(): void
    {
        $fixture = $this->createCompanyFixture('RBAC-TAG');
        $company = $fixture['company'];
        $admin = $fixture['admin'];

        $casTag = Tag::withoutGlobalScopes()
            ->where('company_id', $company->id)
            ->where('code', 'CAS')
            ->firstOrFail();
        $dwTag = Tag::withoutGlobalScopes()
            ->where('company_id', $company->id)
            ->where('code', 'DW')
            ->firstOrFail();

        $this->assertTrue($casTag->isSystemTag());
        $this->assertTrue($dwTag->isSystemTag());
        $this->assertFalse($casTag->isRestrictedSystemTag());
        $this->assertFalse($dwTag->isRestrictedSystemTag());

        // Operational system tags are assignable by managers
        $assignableCodes = Tag::withoutGlobalScopes()
            ->where('company_id', $company->id)
            ->assignableByManager()
            ->pluck('code')
            ->all();
        $this->assertContains('CAS', $assignableCodes);
        $this->assertContains('DW', $assignableCodes);

        // Deletion is blocked (422) for both CAS and DW system tags
        $this->actingAs($admin)
            ->deleteJson(route('settings.tags.destroy', $casTag))
            ->assertStatus(422)
            ->assertJsonValidationErrors(['tag']);

        $this->actingAs($admin)
            ->deleteJson(route('settings.tags.destroy', $dwTag))
            ->assertStatus(422)
            ->assertJsonValidationErrors(['tag']);

        // Updating system_code is rejected with 422
        $this->actingAs($admin)
            ->putJson(route('settings.tags.update', $casTag), [
                'name' => 'Casual Renamed',
                'system_code' => 'HACKED',
            ])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['system_code']);
    }

    public function test_collision_guard_throws_descriptive_exception_and_rolls_back_atomically(): void
    {
        $fixture = $this->createCompanyFixture('COL-TAG');
        $company = $fixture['company'];

        $casTag = Tag::withoutGlobalScopes()
            ->where('company_id', $company->id)
            ->where('system_code', 'CAS')
            ->firstOrFail();
        $dwTag = Tag::withoutGlobalScopes()
            ->where('company_id', $company->id)
            ->where('system_code', 'DW')
            ->firstOrFail();

        DB::table('tags')->where('id', $casTag->id)->update(['code' => 'CASUAL']);
        DB::table('tags')->where('id', $dwTag->id)->update(['code' => 'DAILY_WORKER']);

        // Insert a colliding custom tag with code DW in the same company
        $collidingId = DB::table('tags')->insertGetId([
            'uuid' => (string) Str::uuid(),
            'company_id' => $company->id,
            'code' => 'DW',
            'system_code' => null,
            'name' => 'Custom DW Collision',
            'badge_color' => '#EF4444',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        try {
            $this->loadMigration()->up();
            $this->fail('Expected RuntimeException due to colliding DW tag code.');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString("company_id={$company->id}", $e->getMessage());
            $this->assertStringContainsString("id={$dwTag->id}", $e->getMessage());
            $this->assertStringContainsString("id={$collidingId}", $e->getMessage());
            $this->assertStringContainsString('DW', $e->getMessage());
        }

        // Transaction rollback MUST keep CASUAL untouched (no partial rename)
        $this->assertSame('CASUAL', DB::table('tags')->where('id', $casTag->id)->value('code'));
        $this->assertSame('DAILY_WORKER', DB::table('tags')->where('id', $dwTag->id)->value('code'));
    }

    public function test_seeder_produces_cas_and_dw_codes_with_human_readable_names(): void
    {
        $fixture = $this->createCompanyFixture('SEED-TAG');
        $company = $fixture['company'];

        DB::table('tags')->where('company_id', $company->id)->delete();
        DefaultTagSeeder::seedForCompany($company);

        $this->assertDatabaseHas('tags', [
            'company_id' => $company->id,
            'system_code' => 'CAS',
            'code' => 'CAS',
            'name' => 'Casual',
        ]);
        $this->assertDatabaseHas('tags', [
            'company_id' => $company->id,
            'system_code' => 'DW',
            'code' => 'DW',
            'name' => 'Daily Worker',
        ]);
        $this->assertDatabaseMissing('tags', ['company_id' => $company->id, 'code' => 'CASUAL']);
        $this->assertDatabaseMissing('tags', ['company_id' => $company->id, 'code' => 'DAILY_WORKER']);
    }

    public function test_migration_down_reverts_codes_in_place_and_guards_collisions(): void
    {
        $fixture = $this->createCompanyFixture('DOWN-TAG');
        $company = $fixture['company'];

        $casTag = Tag::withoutGlobalScopes()
            ->where('company_id', $company->id)
            ->where('code', 'CAS')
            ->firstOrFail();
        $dwTag = Tag::withoutGlobalScopes()
            ->where('company_id', $company->id)
            ->where('code', 'DW')
            ->firstOrFail();

        $migration = $this->loadMigration();
        $migration->down();

        $this->assertSame('CASUAL', DB::table('tags')->where('id', $casTag->id)->value('code'));
        $this->assertSame('DAILY_WORKER', DB::table('tags')->where('id', $dwTag->id)->value('code'));

        // Re-apply up() and test down() collision guard
        $migration->up();
        DB::table('tags')->insert([
            'uuid' => (string) Str::uuid(),
            'company_id' => $company->id,
            'code' => 'CASUAL',
            'system_code' => null,
            'name' => 'Custom CASUAL Collision',
            'badge_color' => '#EF4444',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        try {
            $migration->down();
            $this->fail('Expected RuntimeException on down() collision.');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('CASUAL', $e->getMessage());
            $this->assertStringContainsString("company_id={$company->id}", $e->getMessage());
        }

        // Still CAS and DW after rollback
        $this->assertSame('CAS', DB::table('tags')->where('id', $casTag->id)->value('code'));
        $this->assertSame('DW', DB::table('tags')->where('id', $dwTag->id)->value('code'));
    }
}
