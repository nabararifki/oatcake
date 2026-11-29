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
use Carbon\Carbon;
use Database\Seeders\DefaultTagSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

class V12Phase3Test extends TestCase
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
     *     viewerUser: User,
     *     viewerEmp: Employee,
     *     shiftMo: Shift,
     *     shiftAf: Shift
     * }
     */
    protected function createFixture(): array
    {
        $company = Company::create([
            'code' => 'OAT-P3',
            'name' => 'Oatcake Phase 3 Resort',
            'latitude' => -7.9048250,
            'longitude' => 110.0572110,
            'geofence_radius' => 150,
            'geofence_radius_meters' => 150,
            'timezone' => 'Asia/Jakarta',
            'is_active' => true,
        ]);

        DefaultTagSeeder::seedForCompany($company);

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
            'name' => 'Admin HR Phase 3',
            'username' => 'admin_p3',
            'email' => 'admin.p3@oatcake.test',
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
            'name' => 'Manager FO Phase 3',
            'username' => 'mgr_p3',
            'email' => 'mgr.p3@oatcake.test',
            'password' => Hash::make('Password123!'),
            'role' => 'manager',
            'is_active' => true,
        ]);

        $managerEmp = Employee::withoutGlobalScopes()->create([
            'company_id' => $company->id,
            'user_id' => $managerUser->id,
            'department_id' => $department->id,
            'position' => 'FO Manager',
            'join_date' => '2024-01-15',
            'status' => 'active',
        ]);

        $staffUser = User::create([
            'company_id' => $company->id,
            'name' => 'Dewi Receptionist P3',
            'username' => 'dewi_p3',
            'email' => 'dewi.p3@oatcake.test',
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
            'join_date' => '2025-01-01',
            'status' => 'active',
        ]);

        $viewerUser = User::create([
            'company_id' => $company->id,
            'name' => 'Audit Viewer P3',
            'username' => 'viewer_p3',
            'email' => 'viewer.p3@oatcake.test',
            'password' => Hash::make('Password123!'),
            'role' => 'user',
            'is_active' => true,
        ]);

        $viewerEmp = Employee::withoutGlobalScopes()->create([
            'company_id' => $company->id,
            'user_id' => $viewerUser->id,
            'department_id' => $department->id,
            'position' => 'Roster Auditor',
            'join_date' => '2025-01-05',
            'status' => 'active',
        ]);

        $viewAllSchedulesTag = Tag::withoutGlobalScopes()
            ->where('company_id', $company->id)
            ->where('system_code', 'VIEW_ALL_SCHEDULES')
            ->firstOrFail();
        $viewerEmp->tags()->sync([$viewAllSchedulesTag->id]);

        $shiftMo = Shift::withoutGlobalScopes()->create([
            'company_id' => $company->id,
            'code' => 'MO',
            'name' => 'Morning Shift',
            'start_time' => '07:00:00',
            'end_time' => '15:00:00',
            'cross_day' => false,
            'grace_period_minutes' => 15,
            'color_badge' => '#3B82F6',
            'is_active' => true,
        ]);

        $shiftAf = Shift::withoutGlobalScopes()->create([
            'company_id' => $company->id,
            'code' => 'AF',
            'name' => 'Afternoon Shift',
            'start_time' => '15:00:00',
            'end_time' => '23:00:00',
            'cross_day' => false,
            'grace_period_minutes' => 15,
            'color_badge' => '#10B981',
            'is_active' => true,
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
            'viewerUser',
            'viewerEmp',
            'shiftMo',
            'shiftAf'
        );
    }

    public function test_camera_progressive_fallback_without_hard_resolution_lock(): void
    {
        $fixture = $this->createFixture();

        $html = $this->actingAs($fixture['staffUser'])
            ->get(route('dashboard'))
            ->assertOk()
            ->getContent();

        $this->assertStringNotContainsString('width: { ideal: 1280 }', $html);
        $this->assertStringNotContainsString('height: { ideal: 720 }', $html);
        $this->assertStringNotContainsString('enumerateDevices', $html);
        $this->assertStringContainsString('video: { facingMode: "user" }, audio: false', $html);
        $this->assertStringContainsString('video: true, audio: false', $html);
        $this->assertStringContainsString('console.warn', $html);
        $this->assertStringContainsString('console.error', $html);
        $this->assertStringContainsString('capture="user"', $html);
    }

    public function test_roster_multi_select_tag_filter_modal_and_where_in_query(): void
    {
        app()->setLocale('id');
        Carbon::setTestNow(Carbon::create(2026, 11, 20, 10, 0, 0, 'Asia/Jakarta'));
        $fixture = $this->createFixture();

        $ojtTag = Tag::withoutGlobalScopes()
            ->where('company_id', $fixture['company']->id)
            ->where('system_code', 'OJT')
            ->firstOrFail();

        $dwTag = Tag::withoutGlobalScopes()
            ->where('company_id', $fixture['company']->id)
            ->where('system_code', 'DW')
            ->firstOrFail();

        $fixture['staffEmp']->tags()->sync([$ojtTag->id]);
        $fixture['managerEmp']->tags()->sync([$dwTag->id]);

        // Default render (0 selected tags) shows modal & default label
        $defaultResp = $this->actingAs($fixture['adminUser'])
            ->get(route('roster.index', ['month' => 11, 'year' => 2026]));

        $defaultResp->assertOk()
            ->assertSee('roster-tag-filter', escape: false)
            ->assertSee('roster-tag-filter-modal', escape: false)
            ->assertSee('name="tag_ids[]"', escape: false)
            ->assertSee('Semua Tag Staf');

        // Multi-select filter with 2 tag IDs returns employees owning either tag & shows count label
        $multiResp = $this->actingAs($fixture['adminUser'])
            ->get(route('roster.index', [
                'month' => 11,
                'year' => 2026,
                'tag_ids' => [$ojtTag->id, $dwTag->id],
            ]));

        $multiResp->assertOk()
            ->assertSee('2 Tag Terpilih')
            ->assertSee('<input type="hidden" name="tag_ids[]" value="'.$ojtTag->id.'"', escape: false)
            ->assertSee('<input type="hidden" name="tag_ids[]" value="'.$dwTag->id.'"', escape: false);

        $filteredIds = $multiResp->viewData('employees')->pluck('id')->all();
        $this->assertContains($fixture['staffEmp']->id, $filteredIds);
        $this->assertContains($fixture['managerEmp']->id, $filteredIds);
        $this->assertNotContains($fixture['adminEmp']->id, $filteredIds);

        // Read-only viewer with VIEW_ALL_SCHEDULES also renders the tag filter modal (placed outside @if($canEdit))
        $viewerResp = $this->actingAs($fixture['viewerUser'])
            ->get(route('roster.index', ['month' => 11, 'year' => 2026]));

        $viewerResp->assertOk()
            ->assertSee('roster-tag-filter-modal', escape: false);

        // Backward compatibility with legacy single tag_id parameter
        $legacyResp = $this->actingAs($fixture['adminUser'])
            ->get(route('roster.index', [
                'month' => 11,
                'year' => 2026,
                'tag_id' => $ojtTag->id,
            ]));

        $legacyResp->assertOk()
            ->assertSee('1 Tag Terpilih');
        $legacyIds = $legacyResp->viewData('employees')->pluck('id')->all();
        $this->assertSame([$fixture['staffEmp']->id], $legacyIds);
    }

    public function test_roster_attendance_anomalies_inline_svg_and_anti_n_plus_one(): void
    {
        app()->setLocale('id');
        // Now: 2026-11-20 10:00:00 WIB
        Carbon::setTestNow(Carbon::create(2026, 11, 20, 10, 0, 0, 'Asia/Jakarta'));
        $fixture = $this->createFixture();

        // 1. Nov 17: Normal on-time clocked-in & clocked-out -> no anomalies
        $normalSchedule = WorkSchedule::withoutGlobalScopes()->create([
            'company_id' => $fixture['company']->id,
            'employee_id' => $fixture['staffEmp']->id,
            'shift_id' => $fixture['shiftMo']->id,
            'schedule_date' => '2026-11-17',
            'status' => 'published',
            'created_by' => $fixture['adminUser']->id,
        ]);
        Attendance::withoutGlobalScopes()->create([
            'company_id' => $fixture['company']->id,
            'employee_id' => $fixture['staffEmp']->id,
            'work_schedule_id' => $normalSchedule->id,
            'clock_in_at' => Carbon::create(2026, 11, 17, 7, 5, 0, 'Asia/Jakarta'),
            'clock_out_at' => Carbon::create(2026, 11, 17, 15, 2, 0, 'Asia/Jakarta'),
            'status' => 'on_time',
            'late_minutes' => 0,
        ]);

        // 2. Nov 18: Late clock-in (07:35 WIB, grace 15m ends 07:15) + missing clock-out (>12h past 15:00 -> > 2026-11-19 03:00 WIB)
        $lateMissingClockOutSchedule = WorkSchedule::withoutGlobalScopes()->create([
            'company_id' => $fixture['company']->id,
            'employee_id' => $fixture['staffEmp']->id,
            'shift_id' => $fixture['shiftMo']->id,
            'schedule_date' => '2026-11-18',
            'status' => 'published',
            'created_by' => $fixture['adminUser']->id,
        ]);
        Attendance::withoutGlobalScopes()->create([
            'company_id' => $fixture['company']->id,
            'employee_id' => $fixture['staffEmp']->id,
            'work_schedule_id' => $lateMissingClockOutSchedule->id,
            'clock_in_at' => Carbon::create(2026, 11, 18, 7, 35, 0, 'Asia/Jakarta'),
            'clock_out_at' => null,
            'status' => 'late',
            'late_minutes' => 35,
        ]);

        // 3. Nov 19: Afternoon shift (ends 2026-11-19 23:00 -> +12h = 2026-11-20 11:00 > current 10:00) without clock_out -> NOT missing clock-out yet
        $within12hSchedule = WorkSchedule::withoutGlobalScopes()->create([
            'company_id' => $fixture['company']->id,
            'employee_id' => $fixture['staffEmp']->id,
            'shift_id' => $fixture['shiftAf']->id,
            'schedule_date' => '2026-11-19',
            'status' => 'published',
            'created_by' => $fixture['adminUser']->id,
        ]);
        Attendance::withoutGlobalScopes()->create([
            'company_id' => $fixture['company']->id,
            'employee_id' => $fixture['staffEmp']->id,
            'work_schedule_id' => $within12hSchedule->id,
            'clock_in_at' => Carbon::create(2026, 11, 19, 14, 58, 0, 'Asia/Jakarta'),
            'clock_out_at' => null,
            'status' => 'on_time',
            'late_minutes' => 0,
        ]);

        // 4. Nov 16: Past scheduled shift with zero attendance -> Mangkir
        $mangkirSchedule = WorkSchedule::withoutGlobalScopes()->create([
            'company_id' => $fixture['company']->id,
            'employee_id' => $fixture['staffEmp']->id,
            'shift_id' => $fixture['shiftMo']->id,
            'schedule_date' => '2026-11-16',
            'status' => 'published',
            'created_by' => $fixture['adminUser']->id,
        ]);

        DB::enableQueryLog();
        $response = $this->actingAs($fixture['adminUser'])
            ->get(route('roster.index', ['month' => 11, 'year' => 2026]));
        $queries = DB::getQueryLog();
        DB::disableQueryLog();

        $attendanceQueries = array_filter(
            $queries,
            fn (array $q) => str_contains(strtolower($q['query']), 'from "attendances"')
                || str_contains(strtolower($q['query']), 'from `attendances`')
        );
        $this->assertLessThanOrEqual(1, count($attendanceQueries), 'Roster attendance lookup must stay within 1 SQL query.');

        $response->assertOk()
            ->assertSee('sched.is_late', escape: false)
            ->assertSee('sched.is_missing_clock_out', escape: false)
            ->assertSee('sched.is_mangkir', escape: false)
            ->assertSee('border-red-500', escape: false)
            ->assertSee('border-dashed', escape: false)
            ->assertDontSee('❌', escape: false)
            ->assertDontSee('fontawesome', escape: false);

        $matrix = $response->viewData('schedulesMatrix');
        $empMatrix = $matrix[$fixture['staffEmp']->id] ?? [];

        // Nov 17 Normal
        $this->assertFalse($empMatrix['2026-11-17'][0]['is_late']);
        $this->assertFalse($empMatrix['2026-11-17'][0]['is_missing_clock_out']);
        $this->assertFalse($empMatrix['2026-11-17'][0]['is_mangkir']);

        // Nov 18 Late + Missing Clock-Out (> 12h)
        $this->assertTrue($empMatrix['2026-11-18'][0]['is_late']);
        $this->assertSame(35, $empMatrix['2026-11-18'][0]['late_minutes']);
        $this->assertTrue($empMatrix['2026-11-18'][0]['is_missing_clock_out']);
        $this->assertFalse($empMatrix['2026-11-18'][0]['is_mangkir']);

        // Nov 19 Within 12h tolerance
        $this->assertFalse($empMatrix['2026-11-19'][0]['is_late']);
        $this->assertFalse($empMatrix['2026-11-19'][0]['is_missing_clock_out']);
        $this->assertFalse($empMatrix['2026-11-19'][0]['is_mangkir']);

        // Nov 16 Mangkir
        $this->assertFalse($empMatrix['2026-11-16'][0]['is_late']);
        $this->assertFalse($empMatrix['2026-11-16'][0]['is_missing_clock_out']);
        $this->assertTrue($empMatrix['2026-11-16'][0]['is_mangkir']);
        $this->assertSame($mangkirSchedule->id, $empMatrix['2026-11-16'][0]['id']);
    }

    public function test_roster_shift_add_and_edit_modals_include_auto_assign_checkbox(): void
    {
        app()->setLocale('id');
        Carbon::setTestNow(Carbon::create(2026, 11, 20, 10, 0, 0, 'Asia/Jakarta'));
        $fixture = $this->createFixture();

        $html = $this->actingAs($fixture['managerUser'])
            ->get(route('roster.index', ['month' => 11, 'year' => 2026]))
            ->assertOk()
            ->getContent();

        $this->assertStringContainsString('id="new-shift-auto-assignable"', $html);
        $this->assertStringContainsString('x-model="newShift.is_auto_assignable"', $html);
        $this->assertStringContainsString('id="edit-shift-auto-assignable"', $html);
        $this->assertStringContainsString('x-model="editingShift.is_auto_assignable"', $html);
        $this->assertSame(2, substr_count($html, 'Dapat diplot otomatis saat absen tanpa jadwal'));
    }
}
