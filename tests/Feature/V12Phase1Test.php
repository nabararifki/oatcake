<?php

namespace Tests\Feature;

use App\Models\Attendance;
use App\Models\Company;
use App\Models\Department;
use App\Models\Employee;
use App\Models\Shift;
use App\Models\Tag;
use App\Models\User;
use App\Models\WorkSchedule;
use App\Services\AttendanceGeofenceService;
use Carbon\Carbon;
use Database\Seeders\DefaultTagSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class V12Phase1Test extends TestCase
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
     *     department: Department,
     *     adminUser: User,
     *     adminEmp: Employee,
     *     managerUser: User,
     *     managerEmp: Employee,
     *     staffUser: User,
     *     staffEmp: Employee,
     *     shiftMo: Shift,
     *     shiftAf: Shift,
     *     shiftOff: Shift
     * }
     */
    protected function createFixture(): array
    {
        $company = Company::create([
            'code' => 'GRAND-YIA',
            'name' => 'Grand Hotel Yogyakarta',
            'latitude' => -7.9048250,
            'longitude' => 110.0572110,
            'geofence_radius' => 150,
            'geofence_radius_meters' => 150,
            'timezone' => 'Asia/Jakarta',
            'is_active' => true,
        ]);

        $department = Department::withoutGlobalScopes()->create([
            'company_id' => $company->id,
            'code' => 'FO',
            'name' => 'Front Office',
            'is_operational' => true,
            'min_staff_per_shift' => 1,
            'is_executive_oversight' => false,
        ]);

        $adminUser = User::create([
            'company_id' => $company->id,
            'name' => 'Siti HR Admin',
            'username' => 'siti_hr',
            'email' => 'siti.hr@grand-yia.test',
            'password' => Hash::make('Password123!'),
            'role' => 'admin_hr',
            'is_active' => true,
        ]);

        $adminEmp = Employee::withoutGlobalScopes()->create([
            'company_id' => $company->id,
            'user_id' => $adminUser->id,
            'department_id' => $department->id,
            'position' => 'HR Manager',
            'join_date' => '2024-01-01',
            'status' => 'active',
        ]);

        $managerUser = User::create([
            'company_id' => $company->id,
            'name' => 'Agus FO Manager',
            'username' => 'agus_mgr',
            'email' => 'agus.mgr@grand-yia.test',
            'password' => Hash::make('Password123!'),
            'role' => 'manager',
            'is_active' => true,
        ]);

        $managerEmp = Employee::withoutGlobalScopes()->create([
            'company_id' => $company->id,
            'user_id' => $managerUser->id,
            'department_id' => $department->id,
            'position' => 'Front Office Manager',
            'join_date' => '2024-02-01',
            'status' => 'active',
        ]);

        $staffUser = User::create([
            'company_id' => $company->id,
            'name' => 'Dewi Receptionist',
            'username' => 'dewi_staff',
            'email' => 'dewi.staff@grand-yia.test',
            'password' => Hash::make('Password123!'),
            'role' => 'user',
            'is_active' => true,
        ]);

        $staffEmp = Employee::withoutGlobalScopes()->create([
            'company_id' => $company->id,
            'user_id' => $staffUser->id,
            'department_id' => $department->id,
            'manager_id' => $managerEmp->id,
            'position' => 'Guest Service Agent',
            'join_date' => '2025-01-10',
            'status' => 'active',
        ]);

        $shiftMo = Shift::withoutGlobalScopes()->create([
            'company_id' => $company->id,
            'code' => 'MO',
            'name' => 'Morning Shift',
            'start_time' => '07:00:00',
            'end_time' => '15:00:00',
            'grace_period_minutes' => 15,
            'color_badge' => '#3B82F6',
            'is_active' => true,
            'is_auto_assignable' => false,
        ]);

        $shiftAf = Shift::withoutGlobalScopes()->create([
            'company_id' => $company->id,
            'code' => 'AF',
            'name' => 'Afternoon Shift',
            'start_time' => '15:00:00',
            'end_time' => '23:00:00',
            'grace_period_minutes' => 15,
            'color_badge' => '#F59E0B',
            'is_active' => true,
            'is_auto_assignable' => true,
        ]);

        $shiftOff = Shift::withoutGlobalScopes()->create([
            'company_id' => $company->id,
            'code' => 'OFF',
            'name' => 'Day Off',
            'start_time' => '00:00:00',
            'end_time' => '00:00:00',
            'grace_period_minutes' => 0,
            'color_badge' => '#71717A',
            'is_active' => true,
            'is_auto_assignable' => false,
        ]);

        return compact(
            'company',
            'department',
            'adminUser',
            'adminEmp',
            'managerUser',
            'managerEmp',
            'staffUser',
            'staffEmp',
            'shiftMo',
            'shiftAf',
            'shiftOff'
        );
    }

    public function test_module_1_company_logo_and_user_avatar_compress_to_webp_and_render_in_ui(): void
    {
        Storage::fake('public');
        $fixture = $this->createFixture();

        // 1. Upload Company Logo (oversized 1200x800 PNG -> compressed WebP <= 512px)
        $logoFile = UploadedFile::fake()->image('hotel-logo.png', 1200, 800);

        $this->actingAs($fixture['adminUser'])
            ->put(route('settings.company.update'), [
                'name' => $fixture['company']->name,
                'code' => $fixture['company']->code,
                'latitude' => $fixture['company']->latitude,
                'longitude' => $fixture['company']->longitude,
                'geofence_radius' => 150,
                'timezone' => 'Asia/Jakarta',
                'logo' => $logoFile,
            ])
            ->assertRedirect(route('settings.company'));

        $fixture['company']->refresh();
        $this->assertNotNull($fixture['company']->logo_path);
        $this->assertStringEndsWith('.webp', $fixture['company']->logo_path);
        Storage::disk('public')->assertExists($fixture['company']->logo_path);

        $logoInfo = getimagesizefromstring(Storage::disk('public')->get($fixture['company']->logo_path));
        $this->assertNotFalse($logoInfo);
        $this->assertSame('image/webp', $logoInfo['mime']);
        $this->assertLessThanOrEqual(512, $logoInfo[0]);
        $this->assertLessThanOrEqual(512, $logoInfo[1]);

        // Logo appears in sidebar (authenticated) and is hidden on guest login page (v1.3.0 white-label privacy)
        $this->actingAs($fixture['adminUser'])
            ->get(route('dashboard'))
            ->assertOk()
            ->assertSee($fixture['company']->logo_path, escape: false);

        auth()->logout();
        $this->get(route('login'))
            ->assertOk()
            ->assertDontSee($fixture['company']->logo_path, escape: false)
            ->assertSee('oatcake_logo_full.jpg', escape: false);

        // 2. Upload User Avatar (non-square 900x600 JPEG -> 1:1 cropped WebP <= 512x512)
        $avatarFile = UploadedFile::fake()->image('staff-photo.jpg', 900, 600);

        $this->actingAs($fixture['staffUser'])
            ->patch(route('profile.update'), [
                'name' => $fixture['staffUser']->name,
                'email' => $fixture['staffUser']->email,
                'avatar' => $avatarFile,
            ])
            ->assertRedirect('/profile');

        $fixture['staffUser']->refresh();
        $this->assertNotNull($fixture['staffUser']->avatar_path);
        $this->assertStringEndsWith('.webp', $fixture['staffUser']->avatar_path);
        Storage::disk('public')->assertExists($fixture['staffUser']->avatar_path);

        $avatarInfo = getimagesizefromstring(Storage::disk('public')->get($fixture['staffUser']->avatar_path));
        $this->assertNotFalse($avatarInfo);
        $this->assertSame('image/webp', $avatarInfo['mime']);
        $this->assertSame($avatarInfo[0], $avatarInfo[1], 'Avatar must be cropped to 1:1 square ratio.');
        $this->assertLessThanOrEqual(512, $avatarInfo[0]);
        $this->assertLessThanOrEqual(512, $avatarInfo[1]);

        // Schedule staffEmp today so avatar renders in Dashboard Today Schedules modal & Roster staff column
        $todayStr = Carbon::today('Asia/Jakarta')->toDateString();
        WorkSchedule::withoutGlobalScopes()->create([
            'company_id' => $fixture['company']->id,
            'employee_id' => $fixture['staffEmp']->id,
            'shift_id' => $fixture['shiftMo']->id,
            'schedule_date' => $todayStr,
            'status' => 'published',
            'created_by' => $fixture['adminUser']->id,
        ]);

        // Dashboard renders staffUser avatar AND fallback initial 'A' for Agus (who has no avatar_path)
        WorkSchedule::withoutGlobalScopes()->create([
            'company_id' => $fixture['company']->id,
            'employee_id' => $fixture['managerEmp']->id,
            'shift_id' => $fixture['shiftAf']->id,
            'schedule_date' => $todayStr,
            'status' => 'published',
            'created_by' => $fixture['adminUser']->id,
        ]);

        $this->actingAs($fixture['managerUser'])
            ->get(route('dashboard'))
            ->assertOk()
            ->assertSee($fixture['staffUser']->avatar_path, escape: false);

        $rosterResponse = $this->actingAs($fixture['managerUser'])
            ->get(route('roster.index', [
                'month' => Carbon::today('Asia/Jakarta')->month,
                'year' => Carbon::today('Asia/Jakarta')->year,
            ]))
            ->assertOk()
            ->assertSee(':src="emp.avatar_url"', escape: false);

        $employeesPayload = $rosterResponse->viewData('employeesPayload');
        $staffPayload = collect($employeesPayload)->firstWhere('id', $fixture['staffEmp']->id);
        $this->assertNotNull($staffPayload);
        $this->assertStringContainsString($fixture['staffUser']->avatar_path, (string) ($staffPayload['avatar_url'] ?? ''));
    }

    public function test_module_2_system_tags_crud_protection_seeding_and_dynamic_roster_filter(): void
    {
        $fixture = $this->createFixture();

        // Remove auto-seeded tags first to verify idempotent endpoint seeding
        Tag::withoutGlobalScopes()->where('company_id', $fixture['company']->id)->delete();

        $this->actingAs($fixture['adminUser'])
            ->postJson(route('settings.tags.seedDefaults'))
            ->assertOk()
            ->assertJsonPath('success', true);

        // Idempotent second call must not fail or duplicate
        $this->actingAs($fixture['adminUser'])
            ->postJson(route('settings.tags.seedDefaults'))
            ->assertOk();

        $systemCodes = Tag::withoutGlobalScopes()
            ->where('company_id', $fixture['company']->id)
            ->whereNotNull('system_code')
            ->pluck('system_code')
            ->sort()
            ->values()
            ->all();

        $this->assertSame(['CAS', 'DW', 'HOD', 'MOD_ELIGIBLE', 'OJT', 'VIEW_ALL_ATTENDANCES', 'VIEW_ALL_LEAVES', 'VIEW_ALL_SCHEDULES'], $systemCodes);
        $this->assertSame(8, Tag::withoutGlobalScopes()->where('company_id', $fixture['company']->id)->count());

        $ojtTag = Tag::withoutGlobalScopes()
            ->where('company_id', $fixture['company']->id)
            ->where('system_code', 'OJT')
            ->firstOrFail();

        $dwTag = Tag::withoutGlobalScopes()
            ->where('company_id', $fixture['company']->id)
            ->where('system_code', 'DW')
            ->firstOrFail();

        // Deleting a system tag is blocked with HTTP 422
        $this->actingAs($fixture['adminUser'])
            ->deleteJson(route('settings.tags.destroy', $ojtTag))
            ->assertStatus(422)
            ->assertJsonValidationErrors(['tag']);

        $this->assertDatabaseHas('tags', ['id' => $ojtTag->id]);

        // Modifying system_code on a system tag is blocked with HTTP 422
        $this->actingAs($fixture['adminUser'])
            ->putJson(route('settings.tags.update', $ojtTag), [
                'name' => 'Trainee OJT',
                'system_code' => 'HACKED',
            ])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['system_code']);

        // Renaming a system tag label (without altering system_code) succeeds and preserves system_code
        $this->actingAs($fixture['adminUser'])
            ->putJson(route('settings.tags.update', $ojtTag), [
                'name' => 'On the Job Trainee (Updated)',
                'code' => 'IGNORED_CODE',
                'badge_color' => '#0D9488',
            ])
            ->assertOk()
            ->assertJsonPath('tag.name', 'On the Job Trainee (Updated)')
            ->assertJsonPath('tag.system_code', 'OJT')
            ->assertJsonPath('tag.code', 'OJT');

        // Re-running seedDefaults does not overwrite user-customized label
        DefaultTagSeeder::seedForCompany($fixture['company']);
        $this->assertSame('On the Job Trainee (Updated)', $ojtTag->fresh()->name);

        // Assign OJT tag to staffEmp and DW tag to managerEmp, then filter Roster by tag_id
        $fixture['staffEmp']->tags()->sync([$ojtTag->id]);
        $fixture['managerEmp']->tags()->sync([$dwTag->id]);

        $rosterResponse = $this->actingAs($fixture['adminUser'])
            ->get(route('roster.index', ['tag_id' => $ojtTag->id]));

        $rosterResponse->assertOk()
            ->assertSee('roster-tag-filter', escape: false);

        $filteredEmployees = $rosterResponse->viewData('employees');
        $this->assertTrue($filteredEmployees->contains('id', $fixture['staffEmp']->id));
        $this->assertFalse($filteredEmployees->contains('id', $fixture['managerEmp']->id));
        $this->assertFalse($filteredEmployees->contains('id', $fixture['adminEmp']->id));
    }

    public function test_module_3_shift_policy_delete_auto_assignable_flag_and_duplicate_time_422(): void
    {
        Carbon::setTestNow(Carbon::create(2026, 11, 29, 7, 5, 0, 'Asia/Jakarta'));
        $fixture = $this->createFixture();

        // 1. Default is_auto_assignable is false; store & update persist the boolean
        $createdResp = $this->actingAs($fixture['managerUser'])
            ->postJson(route('roster.shifts.store'), [
                'code' => 'MD',
                'name' => 'Middle Shift',
                'start_time' => '11:00',
                'end_time' => '19:00',
                'grace_period_minutes' => 15,
                'color_badge' => '#10B981',
                'is_auto_assignable' => true,
            ])
            ->assertCreated()
            ->assertJsonPath('shift.is_auto_assignable', true);

        $middleShiftId = (int) $createdResp->json('shift.id');
        $this->assertDatabaseHas('shifts', [
            'id' => $middleShiftId,
            'is_auto_assignable' => true,
        ]);

        // Duplicate start_time + end_time on store MUST return HTTP 422 (matches MO 07:00-15:00)
        $this->actingAs($fixture['managerUser'])
            ->postJson(route('roster.shifts.store'), [
                'code' => 'MO2',
                'name' => 'Morning Duplicate',
                'start_time' => '07:00',
                'end_time' => '15:00',
                'grace_period_minutes' => 15,
                'color_badge' => '#2563EB',
            ])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['start_time']);

        // Duplicate start_time + end_time on update MUST return HTTP 422 (updating MD to match MO 07:00-15:00)
        $this->actingAs($fixture['managerUser'])
            ->putJson(route('roster.shifts.update', $middleShiftId), [
                'code' => 'MD',
                'name' => 'Middle Shift',
                'start_time' => '07:00',
                'end_time' => '15:00',
                'grace_period_minutes' => 15,
                'color_badge' => '#10B981',
            ])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['start_time']);

        // Updating self with own unchanged start_time + end_time succeeds
        $this->actingAs($fixture['managerUser'])
            ->putJson(route('roster.shifts.update', $middleShiftId), [
                'code' => 'MD',
                'name' => 'Middle Shift Updated',
                'start_time' => '11:00',
                'end_time' => '19:00',
                'is_auto_assignable' => false,
            ])
            ->assertOk()
            ->assertJsonPath('shift.is_auto_assignable', false);

        // findNearestShiftForClockIn prefers is_auto_assignable=true (shiftAf) over is_auto_assignable=false (shiftMo) at 07:05
        $nearest = app(AttendanceGeofenceService::class)->findNearestShiftForClockIn(
            $fixture['staffEmp'],
            Carbon::create(2026, 11, 29, 7, 5, 0, 'Asia/Jakarta')
        );
        $this->assertNotNull($nearest);
        $this->assertSame($fixture['shiftAf']->id, $nearest->id);

        // 2. ShiftPolicy::delete() allows admin_hr, super_user, super_admin; denies manager, admin_staff, user
        $adminStaffUser = User::create([
            'company_id' => $fixture['company']->id,
            'name' => 'Bambang Supervisor',
            'username' => 'bambang_spv',
            'email' => 'bambang.spv@grand-yia.test',
            'password' => Hash::make('Password123!'),
            'role' => 'admin_staff',
            'is_active' => true,
        ]);

        $superUser = User::create([
            'company_id' => $fixture['company']->id,
            'name' => 'GM Super User',
            'username' => 'gm_su',
            'email' => 'gm.su@grand-yia.test',
            'password' => Hash::make('Password123!'),
            'role' => 'super_user',
            'is_active' => true,
        ]);

        $superAdmin = User::create([
            'company_id' => null,
            'name' => 'Root Super Admin',
            'username' => 'root_sa',
            'email' => 'root.sa@grand-yia.test',
            'password' => Hash::make('Password123!'),
            'role' => 'super_admin',
            'is_active' => true,
        ]);

        $this->actingAs($fixture['staffUser'])
            ->deleteJson(route('roster.shifts.destroy', $middleShiftId))
            ->assertForbidden();

        $this->actingAs($adminStaffUser)
            ->deleteJson(route('roster.shifts.destroy', $middleShiftId))
            ->assertForbidden();

        $this->actingAs($fixture['managerUser'])
            ->deleteJson(route('roster.shifts.destroy', $middleShiftId))
            ->assertForbidden();

        $this->assertTrue($fixture['adminUser']->can('delete', Shift::findOrFail($middleShiftId)));
        $this->assertTrue($superUser->can('delete', Shift::findOrFail($middleShiftId)));
        $this->assertTrue($superAdmin->can('delete', Shift::findOrFail($middleShiftId)));

        $this->actingAs($fixture['adminUser'])
            ->deleteJson(route('roster.shifts.destroy', $middleShiftId))
            ->assertOk()
            ->assertJsonPath('deleted_id', $middleShiftId);
    }

    public function test_module_4_mangkir_indicator_single_query_and_dashboard_excludes_off_shifts(): void
    {
        Carbon::setTestNow(Carbon::create(2026, 11, 20, 10, 0, 0, 'Asia/Jakarta'));
        $fixture = $this->createFixture();

        // Past date 2026-11-18: staffEmp scheduled MO WITHOUT attendance -> MANGKIR
        $mangkirSchedule = WorkSchedule::withoutGlobalScopes()->create([
            'company_id' => $fixture['company']->id,
            'employee_id' => $fixture['staffEmp']->id,
            'shift_id' => $fixture['shiftMo']->id,
            'schedule_date' => '2026-11-18',
            'status' => 'published',
            'created_by' => $fixture['adminUser']->id,
        ]);

        // Past date 2026-11-19: staffEmp scheduled MO WITH attendance -> NOT mangkir
        $attendedSchedule = WorkSchedule::withoutGlobalScopes()->create([
            'company_id' => $fixture['company']->id,
            'employee_id' => $fixture['staffEmp']->id,
            'shift_id' => $fixture['shiftMo']->id,
            'schedule_date' => '2026-11-19',
            'status' => 'published',
            'created_by' => $fixture['adminUser']->id,
        ]);
        Attendance::withoutGlobalScopes()->create([
            'company_id' => $fixture['company']->id,
            'employee_id' => $fixture['staffEmp']->id,
            'work_schedule_id' => $attendedSchedule->id,
            'clock_in_at' => Carbon::create(2026, 11, 19, 7, 2, 0, 'Asia/Jakarta'),
            'status' => 'on_time',
        ]);

        // Past date 2026-11-17: staffEmp scheduled OFF -> NOT mangkir
        WorkSchedule::withoutGlobalScopes()->create([
            'company_id' => $fixture['company']->id,
            'employee_id' => $fixture['staffEmp']->id,
            'shift_id' => $fixture['shiftOff']->id,
            'schedule_date' => '2026-11-17',
            'status' => 'published',
            'created_by' => $fixture['adminUser']->id,
        ]);

        // Today 2026-11-20: staffEmp scheduled MO (not past yet) -> NOT mangkir
        WorkSchedule::withoutGlobalScopes()->create([
            'company_id' => $fixture['company']->id,
            'employee_id' => $fixture['staffEmp']->id,
            'shift_id' => $fixture['shiftMo']->id,
            'schedule_date' => '2026-11-20',
            'status' => 'published',
            'created_by' => $fixture['adminUser']->id,
        ]);

        // Today 2026-11-20: managerEmp scheduled OFF -> MUST be excluded from Dashboard Today Schedules
        WorkSchedule::withoutGlobalScopes()->create([
            'company_id' => $fixture['company']->id,
            'employee_id' => $fixture['managerEmp']->id,
            'shift_id' => $fixture['shiftOff']->id,
            'schedule_date' => '2026-11-20',
            'status' => 'published',
            'created_by' => $fixture['adminUser']->id,
        ]);

        // Verify Roster uses at most 1 query on `attendances` (no N+1) and sets is_mangkir accurately
        DB::enableQueryLog();
        $rosterResponse = $this->actingAs($fixture['adminUser'])
            ->get(route('roster.index', ['month' => 11, 'year' => 2026]));
        $queries = DB::getQueryLog();
        DB::disableQueryLog();

        $attendanceQueries = array_filter(
            $queries,
            fn (array $q) => str_contains(strtolower($q['query']), 'from "attendances"')
                || str_contains(strtolower($q['query']), 'from `attendances`')
        );
        $this->assertLessThanOrEqual(1, count($attendanceQueries), 'Roster attendance lookup must run in at most 1 query.');

        $rosterResponse->assertOk()
            ->assertSee('line-through border-red-500 text-red-500', escape: false)
            ->assertSee('sched.is_mangkir', escape: false)
            ->assertDontSee('❌', escape: false);

        $matrix = $rosterResponse->viewData('schedulesMatrix');
        $empMatrix = $matrix[$fixture['staffEmp']->id] ?? [];

        $this->assertTrue($empMatrix['2026-11-18'][0]['is_mangkir']);
        $this->assertFalse($empMatrix['2026-11-19'][0]['is_mangkir']);
        $this->assertFalse($empMatrix['2026-11-17'][0]['is_mangkir']);
        $this->assertFalse($empMatrix['2026-11-20'][0]['is_mangkir']);
        $this->assertSame($mangkirSchedule->id, $empMatrix['2026-11-18'][0]['id']);

        // Dashboard Today Schedules button is green and excludes OFF schedules
        $dashboardResponse = $this->actingAs($fixture['adminUser'])
            ->get(route('dashboard'));

        $dashboardResponse->assertOk()
            ->assertSee('bg-green-600 hover:bg-green-700', escape: false)
            ->assertSee('Dewi Receptionist')
            ->assertDontSee('Agus FO Manager');

        $todaySchedules = $dashboardResponse->viewData('todaySchedules');
        $this->assertCount(1, $todaySchedules);
        $this->assertSame($fixture['staffEmp']->id, $todaySchedules->first()->employee_id);
    }
}
