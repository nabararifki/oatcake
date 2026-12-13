<?php

namespace Tests\Feature;

use App\Models\Attendance;
use App\Models\Company;
use App\Models\Department;
use App\Models\Employee;
use App\Models\Tag;
use App\Models\User;
use App\Models\WorkSchedule;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class V12Phase25Test extends TestCase
{
    use RefreshDatabase;

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    /**
     * @return array{
     *     company: Company,
     *     otherCompany: Company,
     *     foDept: Department,
     *     hkDept: Department,
     *     otherDept: Department,
     *     adminUser: User,
     *     foUser: User,
     *     foEmp: Employee,
     *     foSpvUser: User,
     *     foSpvEmp: Employee,
     *     hkStaffUser: User,
     *     hkStaffEmp: Employee,
     *     otherEmp: Employee,
     *     foAttendance: Attendance,
     *     hkAttendance: Attendance,
     *     otherAttendance: Attendance
     * }
     */
    protected function createFixture(): array
    {
        Storage::fake('local');

        $company = Company::create([
            'code' => 'OATCAKE-HQ',
            'name' => 'Oatcake Grand Hotel',
            'latitude' => -7.9048250,
            'longitude' => 110.0572110,
            'geofence_radius' => 100,
            'geofence_radius_meters' => 100,
            'timezone' => 'Asia/Jakarta',
            'is_active' => true,
        ]);

        $foDept = Department::withoutGlobalScopes()->create([
            'company_id' => $company->id,
            'code' => 'FO',
            'name' => 'Front Office',
            'is_operational' => true,
            'min_staff_per_shift' => 1,
            'is_executive_oversight' => false,
        ]);

        $hkDept = Department::withoutGlobalScopes()->create([
            'company_id' => $company->id,
            'code' => 'HK',
            'name' => 'Housekeeping',
            'is_operational' => true,
            'min_staff_per_shift' => 1,
            'is_executive_oversight' => false,
        ]);

        $adminUser = User::create([
            'company_id' => $company->id,
            'name' => 'HR Admin',
            'username' => 'hr_admin_hq',
            'email' => 'hr@oatcake-hq.test',
            'password' => Hash::make('Password123!'),
            'role' => 'admin_hr',
            'is_active' => true,
        ]);

        $foUser = User::create([
            'company_id' => $company->id,
            'name' => 'Rina FO Staff',
            'username' => 'rina_fo_hq',
            'email' => 'rina.fo@oatcake-hq.test',
            'password' => Hash::make('Password123!'),
            'role' => 'user',
            'is_active' => true,
        ]);

        $foEmp = Employee::withoutGlobalScopes()->create([
            'company_id' => $company->id,
            'user_id' => $foUser->id,
            'department_id' => $foDept->id,
            'position' => 'Guest Service Agent',
            'join_date' => '2025-01-10',
            'status' => 'active',
        ]);

        $foSpvUser = User::create([
            'company_id' => $company->id,
            'name' => 'Budi FO Supervisor',
            'username' => 'budi_spv_hq',
            'email' => 'budi.spv@oatcake-hq.test',
            'password' => Hash::make('Password123!'),
            'role' => 'admin_staff',
            'is_active' => true,
        ]);

        $foSpvEmp = Employee::withoutGlobalScopes()->create([
            'company_id' => $company->id,
            'user_id' => $foSpvUser->id,
            'department_id' => $foDept->id,
            'position' => 'Front Office Supervisor',
            'join_date' => '2024-06-01',
            'status' => 'active',
        ]);

        $hkStaffUser = User::create([
            'company_id' => $company->id,
            'name' => 'Sari HK Attendant',
            'username' => 'sari_hk_hq',
            'email' => 'sari.hk@oatcake-hq.test',
            'password' => Hash::make('Password123!'),
            'role' => 'user',
            'is_active' => true,
        ]);

        $hkStaffEmp = Employee::withoutGlobalScopes()->create([
            'company_id' => $company->id,
            'user_id' => $hkStaffUser->id,
            'department_id' => $hkDept->id,
            'position' => 'Room Attendant',
            'join_date' => '2025-02-01',
            'status' => 'active',
        ]);

        $foProofPath = "attendance_proofs/{$company->id}/2026-11/fo_proof.webp";
        $hkProofPath = "attendance_proofs/{$company->id}/2026-11/hk_proof.webp";
        Storage::disk('local')->put($foProofPath, 'fake-webp-fo');
        Storage::disk('local')->put($hkProofPath, 'fake-webp-hk');

        $clockInTime = Carbon::create(2026, 11, 29, 7, 5, 0, 'Asia/Jakarta');

        $foAttendance = Attendance::withoutGlobalScopes()->create([
            'company_id' => $company->id,
            'employee_id' => $foEmp->id,
            'clock_in_at' => $clockInTime,
            'status' => 'on_time',
            'clock_in_photo_path' => $foProofPath,
            'proof_photo_path' => $foProofPath,
        ]);

        $hkAttendance = Attendance::withoutGlobalScopes()->create([
            'company_id' => $company->id,
            'employee_id' => $hkStaffEmp->id,
            'clock_in_at' => $clockInTime,
            'status' => 'pending_verification',
            'is_outside_geofence' => true,
            'outside_category' => 'client_visit',
            'outside_location_name' => 'Vendor Laundry',
            'clock_in_photo_path' => $hkProofPath,
            'proof_photo_path' => $hkProofPath,
        ]);

        // Separate tenant for strict cross-tenant isolation assertions
        $otherCompany = Company::create([
            'code' => 'OTHER-RESORT',
            'name' => 'Other Resort',
            'latitude' => -6.2000000,
            'longitude' => 106.8000000,
            'geofence_radius' => 100,
            'is_active' => true,
        ]);

        $otherDept = Department::withoutGlobalScopes()->create([
            'company_id' => $otherCompany->id,
            'code' => 'FO',
            'name' => 'Other FO',
            'is_operational' => true,
        ]);

        $otherUser = User::create([
            'company_id' => $otherCompany->id,
            'name' => 'Tono Other Staff',
            'username' => 'tono_other',
            'email' => 'tono@other-resort.test',
            'password' => Hash::make('Password123!'),
            'role' => 'user',
            'is_active' => true,
        ]);

        $otherEmp = Employee::withoutGlobalScopes()->create([
            'company_id' => $otherCompany->id,
            'user_id' => $otherUser->id,
            'department_id' => $otherDept->id,
            'position' => 'Bellboy',
            'join_date' => '2025-03-01',
            'status' => 'active',
        ]);

        $otherAttendance = Attendance::withoutGlobalScopes()->create([
            'company_id' => $otherCompany->id,
            'employee_id' => $otherEmp->id,
            'clock_in_at' => $clockInTime,
            'status' => 'on_time',
        ]);

        return compact(
            'company',
            'otherCompany',
            'foDept',
            'hkDept',
            'otherDept',
            'adminUser',
            'foUser',
            'foEmp',
            'foSpvUser',
            'foSpvEmp',
            'hkStaffUser',
            'hkStaffEmp',
            'otherEmp',
            'foAttendance',
            'hkAttendance',
            'otherAttendance'
        );
    }

    public function test_seven_official_system_tags_seed_idempotently_and_migration_fixes_legacy_mod_tag(): void
    {
        $fixture = $this->createFixture();

        // 1. DefaultTagSeeder automatically seeds all 7 official system tags on Company::create
        $seededCodes = Tag::withoutGlobalScopes()
            ->where('company_id', $fixture['company']->id)
            ->whereNotNull('system_code')
            ->pluck('system_code')
            ->sort()
            ->values()
            ->all();

        $this->assertSame(
            ['CAS', 'DW', 'HOD', 'MOD_ELIGIBLE', 'OJT', 'VIEW_ALL_ATTENDANCES', 'VIEW_ALL_LEAVES', 'VIEW_ALL_SCHEDULES'],
            $seededCodes
        );

        // 2. Simulate legacy Phase 1 state where system_code='MOD' exists on company A (without MOD_ELIGIBLE)
        //    and on company B (alongside an existing MOD_ELIGIBLE row with pivot & duty_tag_id links)
        $modEligibleA = Tag::withoutGlobalScopes()
            ->where('company_id', $fixture['company']->id)
            ->where('system_code', 'MOD_ELIGIBLE')
            ->firstOrFail();

        DB::table('tags')->where('id', $modEligibleA->id)->update([
            'system_code' => 'MOD',
            'code' => 'MOD',
            'name' => 'Manager on Duty',
        ]);

        $existingModEligibleB = Tag::withoutGlobalScopes()
            ->where('company_id', $fixture['otherCompany']->id)
            ->where('system_code', 'MOD_ELIGIBLE')
            ->firstOrFail();

        $legacyModB = Tag::withoutGlobalScopes()->create([
            'company_id' => $fixture['otherCompany']->id,
            'code' => 'MOD',
            'system_code' => 'MOD',
            'name' => 'Manager on Duty',
            'badge_color' => '#D97706',
        ]);

        $fixture['otherEmp']->tags()->attach($legacyModB->id);
        $scheduleB = WorkSchedule::withoutGlobalScopes()->create([
            'company_id' => $fixture['otherCompany']->id,
            'employee_id' => $fixture['otherEmp']->id,
            'duty_tag_id' => $legacyModB->id,
            'schedule_date' => '2026-11-29',
            'status' => 'published',
        ]);

        // Run the remediation migration up() directly
        $migration = require database_path('migrations/2026_11_29_000004_fix_mod_system_tag.php');
        $migration->up();

        // Company A row updated in-place to MOD_ELIGIBLE
        $modEligibleA->refresh();
        $this->assertSame('MOD_ELIGIBLE', $modEligibleA->system_code);
        $this->assertSame('MOD_ELIGIBLE', $modEligibleA->code);
        $this->assertSame('MOD Eligible', $modEligibleA->name);

        // Company B legacy row merged cleanly into existing MOD_ELIGIBLE preserving employee_tags and duty_tag_id
        $this->assertDatabaseMissing('tags', ['id' => $legacyModB->id]);
        $this->assertTrue($fixture['otherEmp']->fresh()->hasTag('MOD_ELIGIBLE'));
        $this->assertSame($existingModEligibleB->id, $scheduleB->fresh()->duty_tag_id);
    }

    public function test_view_all_attendances_grants_cross_department_read_and_export_with_strict_tenant_isolation(): void
    {
        Carbon::setTestNow(Carbon::create(2026, 11, 29, 10, 0, 0, 'Asia/Jakarta'));
        $fixture = $this->createFixture();

        // Without VIEW_ALL_ATTENDANCES, regular FO user sees ONLY own attendance and cannot inspect HK proof photo
        $this->actingAs($fixture['foUser'])
            ->get(route('attendance.index'))
            ->assertOk()
            ->assertSee('07:05')
            ->assertDontSee('Sari HK Attendant')
            ->assertDontSee('Tono Other Staff');

        $this->actingAs($fixture['foUser'])
            ->get(route('attendance.proof', $fixture['hkAttendance']))
            ->assertForbidden();

        // Assign VIEW_ALL_ATTENDANCES to regular FO user
        $viewAllAttTag = Tag::withoutGlobalScopes()
            ->where('company_id', $fixture['company']->id)
            ->where('system_code', 'VIEW_ALL_ATTENDANCES')
            ->firstOrFail();
        $fixture['foEmp']->tags()->sync([$viewAllAttTag->id]);

        $this->assertTrue($fixture['foUser']->fresh()->can('viewAllAttendances', Attendance::class));

        // Now FO user can view all departments in same company (including HK), filter by department, and stream HK proof
        $this->actingAs($fixture['foUser'])
            ->get(route('attendance.index'))
            ->assertOk()
            ->assertSee('Rina FO Staff')
            ->assertSee('Sari HK Attendant')
            ->assertDontSee('Tono Other Staff');

        $filteredResp = $this->actingAs($fixture['foUser'])
            ->get(route('attendance.index', ['department_id' => $fixture['hkDept']->id]))
            ->assertOk()
            ->assertSee('Sari HK Attendant');

        $filteredIds = $filteredResp->viewData('attendances')->pluck('id')->all();
        $this->assertContains($fixture['hkAttendance']->id, $filteredIds);
        $this->assertNotContains($fixture['foAttendance']->id, $filteredIds);

        $this->actingAs($fixture['foUser'])
            ->get(route('attendance.proof', $fixture['hkAttendance']))
            ->assertOk();

        // Cross-tenant proof photo remains strictly forbidden (403)
        $this->actingAs($fixture['foUser'])
            ->get(route('attendance.proof', $fixture['otherAttendance']))
            ->assertForbidden();

        // CSV Export includes cross-department attendances within same company, never cross-tenant
        $exportResponse = $this->actingAs($fixture['foUser'])->get(route('attendance.export'));
        $exportResponse->assertOk();
        $csv = $exportResponse->streamedContent();
        $this->assertStringContainsString('Rina FO Staff', $csv);
        $this->assertStringContainsString('Sari HK Attendant', $csv);
        $this->assertStringNotContainsString('Tono Other Staff', $csv);
    }

    public function test_view_all_attendances_never_grants_edit_delete_or_cross_department_verification_rights(): void
    {
        Carbon::setTestNow(Carbon::create(2026, 11, 29, 10, 0, 0, 'Asia/Jakarta'));
        $fixture = $this->createFixture();

        $viewAllAttTag = Tag::withoutGlobalScopes()
            ->where('company_id', $fixture['company']->id)
            ->where('system_code', 'VIEW_ALL_ATTENDANCES')
            ->firstOrFail();

        // Assign VIEW_ALL_ATTENDANCES to both regular user (FO) and admin_staff supervisor (FO)
        $fixture['foEmp']->tags()->sync([$viewAllAttTag->id]);
        $fixture['foSpvEmp']->tags()->sync([$viewAllAttTag->id]);

        // 1. Regular user with VIEW_ALL_ATTENDANCES is strictly read-only
        $this->actingAs($fixture['foUser'])
            ->putJson(route('attendance.update', $fixture['hkAttendance']), [
                'clock_in_at' => '2026-11-29 07:00:00',
                'status' => 'on_time',
            ])
            ->assertForbidden();

        $this->actingAs($fixture['foUser'])
            ->deleteJson(route('attendance.destroy', $fixture['hkAttendance']))
            ->assertForbidden();

        $this->actingAs($fixture['foUser'])
            ->get(route('attendance.verifications.index'))
            ->assertForbidden();

        $this->actingAs($fixture['foUser'])
            ->postJson(route('attendance.verifications.approve', $fixture['hkAttendance']))
            ->assertForbidden();

        // 2. admin_staff (FO) with VIEW_ALL_ATTENDANCES CAN read/export HK attendances...
        $this->actingAs($fixture['foSpvUser'])
            ->get(route('attendance.index'))
            ->assertOk()
            ->assertSee('Sari HK Attendant');

        // ...but CANNOT edit, delete, or verify HK outside-duty attendances (department boundary preserved!)
        $this->actingAs($fixture['foSpvUser'])
            ->putJson(route('attendance.update', $fixture['hkAttendance']), [
                'clock_in_at' => '2026-11-29 07:00:00',
                'status' => 'on_time',
            ])
            ->assertForbidden();

        $this->actingAs($fixture['foSpvUser'])
            ->deleteJson(route('attendance.destroy', $fixture['hkAttendance']))
            ->assertForbidden();

        $this->actingAs($fixture['foSpvUser'])
            ->postJson(route('attendance.verifications.approve', $fixture['hkAttendance']))
            ->assertForbidden();

        $this->actingAs($fixture['foSpvUser'])
            ->postJson(route('attendance.verifications.reject', $fixture['hkAttendance']), [
                'rejection_reason' => 'Unauthorized cross-dept rejection attempt',
            ])
            ->assertForbidden();
    }
}
