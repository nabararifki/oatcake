<?php

namespace Tests\Feature;

use App\Models\Attendance;
use App\Models\Company;
use App\Models\Department;
use App\Models\Employee;
use App\Models\Shift;
use App\Models\User;
use App\Models\WorkSchedule;
use Carbon\Carbon;
use Database\Seeders\CompanySeeder;
use Database\Seeders\NovotelOrganizationSeeder;
use Database\Seeders\NovotelShiftSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class V140Phase3Test extends TestCase
{
    use RefreshDatabase;

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    /**
     * @return array{
     *     hotelA: Company,
     *     hotelB: Company,
     *     foDeptA: Department,
     *     hkDeptA: Department,
     *     managerUser: User,
     *     managerEmp: Employee,
     *     staffUser: User,
     *     staffEmp: Employee,
     *     draftUser: User,
     *     draftEmp: Employee,
     *     offUser: User,
     *     offEmp: Employee,
     *     leaveUser: User,
     *     leaveEmp: Employee,
     *     tenantBUser: User,
     *     tenantBEmp: Employee,
     *     shiftDayA: Shift,
     *     shiftNightA: Shift,
     *     shiftOffA: Shift,
     *     shiftNightB: Shift
     * }
     */
    protected function seedFixture(): array
    {
        $this->seed([
            CompanySeeder::class,
            NovotelOrganizationSeeder::class,
            NovotelShiftSeeder::class,
        ]);

        $hotelA = Company::where('code', 'NOVOTEL-YIA')->firstOrFail();
        $hotelB = Company::create([
            'code' => 'MERCURE-SBY',
            'name' => 'Mercure Surabaya Grand Mirama',
            'latitude' => '-7.2856000',
            'longitude' => '112.7421000',
            'geofence_radius_meters' => 150,
            'accent_color' => '#7C3AED',
            'is_active' => true,
        ]);

        $foDeptA = Department::withoutGlobalScopes()->where('company_id', $hotelA->id)->where('code', 'FO')->firstOrFail();
        $hkDeptA = Department::withoutGlobalScopes()->where('company_id', $hotelA->id)->where('code', 'HK')->firstOrFail();
        $foDeptB = Department::withoutGlobalScopes()->create([
            'company_id' => $hotelB->id,
            'code' => 'FO',
            'name' => 'Front Office Mercure',
            'is_operational' => true,
            'min_staff_per_shift' => 2,
            'is_executive_oversight' => false,
        ]);

        $shiftDayA = Shift::withoutGlobalScopes()->where('company_id', $hotelA->id)->where('code', 'MO')->firstOrFail();
        $shiftNightA = Shift::withoutGlobalScopes()->where('company_id', $hotelA->id)->where('code', 'NI')->firstOrFail();
        $shiftOffA = Shift::withoutGlobalScopes()->create([
            'company_id' => $hotelA->id,
            'code' => 'OFF',
            'name' => 'Day Off',
            'start_time' => '00:00:00',
            'end_time' => '00:00:00',
            'grace_period_minutes' => 0,
            'color_badge' => '#71717A',
            'is_active' => true,
        ]);
        $shiftNightB = Shift::withoutGlobalScopes()->create([
            'company_id' => $hotelB->id,
            'code' => 'NI',
            'name' => 'Night Shift Mercure',
            'start_time' => '23:00:00',
            'end_time' => '07:00:00',
            'grace_period_minutes' => 15,
            'color_badge' => '#7C3AED',
            'is_active' => true,
        ]);

        $managerUser = User::create([
            'company_id' => $hotelA->id,
            'name' => 'Raka Manager FO',
            'username' => 'raka_mgr_p3',
            'email' => 'raka.p3@novotel-yia.com',
            'password' => Hash::make('Password123!'),
            'role' => 'manager',
            'is_active' => true,
        ]);
        $managerEmp = Employee::withoutGlobalScopes()->create([
            'company_id' => $hotelA->id,
            'user_id' => $managerUser->id,
            'department_id' => $foDeptA->id,
            'position' => 'FO Manager',
            'join_date' => '2025-01-01',
            'status' => 'active',
        ]);

        $staffUser = User::create([
            'company_id' => $hotelA->id,
            'name' => 'Bagas Night Agent',
            'username' => 'bagas_ni_p3',
            'email' => 'bagas.p3@novotel-yia.com',
            'password' => Hash::make('Password123!'),
            'role' => 'user',
            'is_active' => true,
        ]);
        $staffEmp = Employee::withoutGlobalScopes()->create([
            'company_id' => $hotelA->id,
            'user_id' => $staffUser->id,
            'department_id' => $foDeptA->id,
            'manager_id' => $managerEmp->id,
            'position' => 'Night Auditor',
            'join_date' => '2025-01-05',
            'status' => 'active',
        ]);

        $draftUser = User::create([
            'company_id' => $hotelA->id,
            'name' => 'Dina Draft Night',
            'username' => 'dina_draft_p3',
            'email' => 'dina.p3@novotel-yia.com',
            'password' => Hash::make('Password123!'),
            'role' => 'user',
            'is_active' => true,
        ]);
        $draftEmp = Employee::withoutGlobalScopes()->create([
            'company_id' => $hotelA->id,
            'user_id' => $draftUser->id,
            'department_id' => $hkDeptA->id,
            'position' => 'HK Attendant',
            'join_date' => '2025-01-10',
            'status' => 'active',
        ]);

        $offUser = User::create([
            'company_id' => $hotelA->id,
            'name' => 'Eko Off Yesterday',
            'username' => 'eko_off_p3',
            'email' => 'eko.p3@novotel-yia.com',
            'password' => Hash::make('Password123!'),
            'role' => 'user',
            'is_active' => true,
        ]);
        $offEmp = Employee::withoutGlobalScopes()->create([
            'company_id' => $hotelA->id,
            'user_id' => $offUser->id,
            'department_id' => $hkDeptA->id,
            'position' => 'HK Attendant',
            'join_date' => '2025-01-12',
            'status' => 'active',
        ]);

        $leaveUser = User::create([
            'company_id' => $hotelA->id,
            'name' => 'Fajar Leave Yesterday',
            'username' => 'fajar_leave_p3',
            'email' => 'fajar.p3@novotel-yia.com',
            'password' => Hash::make('Password123!'),
            'role' => 'user',
            'is_active' => true,
        ]);
        $leaveEmp = Employee::withoutGlobalScopes()->create([
            'company_id' => $hotelA->id,
            'user_id' => $leaveUser->id,
            'department_id' => $foDeptA->id,
            'position' => 'Bellboy',
            'join_date' => '2025-01-15',
            'status' => 'active',
        ]);

        $tenantBUser = User::create([
            'company_id' => $hotelB->id,
            'name' => 'Sinta TenantB Night',
            'username' => 'sinta_b_p3',
            'email' => 'sinta.p3@mercure-slipi.com',
            'password' => Hash::make('Password123!'),
            'role' => 'user',
            'is_active' => true,
        ]);
        $tenantBEmp = Employee::withoutGlobalScopes()->create([
            'company_id' => $hotelB->id,
            'user_id' => $tenantBUser->id,
            'department_id' => $foDeptB->id,
            'position' => 'Night Auditor B',
            'join_date' => '2025-01-20',
            'status' => 'active',
        ]);

        return compact(
            'hotelA',
            'hotelB',
            'foDeptA',
            'hkDeptA',
            'managerUser',
            'managerEmp',
            'staffUser',
            'staffEmp',
            'draftUser',
            'draftEmp',
            'offUser',
            'offEmp',
            'leaveUser',
            'leaveEmp',
            'tenantBUser',
            'tenantBEmp',
            'shiftDayA',
            'shiftNightA',
            'shiftOffA',
            'shiftNightB'
        );
    }

    public function test_yesterday_published_overnight_shift_remains_visible_all_day_and_excludes_invalid_yesterday_entries(): void
    {
        Carbon::setTestNow(Carbon::create(2026, 12, 13, 2, 30, 0, 'Asia/Jakarta'));
        $f = $this->seedFixture();

        $yesterdayStr = Carbon::yesterday('Asia/Jakarta')->toDateString();

        // 1. Valid published overnight shift from yesterday (MUST show all day today)
        $validOvernight = WorkSchedule::withoutGlobalScopes()->create([
            'company_id' => $f['hotelA']->id,
            'employee_id' => $f['staffEmp']->id,
            'shift_id' => $f['shiftNightA']->id,
            'schedule_date' => $yesterdayStr,
            'status' => 'published',
            'created_by' => $f['managerUser']->id,
        ]);

        // 2. Yesterday non-overnight shift (MUST NOT appear today)
        WorkSchedule::withoutGlobalScopes()->create([
            'company_id' => $f['hotelA']->id,
            'employee_id' => $f['managerEmp']->id,
            'shift_id' => $f['shiftDayA']->id,
            'schedule_date' => $yesterdayStr,
            'status' => 'published',
            'created_by' => $f['managerUser']->id,
        ]);

        // 3. Yesterday draft overnight shift (MUST NOT appear even for manager)
        WorkSchedule::withoutGlobalScopes()->create([
            'company_id' => $f['hotelA']->id,
            'employee_id' => $f['draftEmp']->id,
            'shift_id' => $f['shiftNightA']->id,
            'schedule_date' => $yesterdayStr,
            'status' => 'draft',
            'created_by' => $f['managerUser']->id,
        ]);

        // 4. Yesterday OFF schedule (MUST NOT appear)
        WorkSchedule::withoutGlobalScopes()->create([
            'company_id' => $f['hotelA']->id,
            'employee_id' => $f['offEmp']->id,
            'shift_id' => $f['shiftOffA']->id,
            'schedule_date' => $yesterdayStr,
            'status' => 'published',
            'created_by' => $f['managerUser']->id,
        ]);

        // 5. Yesterday LEAVE schedule (MUST NOT appear even if linked to overnight shift)
        WorkSchedule::withoutGlobalScopes()->create([
            'company_id' => $f['hotelA']->id,
            'employee_id' => $f['leaveEmp']->id,
            'shift_id' => $f['shiftNightA']->id,
            'schedule_date' => $yesterdayStr,
            'status' => 'published',
            'notes' => 'LEAVE:AL:1|Approved annual leave',
            'created_by' => $f['managerUser']->id,
        ]);

        // 6. Tenant B overnight shift yesterday (MUST NOT leak to Hotel A)
        WorkSchedule::withoutGlobalScopes()->create([
            'company_id' => $f['hotelB']->id,
            'employee_id' => $f['tenantBEmp']->id,
            'shift_id' => $f['shiftNightB']->id,
            'schedule_date' => $yesterdayStr,
            'status' => 'published',
            'created_by' => $f['tenantBUser']->id,
        ]);

        // Morning check (02:30 WIB - while overnight shift is still running)
        $morningHtml = $this->actingAs($f['managerUser'])->get(route('dashboard'));
        $morningHtml->assertOk()
            ->assertSee('Bagas Night Agent')
            ->assertSee(__('dashboard.badge_started_yesterday'))
            ->assertSee('data-schedule-id="' . $validOvernight->id . '"', false)
            ->assertSee('data-overnight-yesterday="true"', false)
            ->assertDontSee('Dina Draft Night')
            ->assertDontSee('Eko Off Yesterday')
            ->assertDontSee('Fajar Leave Yesterday')
            ->assertDontSee('Sinta TenantB Night');

        $morningSchedules = $morningHtml->viewData('todaySchedules');
        $this->assertCount(1, $morningSchedules);
        $this->assertSame($validOvernight->id, $morningSchedules->first()->id);

        $morningJson = $this->actingAs($f['managerUser'])->getJson(route('dashboard'));
        $morningJson->assertOk()
            ->assertJsonPath('total_scheduled', 1)
            ->assertJsonCount(1, 'schedules')
            ->assertJsonPath('schedules.0.id', $validOvernight->id);

        // Evening check (19:45 WIB - long after 07:00 shift end time!)
        Carbon::setTestNow(Carbon::create(2026, 12, 13, 19, 45, 0, 'Asia/Jakarta'));

        $eveningJson = $this->actingAs($f['staffUser'])->getJson(route('dashboard'));
        $eveningJson->assertOk()
            ->assertJsonPath('total_scheduled', 1)
            ->assertJsonCount(1, 'schedules')
            ->assertJsonPath('schedules.0.id', $validOvernight->id)
            ->assertJsonPath('schedules.0.employee_name', 'Bagas Night Agent')
            ->assertJsonPath('schedules.0.is_overnight', true)
            ->assertJsonPath('schedules.0.is_overnight_from_yesterday', true)
            ->assertJsonPath('schedules.0.origin_date', $yesterdayStr);

        $eveningHtml = $this->actingAs($f['staffUser'])->get(route('dashboard'));
        $eveningHtml->assertOk()
            ->assertSee('Bagas Night Agent')
            ->assertSee(__('dashboard.badge_started_yesterday'))
            ->assertDontSee('Sinta TenantB Night');
    }

    public function test_consecutive_night_shifts_yesterday_and_today_do_not_collide_for_same_employee(): void
    {
        Carbon::setTestNow(Carbon::create(2026, 12, 13, 14, 0, 0, 'Asia/Jakarta'));
        $f = $this->seedFixture();

        $yesterdayStr = Carbon::yesterday('Asia/Jakarta')->toDateString();
        $todayStr = Carbon::today('Asia/Jakarta')->toDateString();

        $yesterdayNight = WorkSchedule::withoutGlobalScopes()->create([
            'company_id' => $f['hotelA']->id,
            'employee_id' => $f['staffEmp']->id,
            'shift_id' => $f['shiftNightA']->id,
            'schedule_date' => $yesterdayStr,
            'status' => 'published',
            'created_by' => $f['managerUser']->id,
        ]);

        $todayNight = WorkSchedule::withoutGlobalScopes()->create([
            'company_id' => $f['hotelA']->id,
            'employee_id' => $f['staffEmp']->id,
            'shift_id' => $f['shiftNightA']->id,
            'schedule_date' => $todayStr,
            'status' => 'published',
            'created_by' => $f['managerUser']->id,
        ]);

        $jsonResp = $this->actingAs($f['staffUser'])->getJson(route('dashboard'));
        $jsonResp->assertOk()
            ->assertJsonPath('total_scheduled', 2)
            ->assertJsonCount(2, 'schedules')
            ->assertJsonPath('schedules.0.id', $yesterdayNight->id)
            ->assertJsonPath('schedules.0.is_overnight_from_yesterday', true)
            ->assertJsonPath('schedules.1.id', $todayNight->id)
            ->assertJsonPath('schedules.1.is_overnight_from_yesterday', false);

        $htmlResp = $this->actingAs($f['staffUser'])->get(route('dashboard'));
        $htmlResp->assertOk()
            ->assertSee('data-schedule-id="' . $yesterdayNight->id . '"', false)
            ->assertSee('data-schedule-id="' . $todayNight->id . '"', false)
            ->assertSee('data-overnight-yesterday="true"', false)
            ->assertSee('data-overnight-yesterday="false"', false)
            ->assertSee(__('dashboard.badge_started_yesterday'));
    }

    public function test_dashboard_locks_clock_in_and_clock_out_buttons_until_gps_verified_and_renders_retry_flow(): void
    {
        Carbon::setTestNow(Carbon::create(2026, 12, 13, 8, 0, 0, 'Asia/Jakarta'));
        $f = $this->seedFixture();

        // 1. State before Clock-In
        $clockInHtml = $this->actingAs($f['staffUser'])->get(route('dashboard'))
            ->assertOk()
            ->getContent();

        $this->assertStringContainsString("gpsState: 'checking'", $clockInHtml);
        $this->assertStringContainsString(':disabled="isClockInLocked"', $clockInHtml);
        $this->assertStringContainsString(':disabled="submitting || !selfieInFile || !isOnline || !isGpsVerified"', $clockInHtml);
        $this->assertStringContainsString(':disabled="submittingOutside || !isOnline || !isGpsVerified"', $clockInHtml);
        $this->assertStringContainsString('retryGps()', $clockInHtml);
        $this->assertStringContainsString("navigator.permissions.query({ name: 'geolocation' })", $clockInHtml);
        $this->assertStringContainsString('permissionStatus.onchange', $clockInHtml);
        $this->assertStringContainsString('maximumAge: 0', $clockInHtml);
        $this->assertStringContainsString(__('attendance.gps_permission_denied_guide'), $clockInHtml);
        $this->assertStringNotContainsString('clock-out-gps-warning-modal', $clockInHtml);
        $this->assertStringNotContainsString('allowGpsFallback', $clockInHtml);

        // 2. State after active Clock-In (awaiting Clock-Out)
        $todayShiftSchedule = WorkSchedule::withoutGlobalScopes()->create([
            'company_id' => $f['hotelA']->id,
            'employee_id' => $f['staffEmp']->id,
            'shift_id' => $f['shiftDayA']->id,
            'schedule_date' => Carbon::today('Asia/Jakarta')->toDateString(),
            'status' => 'published',
        ]);

        Attendance::withoutGlobalScopes()->create([
            'company_id' => $f['hotelA']->id,
            'employee_id' => $f['staffEmp']->id,
            'work_schedule_id' => $todayShiftSchedule->id,
            'clock_in_at' => Carbon::create(2026, 12, 13, 7, 0, 0, 'Asia/Jakarta'),
            'clock_in_latitude' => -7.9048250,
            'clock_in_longitude' => 110.0572110,
            'clock_in_distance_meters' => 0,
            'status' => 'on_time',
            'is_outside_geofence' => false,
        ]);

        $clockOutHtml = $this->actingAs($f['staffUser'])->get(route('dashboard'))
            ->assertOk()
            ->getContent();

        $this->assertStringContainsString(':disabled="isClockOutLocked"', $clockOutHtml);
        $this->assertStringContainsString(':disabled="submitting || !selfieOutFile || !isOnline || !isGpsVerified"', $clockOutHtml);
        $this->assertStringNotContainsString('clock-out-gps-warning-modal', $clockOutHtml);
    }

    public function test_backend_rejects_clock_in_outside_and_clock_out_without_valid_gps_coordinates(): void
    {
        Storage::fake('local');
        Carbon::setTestNow(Carbon::create(2026, 12, 13, 7, 0, 0, 'Asia/Jakarta'));
        $f = $this->seedFixture();

        $schedule = WorkSchedule::withoutGlobalScopes()->create([
            'company_id' => $f['hotelA']->id,
            'employee_id' => $f['staffEmp']->id,
            'shift_id' => $f['shiftDayA']->id,
            'schedule_date' => '2026-12-13',
            'status' => 'published',
        ]);

        // 1. Clock-In without coordinates -> 422
        $this->actingAs($f['staffUser'])
            ->postJson(route('attendance.clockIn'), [
                'photo' => UploadedFile::fake()->image('in.jpg'),
            ])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['latitude', 'longitude']);

        // 2. Clock-In out-of-range coordinate -> 422
        $this->actingAs($f['staffUser'])
            ->postJson(route('attendance.clockIn'), [
                'latitude' => 95.123,
                'longitude' => 110.0572110,
                'photo' => UploadedFile::fake()->image('in.jpg'),
            ])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['latitude']);

        // 3. Outside Duty Clock-In without coordinates -> 422
        $this->actingAs($f['staffUser'])
            ->postJson(route('attendance.clockInOutside'), [
                'outside_category' => 'client_visit',
                'outside_location_name' => 'Partner Office',
                'notes' => 'Client meeting agenda',
                'photo' => UploadedFile::fake()->image('outside.jpg'),
            ])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['latitude', 'longitude']);

        // 4. Create active Clock-In session, then try Clock-Out without coordinates -> 422
        Attendance::withoutGlobalScopes()->create([
            'company_id' => $f['hotelA']->id,
            'employee_id' => $f['staffEmp']->id,
            'work_schedule_id' => $schedule->id,
            'clock_in_at' => Carbon::create(2026, 12, 13, 7, 0, 0, 'Asia/Jakarta'),
            'clock_in_latitude' => -7.9048250,
            'clock_in_longitude' => 110.0572110,
            'clock_in_distance_meters' => 0,
            'status' => 'on_time',
            'is_outside_geofence' => false,
        ]);

        Carbon::setTestNow(Carbon::create(2026, 12, 13, 15, 0, 0, 'Asia/Jakarta'));

        $this->actingAs($f['staffUser'])
            ->postJson(route('attendance.clockOut'), [
                'photo' => UploadedFile::fake()->image('out.jpg'),
            ])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['latitude', 'longitude']);
    }
}
