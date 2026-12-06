<?php

namespace Tests\Feature;

use App\Models\Attendance;
use App\Models\Company;
use App\Models\Department;
use App\Models\Employee;
use App\Models\Shift;
use App\Models\User;
use App\Models\WorkSchedule;
use App\Services\AttendanceGeofenceService;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class V13Phase3Test extends TestCase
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
     *     morningShift: Shift,
     *     nightShift: Shift,
     *     adminUser: User,
     *     staffUser: User,
     *     staffEmp: Employee
     * }
     */
    protected function createFixture(): array
    {
        $company = Company::create([
            'code' => 'OAT-V13P3',
            'name' => 'Oatcake Phase 3 Hotel',
            'latitude' => -7.9048250,
            'longitude' => 110.0572110,
            'geofence_radius' => 150,
            'geofence_radius_meters' => 150,
            'timezone' => 'Asia/Jakarta',
            'auto_assign_shift_on_clock_in' => true,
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

        $morningShift = Shift::withoutGlobalScopes()->create([
            'company_id' => $company->id,
            'code' => 'MO',
            'name' => 'Morning Shift',
            'start_time' => '08:00:00',
            'end_time' => '16:00:00',
            'cross_day' => false,
            'grace_period_minutes' => 15,
            'is_active' => true,
            'is_auto_assignable' => true,
        ]);

        $nightShift = Shift::withoutGlobalScopes()->create([
            'company_id' => $company->id,
            'code' => 'NI',
            'name' => 'Night Shift',
            'start_time' => '23:00:00',
            'end_time' => '07:00:00',
            'cross_day' => true,
            'grace_period_minutes' => 15,
            'is_active' => true,
            'is_auto_assignable' => true,
        ]);

        $adminUser = User::create([
            'company_id' => $company->id,
            'name' => 'Admin HR P3',
            'username' => 'admin_hr_p3',
            'email' => 'admin.p3@oatcake.test',
            'password' => Hash::make('Password123!'),
            'role' => 'admin_hr',
            'is_active' => true,
        ]);

        $staffUser = User::create([
            'company_id' => $company->id,
            'name' => 'Eko Receptionist',
            'username' => 'eko_p3',
            'email' => 'eko.p3@oatcake.test',
            'password' => Hash::make('Password123!'),
            'role' => 'user',
            'is_active' => true,
        ]);

        $staffEmp = Employee::withoutGlobalScopes()->create([
            'company_id' => $company->id,
            'user_id' => $staffUser->id,
            'department_id' => $department->id,
            'position' => 'Receptionist',
            'join_date' => '2024-01-01',
            'status' => 'active',
        ]);

        return compact('company', 'department', 'morningShift', 'nightShift', 'adminUser', 'staffUser', 'staffEmp');
    }

    public function test_scenario_1_12_hour_breaker_auto_closes_hanging_attendance_and_restores_dashboard_and_clock_in(): void
    {
        Storage::fake('local');
        app()->setLocale('id');
        $fixture = $this->createFixture();

        // Yesterday 08:00-16:00 shift (+12h cutoff = today 04:00 WIB)
        $yesterdaySchedule = WorkSchedule::withoutGlobalScopes()->create([
            'company_id' => $fixture['company']->id,
            'employee_id' => $fixture['staffEmp']->id,
            'shift_id' => $fixture['morningShift']->id,
            'schedule_date' => '2026-12-05',
            'status' => 'published',
        ]);

        $todaySchedule = WorkSchedule::withoutGlobalScopes()->create([
            'company_id' => $fixture['company']->id,
            'employee_id' => $fixture['staffEmp']->id,
            'shift_id' => $fixture['morningShift']->id,
            'schedule_date' => '2026-12-06',
            'status' => 'published',
        ]);

        $hangingAttendance = Attendance::withoutGlobalScopes()->create([
            'company_id' => $fixture['company']->id,
            'employee_id' => $fixture['staffEmp']->id,
            'work_schedule_id' => $yesterdaySchedule->id,
            'clock_in_at' => Carbon::create(2026, 12, 5, 8, 2, 0, 'Asia/Jakarta'),
            'clock_out_at' => null,
            'status' => 'on_time',
            'late_minutes' => 0,
            'notes' => 'Normal morning shift',
        ]);

        // Freeze time at today 07:30 WIB (> yesterday 16:00 + 12h = 04:00 WIB)
        Carbon::setTestNow(Carbon::create(2026, 12, 6, 7, 30, 0, 'Asia/Jakarta'));

        // Visiting Dashboard triggers resolveHangingAttendances() and clears today's widget state
        $dashboardResp = $this->actingAs($fixture['staffUser'])
            ->get(route('dashboard'))
            ->assertOk();

        $this->assertNull($dashboardResp->viewData('todayAttendance'));
        $this->assertSame($todaySchedule->id, $dashboardResp->viewData('todaySchedule')?->id);

        $hangingAttendance->refresh();
        $this->assertSame('pending_verification', $hangingAttendance->status);
        $this->assertNull($hangingAttendance->clock_out_at);
        $this->assertStringContainsString('Normal morning shift', (string) $hangingAttendance->notes);
        $this->assertStringContainsString(
            '[SISTEM] Lupa absen pulang. Sesi ditutup otomatis setelah melewati batas 12 jam dari akhir shift.',
            (string) $hangingAttendance->notes
        );

        // Idempotency check: re-running breaker returns 0 and never duplicates the note
        $secondRun = app(AttendanceGeofenceService::class)->resolveHangingAttendances(
            $fixture['staffEmp']->id,
            Carbon::now('Asia/Jakarta'),
            $fixture['company']->timezone
        );
        $this->assertSame(0, $secondRun);
        $hangingAttendance->refresh();
        $this->assertSame(1, substr_count((string) $hangingAttendance->notes, '[SISTEM] Lupa absen pulang'));

        // Staff can now Clock-In cleanly for today's shift
        $this->actingAs($fixture['staffUser'])
            ->postJson(route('attendance.clockIn'), [
                'latitude' => -7.9048250,
                'longitude' => 110.0572110,
                'photo' => UploadedFile::fake()->image('today_selfie.jpg', 640, 480),
            ])
            ->assertOk()
            ->assertJsonPath('success', true);

        $this->assertDatabaseHas('attendances', [
            'employee_id' => $fixture['staffEmp']->id,
            'work_schedule_id' => $todaySchedule->id,
            'status' => 'on_time',
        ]);
    }

    public function test_scenario_2_strict_12_hour_boundary_protects_cross_midnight_night_shift(): void
    {
        Storage::fake('local');
        app()->setLocale('id');
        $fixture = $this->createFixture();

        // Night shift 2026-12-05 23:00 -> ends 2026-12-06 07:00 (+12h cutoff = 2026-12-06 19:00 WIB)
        $nightSchedule = WorkSchedule::withoutGlobalScopes()->create([
            'company_id' => $fixture['company']->id,
            'employee_id' => $fixture['staffEmp']->id,
            'shift_id' => $fixture['nightShift']->id,
            'schedule_date' => '2026-12-05',
            'status' => 'published',
        ]);

        $nightAttendance = Attendance::withoutGlobalScopes()->create([
            'company_id' => $fixture['company']->id,
            'employee_id' => $fixture['staffEmp']->id,
            'work_schedule_id' => $nightSchedule->id,
            'clock_in_at' => Carbon::create(2026, 12, 5, 22, 55, 0, 'Asia/Jakarta'),
            'clock_out_at' => null,
            'status' => 'on_time',
        ]);

        $service = app(AttendanceGeofenceService::class);

        // At 18:59 (within 12h after 07:00 shift end), must NOT auto-close
        $resolvedBefore = $service->resolveHangingAttendances(
            $fixture['staffEmp']->id,
            Carbon::create(2026, 12, 6, 18, 59, 0, 'Asia/Jakarta'),
            $fixture['company']->timezone
        );
        $this->assertSame(0, $resolvedBefore);
        $nightAttendance->refresh();
        $this->assertSame('on_time', $nightAttendance->status);

        // At 19:01 (past 19:00 cutoff), must auto-close to pending_verification
        $resolvedAfter = $service->resolveHangingAttendances(
            $fixture['staffEmp']->id,
            Carbon::create(2026, 12, 6, 19, 1, 0, 'Asia/Jakarta'),
            $fixture['company']->timezone
        );
        $this->assertSame(1, $resolvedAfter);
        $nightAttendance->refresh();
        $this->assertSame('pending_verification', $nightAttendance->status);
        $this->assertNull($nightAttendance->clock_out_at);
    }

    public function test_scenario_3_active_outside_duty_pending_verification_session_can_still_clock_out_within_12_hours(): void
    {
        Storage::fake('local');
        app()->setLocale('id');
        $fixture = $this->createFixture();

        $todaySchedule = WorkSchedule::withoutGlobalScopes()->create([
            'company_id' => $fixture['company']->id,
            'employee_id' => $fixture['staffEmp']->id,
            'shift_id' => $fixture['morningShift']->id,
            'schedule_date' => '2026-12-06',
            'status' => 'published',
        ]);

        // Staff clocked in outside duty today at 09:00 -> status is already 'pending_verification' with clock_out_at = null
        Carbon::setTestNow(Carbon::create(2026, 12, 6, 17, 0, 0, 'Asia/Jakarta'));

        $outsideAttendance = Attendance::withoutGlobalScopes()->create([
            'company_id' => $fixture['company']->id,
            'employee_id' => $fixture['staffEmp']->id,
            'work_schedule_id' => $todaySchedule->id,
            'clock_in_at' => Carbon::create(2026, 12, 6, 9, 0, 0, 'Asia/Jakarta'),
            'clock_out_at' => null,
            'status' => 'pending_verification',
            'is_outside_geofence' => true,
            'outside_category' => 'client_visit',
            'outside_location_name' => 'Kantor Klien',
            'notes' => 'Pertemuan vendor pagi',
        ]);

        // Dashboard still sees this active session (NOT treated as auto-closed)
        $dashboardResp = $this->actingAs($fixture['staffUser'])
            ->get(route('dashboard'))
            ->assertOk();
        $this->assertSame($outsideAttendance->id, $dashboardResp->viewData('todayAttendance')?->id);

        // Staff can still Clock-Out normally
        $this->actingAs($fixture['staffUser'])
            ->postJson(route('attendance.clockOut'), [
                'latitude' => -7.9048250,
                'longitude' => 110.0572110,
                'photo' => UploadedFile::fake()->image('outside_out.jpg', 640, 480),
            ])
            ->assertOk()
            ->assertJsonPath('success', true);

        $outsideAttendance->refresh();
        $this->assertNotNull($outsideAttendance->clock_out_at);
    }

    public function test_scenario_4_roster_and_verification_console_surface_auto_closed_missing_clock_out(): void
    {
        app()->setLocale('id');
        $fixture = $this->createFixture();

        $yesterdaySchedule = WorkSchedule::withoutGlobalScopes()->create([
            'company_id' => $fixture['company']->id,
            'employee_id' => $fixture['staffEmp']->id,
            'shift_id' => $fixture['morningShift']->id,
            'schedule_date' => '2026-12-05',
            'status' => 'published',
        ]);

        $hangingAttendance = Attendance::withoutGlobalScopes()->create([
            'company_id' => $fixture['company']->id,
            'employee_id' => $fixture['staffEmp']->id,
            'work_schedule_id' => $yesterdaySchedule->id,
            'clock_in_at' => Carbon::create(2026, 12, 5, 8, 5, 0, 'Asia/Jakarta'),
            'clock_out_at' => null,
            'status' => 'on_time',
            'is_outside_geofence' => false,
        ]);

        // Trigger auto-close at 2026-12-06 08:00 WIB
        Carbon::setTestNow(Carbon::create(2026, 12, 6, 8, 0, 0, 'Asia/Jakarta'));
        app(AttendanceGeofenceService::class)->resolveHangingAttendances(
            $fixture['staffEmp']->id,
            Carbon::now('Asia/Jakarta'),
            $fixture['company']->timezone
        );

        // Roster renders is_missing_clock_out = true within 1 attendance SQL query
        DB::enableQueryLog();
        $rosterResp = $this->actingAs($fixture['adminUser'])
            ->get(route('roster.index', ['month' => 12, 'year' => 2026]))
            ->assertOk();
        $queries = DB::getQueryLog();
        DB::disableQueryLog();

        $attendanceQueries = array_filter(
            $queries,
            fn (array $q) => str_contains(strtolower($q['query']), 'from "attendances"')
                || str_contains(strtolower($q['query']), 'from `attendances`')
        );
        $this->assertLessThanOrEqual(1, count($attendanceQueries));

        $matrix = $rosterResp->viewData('schedulesMatrix');
        $this->assertTrue($matrix[$fixture['staffEmp']->id]['2026-12-05'][0]['is_missing_clock_out']);

        // Attendance console lists this auto-closed attendance under pending_verification for manager/HR review
        $attendanceHtml = $this->actingAs($fixture['adminUser'])
            ->get(route('attendance.index', ['status' => 'pending_verification']))
            ->assertOk()
            ->getContent();
        $this->assertStringContainsString('Eko Receptionist', $attendanceHtml);
        $this->assertStringContainsString(__('attendance.status_pending_verification'), $attendanceHtml);

        // Verification console (/attendance/verifications) ALSO surfaces this pending_verification record even when is_outside_geofence = false
        $verificationResp = $this->actingAs($fixture['adminUser'])
            ->get(route('attendance.verifications.index'))
            ->assertOk();
        $this->assertSame(1, $verificationResp->viewData('stats')['pending']);
        $verificationResp->assertSee('Eko Receptionist');
        $verificationResp->assertSee(__('roster.missing_clock_out_tooltip'));

        // Admin/Manager can approve it directly from verification console
        $this->actingAs($fixture['adminUser'])
            ->postJson(route('attendance.verifications.approve', $hangingAttendance))
            ->assertOk()
            ->assertJsonPath('success', true);

        $this->assertSame('on_time', $hangingAttendance->fresh()->status);
    }

    public function test_scenario_5_release_notes_and_readme_document_v1_3_0(): void
    {
        $changelog = File::get(base_path('CHANGELOG.md'));
        $readme = File::get(base_path('README.md'));

        $this->assertStringContainsString('## [v1.3.0] - 2026-12-06', $changelog);
        $this->assertStringContainsString('The 12-Hour Breaker', $changelog);
        $this->assertStringContainsString('v1.3.0', $readme);
    }

    public function test_scenario_6_phase_35_theme_polish_icon_standardization_and_focus_rings(): void
    {
        $auditedViews = [
            resource_path('views/layouts/partials/sidebar.blade.php'),
            resource_path('views/layouts/partials/mobile-drawer.blade.php'),
            resource_path('views/leave/index.blade.php'),
            resource_path('views/leave/print.blade.php'),
        ];

        $emojiRegex = '/[\x{1F300}-\x{1FAFF}\x{2600}-\x{27BF}\x{2300}-\x{23FF}\x{2B00}-\x{2BFF}]/u';
        $staticColorRegex = '/\b(?:bg|text|border|ring)-(?:blue|indigo|green)-\d+\b/';
        $externalIconRegex = '/fontawesome|font-awesome|bootstrap-icons|\bfa-[a-z0-9-]+|\bbi-[a-z0-9-]+/i';

        foreach ($auditedViews as $path) {
            $content = File::get($path);
            $this->assertSame(0, preg_match($emojiRegex, $content), "Raw Unicode emoji found in {$path}");
            $this->assertSame(0, preg_match($staticColorRegex, $content), "Static blue/indigo/green class found in {$path}");
            $this->assertSame(0, preg_match($externalIconRegex, $content), "External icon library found in {$path}");
        }

        $sidebar = File::get(resource_path('views/layouts/partials/sidebar.blade.php'));
        $drawer = File::get(resource_path('views/layouts/partials/mobile-drawer.blade.php'));
        $this->assertStringContainsString('bg-brand', $sidebar);
        $this->assertStringContainsString('hover:bg-brand/10 hover:text-brand', $sidebar);
        $this->assertStringContainsString('focus:ring-brand', $sidebar);
        $this->assertStringNotContainsString('h-4 w-4', $sidebar);
        $this->assertStringNotContainsString('-accent', $sidebar);
        $this->assertStringNotContainsString('-accent', $drawer);

        $textInput = File::get(resource_path('views/components/text-input.blade.php'));
        $searchableSelect = File::get(resource_path('views/components/ui/searchable-select.blade.php'));
        $cropperModal = File::get(resource_path('views/components/ui/image-cropper-modal.blade.php'));
        foreach ([$textInput, $searchableSelect, $cropperModal] as $componentContent) {
            $this->assertStringContainsString('focus:border-brand', $componentContent);
            $this->assertStringContainsString('focus:ring-brand', $componentContent);
            $this->assertStringNotContainsString('-accent', $componentContent);
        }
    }

    public function test_scenario_7_admin_edit_on_auto_closed_attendance_persists_status_and_is_not_reverted_by_breaker(): void
    {
        app()->setLocale('id');
        $fixture = $this->createFixture();

        $yesterdaySchedule = WorkSchedule::withoutGlobalScopes()->create([
            'company_id' => $fixture['company']->id,
            'employee_id' => $fixture['staffEmp']->id,
            'shift_id' => $fixture['morningShift']->id,
            'schedule_date' => '2026-12-05',
            'status' => 'published',
        ]);

        $autoClosed = Attendance::withoutGlobalScopes()->create([
            'company_id' => $fixture['company']->id,
            'employee_id' => $fixture['staffEmp']->id,
            'work_schedule_id' => $yesterdaySchedule->id,
            'clock_in_at' => Carbon::create(2026, 12, 5, 8, 2, 0, 'Asia/Jakarta'),
            'clock_out_at' => null,
            'status' => 'pending_verification',
            'notes' => __('attendance.system_note_forgot_clock_out'),
        ]);

        Carbon::setTestNow(Carbon::create(2026, 12, 6, 20, 33, 14, 'Asia/Jakarta'));

        // Simulate web form submission using datetime-local "T" + HH:MM format and empty clock_out_at
        $this->actingAs($fixture['adminUser'])
            ->from(route('attendance.index'))
            ->put(route('attendance.update', $autoClosed->uuid), [
                'clock_in_at' => '2026-12-05T08:02',
                'clock_out_at' => '',
                'status' => 'on_time',
                'notes' => 'Verifikasi selesai',
            ])
            ->assertRedirect(route('attendance.index'))
            ->assertSessionHas('success');

        $autoClosed->refresh();
        $this->assertSame('on_time', $autoClosed->status);
        $this->assertNull($autoClosed->clock_out_at);
        $this->assertSame($fixture['adminUser']->id, $autoClosed->verified_by);
        $this->assertNotNull($autoClosed->verified_at);
        $this->assertTrue($autoClosed->isAutoClosedMissingClockOut());

        // Visiting Attendance Log and Dashboard triggers resolveHangingAttendances(), which MUST NOT revert status
        $this->actingAs($fixture['staffUser'])->get(route('attendance.index'))->assertOk();
        $this->actingAs($fixture['staffUser'])->get(route('dashboard'))->assertOk();

        $autoClosed->refresh();
        $this->assertSame('on_time', $autoClosed->status);
        $this->assertSame(1, substr_count((string) $autoClosed->notes, Attendance::AUTO_CLOSED_NOTE_MARKER_ID));
    }

    public function test_scenario_8_verification_approve_on_auto_closed_attendance_persists_after_breaker_reruns(): void
    {
        app()->setLocale('id');
        $fixture = $this->createFixture();

        $yesterdaySchedule = WorkSchedule::withoutGlobalScopes()->create([
            'company_id' => $fixture['company']->id,
            'employee_id' => $fixture['staffEmp']->id,
            'shift_id' => $fixture['morningShift']->id,
            'schedule_date' => '2026-12-05',
            'status' => 'published',
        ]);

        $autoClosed = Attendance::withoutGlobalScopes()->create([
            'company_id' => $fixture['company']->id,
            'employee_id' => $fixture['staffEmp']->id,
            'work_schedule_id' => $yesterdaySchedule->id,
            'clock_in_at' => Carbon::create(2026, 12, 5, 8, 0, 0, 'Asia/Jakarta'),
            'clock_out_at' => null,
            'status' => 'pending_verification',
            'late_minutes' => 0,
            'notes' => __('attendance.system_note_forgot_clock_out'),
        ]);

        Carbon::setTestNow(Carbon::create(2026, 12, 6, 20, 33, 14, 'Asia/Jakarta'));

        $this->actingAs($fixture['adminUser'])
            ->postJson(route('attendance.verifications.approve', $autoClosed))
            ->assertOk()
            ->assertJsonPath('success', true);

        $this->actingAs($fixture['staffUser'])->get(route('dashboard'))->assertOk();
        $resolved = app(AttendanceGeofenceService::class)->resolveHangingAttendances(
            $fixture['staffEmp']->id,
            Carbon::now('Asia/Jakarta'),
            $fixture['company']->timezone
        );

        $this->assertSame(0, $resolved);
        $autoClosed->refresh();
        $this->assertSame('on_time', $autoClosed->status);
        $this->assertSame(1, substr_count((string) $autoClosed->notes, Attendance::AUTO_CLOSED_NOTE_MARKER_ID));
    }

    public function test_scenario_9_admin_edit_on_past_12h_hanging_attendance_before_auto_close_is_not_reverted(): void
    {
        app()->setLocale('id');
        $fixture = $this->createFixture();

        $yesterdaySchedule = WorkSchedule::withoutGlobalScopes()->create([
            'company_id' => $fixture['company']->id,
            'employee_id' => $fixture['staffEmp']->id,
            'shift_id' => $fixture['morningShift']->id,
            'schedule_date' => '2026-12-05',
            'status' => 'published',
        ]);

        // Past 12h cutoff (04:00 WIB on 2026-12-06), before auto-close marker has ever been written
        $hanging = Attendance::withoutGlobalScopes()->create([
            'company_id' => $fixture['company']->id,
            'employee_id' => $fixture['staffEmp']->id,
            'work_schedule_id' => $yesterdaySchedule->id,
            'clock_in_at' => Carbon::create(2026, 12, 5, 8, 0, 0, 'Asia/Jakarta'),
            'clock_out_at' => null,
            'status' => 'pending_verification',
            'notes' => 'Outside duty waiting HR review',
        ]);

        Carbon::setTestNow(Carbon::create(2026, 12, 6, 8, 30, 0, 'Asia/Jakarta'));

        $this->actingAs($fixture['adminUser'])
            ->putJson(route('attendance.update', $hanging->uuid), [
                'clock_in_at' => '2026-12-05 08:00:00',
                'clock_out_at' => null,
                'status' => 'on_time',
                'notes' => 'Disetujui tanpa clock-out',
            ])
            ->assertOk();

        $this->actingAs($fixture['staffUser'])->get(route('dashboard'))->assertOk();

        $hanging->refresh();
        $this->assertSame('on_time', $hanging->status);
        $this->assertNull($hanging->clock_out_at);
        $this->assertStringNotContainsString(Attendance::AUTO_CLOSED_NOTE_MARKER_ID, (string) $hanging->notes);
    }

    public function test_scenario_10_dashboard_hides_clock_out_button_for_same_day_auto_closed_shift(): void
    {
        app()->setLocale('id');
        $fixture = $this->createFixture();

        $earlyShift = Shift::withoutGlobalScopes()->create([
            'company_id' => $fixture['company']->id,
            'code' => 'ER',
            'name' => 'Early Split',
            'start_time' => '05:00:00',
            'end_time' => '07:00:00',
            'cross_day' => false,
            'grace_period_minutes' => 15,
            'is_active' => true,
            'is_auto_assignable' => false,
        ]);

        $todaySchedule = WorkSchedule::withoutGlobalScopes()->create([
            'company_id' => $fixture['company']->id,
            'employee_id' => $fixture['staffEmp']->id,
            'shift_id' => $earlyShift->id,
            'schedule_date' => '2026-12-06',
            'status' => 'published',
        ]);

        $todayAttendance = Attendance::withoutGlobalScopes()->create([
            'company_id' => $fixture['company']->id,
            'employee_id' => $fixture['staffEmp']->id,
            'work_schedule_id' => $todaySchedule->id,
            'clock_in_at' => Carbon::create(2026, 12, 6, 5, 5, 0, 'Asia/Jakarta'),
            'clock_out_at' => null,
            'status' => 'on_time',
        ]);

        // Freeze at 20:30 WIB (> 07:00 + 12h = 19:00 WIB) on the same day
        Carbon::setTestNow(Carbon::create(2026, 12, 6, 20, 30, 0, 'Asia/Jakarta'));

        $dashboardResp = $this->actingAs($fixture['staffUser'])
            ->get(route('dashboard'))
            ->assertOk();

        $this->assertTrue((bool) $dashboardResp->viewData('isTodayAttendanceClosedWithoutClockOut'));
        $dashboardResp->assertSee(__('attendance.system_note_forgot_clock_out'));
        $dashboardResp->assertDontSee(__('dashboard.clock_out_now'));
        $dashboardResp->assertDontSee('@click="startClockOut()"', false);

        // Even after Admin verifies/corrects status to on_time (clock_out_at still null), Clock-Out button remains hidden
        $this->actingAs($fixture['adminUser'])
            ->postJson(route('attendance.verifications.approve', $todayAttendance))
            ->assertOk();

        Carbon::setTestNow(Carbon::create(2026, 12, 6, 20, 45, 0, 'Asia/Jakarta'));

        $afterApproveResp = $this->actingAs($fixture['staffUser'])
            ->get(route('dashboard'))
            ->assertOk();

        $this->assertSame('on_time', $todayAttendance->fresh()->status);
        $this->assertTrue((bool) $afterApproveResp->viewData('isTodayAttendanceClosedWithoutClockOut'));
        $afterApproveResp->assertSee(__('attendance.system_note_forgot_clock_out'));
        $afterApproveResp->assertDontSee(__('dashboard.clock_out_now'));
        $afterApproveResp->assertDontSee('@click="startClockOut()"', false);
    }

    public function test_scenario_11_same_day_outside_duty_approved_early_before_cutoff_keeps_clock_out_button(): void
    {
        app()->setLocale('id');
        $fixture = $this->createFixture();

        $todaySchedule = WorkSchedule::withoutGlobalScopes()->create([
            'company_id' => $fixture['company']->id,
            'employee_id' => $fixture['staffEmp']->id,
            'shift_id' => $fixture['morningShift']->id,
            'schedule_date' => '2026-12-06',
            'status' => 'published',
        ]);

        // Approved early at 10:00 WIB (well before 16:00 + 12h = 2026-12-07 04:00 WIB cutoff)
        $outsideAttendance = Attendance::withoutGlobalScopes()->create([
            'company_id' => $fixture['company']->id,
            'employee_id' => $fixture['staffEmp']->id,
            'work_schedule_id' => $todaySchedule->id,
            'clock_in_at' => Carbon::create(2026, 12, 6, 8, 10, 0, 'Asia/Jakarta'),
            'clock_out_at' => null,
            'status' => 'on_time',
            'is_outside_geofence' => true,
            'verified_by' => $fixture['adminUser']->id,
            'verified_at' => Carbon::create(2026, 12, 6, 10, 0, 0, 'Asia/Jakarta'),
        ]);

        Carbon::setTestNow(Carbon::create(2026, 12, 6, 11, 0, 0, 'Asia/Jakarta'));

        $dashboardResp = $this->actingAs($fixture['staffUser'])
            ->get(route('dashboard'))
            ->assertOk();

        $this->assertSame($outsideAttendance->id, $dashboardResp->viewData('todayAttendance')?->id);
        $this->assertFalse((bool) $dashboardResp->viewData('isTodayAttendanceClosedWithoutClockOut'));
        $dashboardResp->assertSee(__('dashboard.clock_out_now'));
        $dashboardResp->assertDontSee(__('attendance.system_note_forgot_clock_out'));
    }

    public function test_scenario_12_same_day_split_shift_reopens_clock_in_after_missing_clock_out_and_normal_clock_out(): void
    {
        Storage::fake('local');
        app()->setLocale('id');
        $fixture = $this->createFixture();

        $shift1 = Shift::withoutGlobalScopes()->create([
            'company_id' => $fixture['company']->id,
            'code' => 'SP1',
            'name' => 'Split Session 1',
            'start_time' => '05:00:00',
            'end_time' => '07:00:00',
            'cross_day' => false,
            'grace_period_minutes' => 15,
            'is_active' => true,
            'is_auto_assignable' => false,
        ]);

        $shift2 = Shift::withoutGlobalScopes()->create([
            'company_id' => $fixture['company']->id,
            'code' => 'SP2',
            'name' => 'Split Session 2',
            'start_time' => '20:00:00',
            'end_time' => '23:00:00',
            'cross_day' => false,
            'grace_period_minutes' => 15,
            'is_active' => true,
            'is_auto_assignable' => false,
        ]);

        // Case A: Missing clock-out (12-hour auto-closed) on Session 1 -> Session 2 Clock-In reopens
        $ws1 = WorkSchedule::withoutGlobalScopes()->create([
            'company_id' => $fixture['company']->id,
            'employee_id' => $fixture['staffEmp']->id,
            'shift_id' => $shift1->id,
            'schedule_date' => '2026-12-06',
            'status' => 'published',
        ]);
        $ws2 = WorkSchedule::withoutGlobalScopes()->create([
            'company_id' => $fixture['company']->id,
            'employee_id' => $fixture['staffEmp']->id,
            'shift_id' => $shift2->id,
            'schedule_date' => '2026-12-06',
            'status' => 'published',
        ]);

        Attendance::withoutGlobalScopes()->create([
            'company_id' => $fixture['company']->id,
            'employee_id' => $fixture['staffEmp']->id,
            'work_schedule_id' => $ws1->id,
            'clock_in_at' => Carbon::create(2026, 12, 6, 5, 5, 0, 'Asia/Jakarta'),
            'clock_out_at' => null,
            'status' => 'on_time',
        ]);

        // 20:00 WIB > 07:00 + 12h (19:00) cutoff -> auto-closes Session 1 and opens Session 2
        Carbon::setTestNow(Carbon::create(2026, 12, 6, 20, 0, 0, 'Asia/Jakarta'));

        $dashA = $this->actingAs($fixture['staffUser'])
            ->get(route('dashboard'))
            ->assertOk();

        $this->assertNull($dashA->viewData('todayAttendance'));
        $this->assertSame($ws2->id, $dashA->viewData('todaySchedule')?->id);
        $this->assertTrue((bool) ($dashA->viewData('todaySessionsState')['is_waiting_next_session'] ?? false));
        $dashA->assertSee(__('dashboard.clock_in_now'));
        $dashA->assertSee('hasCompletedToday: false', false);

        $this->actingAs($fixture['staffUser'])
            ->postJson(route('attendance.clockIn'), [
                'latitude' => -7.9048250,
                'longitude' => 110.0572110,
                'photo' => UploadedFile::fake()->image('split2_after_missed.jpg', 640, 480),
            ])
            ->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('data.work_schedule_id', $ws2->id);

        // Case B: Normal clock-out on Session 1 -> Session 2 Clock-In reopens
        $staffUser2 = User::create([
            'company_id' => $fixture['company']->id,
            'name' => 'Rina Waitress',
            'username' => 'rina_p3_split',
            'email' => 'rina.split@oatcake.test',
            'password' => Hash::make('Password123!'),
            'role' => 'user',
            'is_active' => true,
        ]);
        $staffEmp2 = Employee::withoutGlobalScopes()->create([
            'company_id' => $fixture['company']->id,
            'user_id' => $staffUser2->id,
            'department_id' => $fixture['department']->id,
            'position' => 'Waitress',
            'join_date' => '2024-01-01',
            'status' => 'active',
        ]);
        $ws2A = WorkSchedule::withoutGlobalScopes()->create([
            'company_id' => $fixture['company']->id,
            'employee_id' => $staffEmp2->id,
            'shift_id' => $shift1->id,
            'schedule_date' => '2026-12-06',
            'status' => 'published',
        ]);
        $ws2B = WorkSchedule::withoutGlobalScopes()->create([
            'company_id' => $fixture['company']->id,
            'employee_id' => $staffEmp2->id,
            'shift_id' => $shift2->id,
            'schedule_date' => '2026-12-06',
            'status' => 'published',
        ]);
        Attendance::withoutGlobalScopes()->create([
            'company_id' => $fixture['company']->id,
            'employee_id' => $staffEmp2->id,
            'work_schedule_id' => $ws2A->id,
            'clock_in_at' => Carbon::create(2026, 12, 6, 5, 0, 0, 'Asia/Jakarta'),
            'clock_out_at' => Carbon::create(2026, 12, 6, 7, 5, 0, 'Asia/Jakarta'),
            'status' => 'on_time',
        ]);

        $dashB = $this->actingAs($staffUser2)
            ->get(route('dashboard'))
            ->assertOk();

        $this->assertNull($dashB->viewData('todayAttendance'));
        $this->assertSame($ws2B->id, $dashB->viewData('todaySchedule')?->id);
        $this->assertTrue((bool) ($dashB->viewData('todaySessionsState')['is_waiting_next_session'] ?? false));
        $dashB->assertSee(__('dashboard.clock_in_now'));
        $dashB->assertSee('hasCompletedToday: false', false);

        $this->actingAs($staffUser2)
            ->postJson(route('attendance.clockIn'), [
                'latitude' => -7.9048250,
                'longitude' => 110.0572110,
                'photo' => UploadedFile::fake()->image('split2_after_clockout.jpg', 640, 480),
            ])
            ->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('data.work_schedule_id', $ws2B->id);
    }

    public function test_scenario_13_next_day_schedule_reopens_clock_in_after_normal_clock_out_and_approved_missing_clock_out(): void
    {
        Storage::fake('local');
        app()->setLocale('id');
        $fixture = $this->createFixture();

        // Case A: Normal clock-out on D (2026-12-05) -> D+1 (2026-12-06) Clock-In opens
        $wsDay1 = WorkSchedule::withoutGlobalScopes()->create([
            'company_id' => $fixture['company']->id,
            'employee_id' => $fixture['staffEmp']->id,
            'shift_id' => $fixture['morningShift']->id,
            'schedule_date' => '2026-12-05',
            'status' => 'published',
        ]);
        $wsDay2 = WorkSchedule::withoutGlobalScopes()->create([
            'company_id' => $fixture['company']->id,
            'employee_id' => $fixture['staffEmp']->id,
            'shift_id' => $fixture['morningShift']->id,
            'schedule_date' => '2026-12-06',
            'status' => 'published',
        ]);

        Attendance::withoutGlobalScopes()->create([
            'company_id' => $fixture['company']->id,
            'employee_id' => $fixture['staffEmp']->id,
            'work_schedule_id' => $wsDay1->id,
            'clock_in_at' => Carbon::create(2026, 12, 5, 8, 0, 0, 'Asia/Jakarta'),
            'clock_out_at' => Carbon::create(2026, 12, 5, 16, 5, 0, 'Asia/Jakarta'),
            'status' => 'on_time',
        ]);

        Carbon::setTestNow(Carbon::create(2026, 12, 6, 7, 55, 0, 'Asia/Jakarta'));

        $dashA = $this->actingAs($fixture['staffUser'])
            ->get(route('dashboard'))
            ->assertOk();

        $this->assertNull($dashA->viewData('todayAttendance'));
        $this->assertSame($wsDay2->id, $dashA->viewData('todaySchedule')?->id);
        $dashA->assertSee(__('dashboard.clock_in_now'));
        $dashA->assertSee('hasCompletedToday: false', false);

        $this->actingAs($fixture['staffUser'])
            ->postJson(route('attendance.clockIn'), [
                'latitude' => -7.9048250,
                'longitude' => 110.0572110,
                'photo' => UploadedFile::fake()->image('day2_after_normal_out.jpg', 640, 480),
            ])
            ->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('data.work_schedule_id', $wsDay2->id);

        // Case B: Missing clock-out on D, auto-closed & approved by Admin (clock_out_at remains null) -> D+1 Clock-In opens
        $staffUser2 = User::create([
            'company_id' => $fixture['company']->id,
            'name' => 'Doni Bellboy',
            'username' => 'doni_p3_next',
            'email' => 'doni.next@oatcake.test',
            'password' => Hash::make('Password123!'),
            'role' => 'user',
            'is_active' => true,
        ]);
        $staffEmp2 = Employee::withoutGlobalScopes()->create([
            'company_id' => $fixture['company']->id,
            'user_id' => $staffUser2->id,
            'department_id' => $fixture['department']->id,
            'position' => 'Bellboy',
            'join_date' => '2024-01-01',
            'status' => 'active',
        ]);
        $doniDay1 = WorkSchedule::withoutGlobalScopes()->create([
            'company_id' => $fixture['company']->id,
            'employee_id' => $staffEmp2->id,
            'shift_id' => $fixture['morningShift']->id,
            'schedule_date' => '2026-12-05',
            'status' => 'published',
        ]);
        $doniDay2 = WorkSchedule::withoutGlobalScopes()->create([
            'company_id' => $fixture['company']->id,
            'employee_id' => $staffEmp2->id,
            'shift_id' => $fixture['morningShift']->id,
            'schedule_date' => '2026-12-06',
            'status' => 'published',
        ]);
        Attendance::withoutGlobalScopes()->create([
            'company_id' => $fixture['company']->id,
            'employee_id' => $staffEmp2->id,
            'work_schedule_id' => $doniDay1->id,
            'clock_in_at' => Carbon::create(2026, 12, 5, 8, 0, 0, 'Asia/Jakarta'),
            'clock_out_at' => null,
            'status' => 'on_time',
            'verified_by' => $fixture['adminUser']->id,
            'verified_at' => Carbon::create(2026, 12, 6, 7, 0, 0, 'Asia/Jakarta'),
            'notes' => __('attendance.system_note_forgot_clock_out'),
        ]);

        $dashB = $this->actingAs($staffUser2)
            ->get(route('dashboard'))
            ->assertOk();

        $this->assertNull($dashB->viewData('todayAttendance'));
        $this->assertSame($doniDay2->id, $dashB->viewData('todaySchedule')?->id);
        $dashB->assertSee(__('dashboard.clock_in_now'));
        $dashB->assertSee('hasCompletedToday: false', false);

        $this->actingAs($staffUser2)
            ->postJson(route('attendance.clockIn'), [
                'latitude' => -7.9048250,
                'longitude' => 110.0572110,
                'photo' => UploadedFile::fake()->image('day2_after_missed_approved.jpg', 640, 480),
            ])
            ->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('data.work_schedule_id', $doniDay2->id);
    }

    public function test_scenario_14_cross_midnight_night_shift_auto_closed_reopens_tonight_shift_clock_in(): void
    {
        Storage::fake('local');
        app()->setLocale('id');
        $fixture = $this->createFixture();

        $nightYesterday = WorkSchedule::withoutGlobalScopes()->create([
            'company_id' => $fixture['company']->id,
            'employee_id' => $fixture['staffEmp']->id,
            'shift_id' => $fixture['nightShift']->id,
            'schedule_date' => '2026-12-05',
            'status' => 'published',
        ]);
        $nightToday = WorkSchedule::withoutGlobalScopes()->create([
            'company_id' => $fixture['company']->id,
            'employee_id' => $fixture['staffEmp']->id,
            'shift_id' => $fixture['nightShift']->id,
            'schedule_date' => '2026-12-06',
            'status' => 'published',
        ]);

        // Forgot to clock out from 2026-12-05 Night Shift (23:00 -> 07:00 + 12h = 19:00 cutoff)
        $yesterdayAttendance = Attendance::withoutGlobalScopes()->create([
            'company_id' => $fixture['company']->id,
            'employee_id' => $fixture['staffEmp']->id,
            'work_schedule_id' => $nightYesterday->id,
            'clock_in_at' => Carbon::create(2026, 12, 5, 23, 0, 0, 'Asia/Jakarta'),
            'clock_out_at' => null,
            'status' => 'on_time',
        ]);

        // Tonight 22:50 WIB (> 19:00 cutoff): auto-closes yesterday's night shift and opens tonight's Clock-In
        Carbon::setTestNow(Carbon::create(2026, 12, 6, 22, 50, 0, 'Asia/Jakarta'));

        $dashboardResp = $this->actingAs($fixture['staffUser'])
            ->get(route('dashboard'))
            ->assertOk();

        $yesterdayAttendance->refresh();
        $this->assertSame('pending_verification', $yesterdayAttendance->status);
        $this->assertTrue($yesterdayAttendance->isAutoClosedMissingClockOut());

        $this->assertNull($dashboardResp->viewData('todayAttendance'));
        $this->assertSame($nightToday->id, $dashboardResp->viewData('todaySchedule')?->id);
        $dashboardResp->assertSee(__('dashboard.clock_in_now'));
        $dashboardResp->assertSee('hasCompletedToday: false', false);

        $this->actingAs($fixture['staffUser'])
            ->postJson(route('attendance.clockIn'), [
                'latitude' => -7.9048250,
                'longitude' => 110.0572110,
                'photo' => UploadedFile::fake()->image('tonight_night_in.jpg', 640, 480),
            ])
            ->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('data.work_schedule_id', $nightToday->id);
    }
}
