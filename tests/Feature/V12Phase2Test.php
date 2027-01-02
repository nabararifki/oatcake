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
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class V12Phase2Test extends TestCase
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
     *     staffUser: User,
     *     staffEmp: Employee,
     *     shiftMo: Shift
     * }
     */
    protected function createFixture(): array
    {
        $company = Company::create([
            'code' => 'NOVOTEL-YIA',
            'name' => 'Novotel Yogyakarta International Airport',
            'latitude' => -7.9048250,
            'longitude' => 110.0572110,
            'geofence_radius' => 100,
            'geofence_radius_meters' => 100,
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

        $staffUser = User::create([
            'company_id' => $company->id,
            'name' => 'Dina Front Office',
            'username' => 'dina_fo',
            'email' => 'dina.fo@oatcake.test',
            'password' => Hash::make('Password123!'),
            'role' => 'user',
            'is_active' => true,
        ]);

        $staffEmp = Employee::withoutGlobalScopes()->create([
            'company_id' => $company->id,
            'user_id' => $staffUser->id,
            'department_id' => $department->id,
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
        ]);

        return compact('company', 'department', 'staffUser', 'staffEmp', 'shiftMo');
    }

    public function test_module_1_dashboard_locks_front_camera_removes_flip_and_renders_clean_overlay(): void
    {
        $fixture = $this->createFixture();

        $html = $this->actingAs($fixture['staffUser'])
            ->get(route('dashboard'))
            ->assertOk()
            ->getContent();

        // Simplified resilient front-camera WebRTC flow (no enumerateDevices, no resolution lock) & no flipCamera
        $this->assertStringContainsString('video: { facingMode: "user" }, audio: false', $html);
        $this->assertStringContainsString('video: true, audio: false', $html);
        $this->assertStringNotContainsString('enumerateDevices', $html);
        $this->assertStringNotContainsString('width: { ideal: 1280 }', $html);
        $this->assertStringNotContainsString('flipCamera()', $html);
        $this->assertStringNotContainsString(__('attendance.btn_flip_camera'), $html);

        // iOS Safari reliability attributes & seamless camera container (no face guide overlay)
        $this->assertStringContainsString('autoplay', $html);
        $this->assertStringContainsString('playsinline', $html);
        $this->assertStringContainsString('muted', $html);
        $this->assertStringContainsString('relative mx-auto max-w-xs overflow-hidden rounded-xl border border-line bg-black aspect-[3/4]', $html);
        $this->assertStringNotContainsString('absolute inset-0 z-10 flex flex-col items-center justify-center pointer-events-none', $html);
        $this->assertStringNotContainsString('border-2 border-white/70 border-dashed shadow-[0_0_0_999px_rgba(0,0,0,0.5)]', $html);
        $this->assertStringNotContainsString('Posisikan wajah Anda di dalam bingkai', $html);

        // Camera preview visibility & deterministic video DOM bindings across dialog Alpine scope
        $this->assertStringContainsString('x-show="Boolean(selfieInPreviewUrl)"', $html);
        $this->assertStringContainsString('x-show="Boolean(selfieOutPreviewUrl)"', $html);
        $this->assertStringContainsString('x-show="Boolean(selfiePreviewUrl)"', $html);
        $this->assertStringContainsString('x-show="!selfieInPreviewUrl"', $html);
        $this->assertStringContainsString('x-show="!selfieOutPreviewUrl"', $html);
        $this->assertStringContainsString('x-show="!selfiePreviewUrl"', $html);
        $this->assertStringContainsString('id="clock-in-video"', $html);
        $this->assertStringContainsString('id="clock-out-video"', $html);
        $this->assertStringContainsString('id="outside-video"', $html);
        $this->assertStringContainsString("document.getElementById('clock-in-video')", $html);

        // Strict GPS gating in v1.4.0: Clock-out GPS bypass modal removed; controls lock until GPS is verified
        $this->assertStringNotContainsString('clock-out-gps-warning-modal', $html);
        $this->assertStringNotContainsString("submitSelfieAttendance('clock-out', true)", $html);
        $this->assertStringContainsString(':disabled="isClockInLocked"', $html);
        $this->assertStringContainsString('get isClockOutLocked()', $html);
        $this->assertStringContainsString('retryGps()', $html);
    }

    public function test_module_2_clock_out_inside_radius_preserves_normal_status_without_system_warning(): void
    {
        Storage::fake('local');
        $fixture = $this->createFixture();

        WorkSchedule::withoutGlobalScopes()->create([
            'company_id' => $fixture['company']->id,
            'employee_id' => $fixture['staffEmp']->id,
            'shift_id' => $fixture['shiftMo']->id,
            'schedule_date' => '2026-11-29',
            'status' => 'published',
        ]);

        Carbon::setTestNow(Carbon::create(2026, 11, 29, 7, 0, 0, 'Asia/Jakarta'));
        $this->actingAs($fixture['staffUser'])
            ->postJson(route('attendance.clockIn'), [
                'latitude' => -7.9043753, // ~50m
                'longitude' => 110.0572110,
                'photo' => UploadedFile::fake()->image('in.jpg'),
            ])
            ->assertOk();

        Carbon::setTestNow(Carbon::create(2026, 11, 29, 15, 0, 0, 'Asia/Jakarta'));
        $resp = $this->actingAs($fixture['staffUser'])
            ->postJson(route('attendance.clockOut'), [
                'latitude' => -7.9045552, // ~30m (inside 100m radius)
                'longitude' => 110.0572110,
                'photo' => UploadedFile::fake()->image('out.jpg'),
            ]);

        $resp->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('is_outside', false)
            ->assertJsonPath('data.status', 'on_time')
            ->assertJsonPath('data.is_outside_geofence', false);

        $attendance = Attendance::withoutGlobalScopes()
            ->where('employee_id', $fixture['staffEmp']->id)
            ->firstOrFail();

        $this->assertSame('on_time', $attendance->status);
        $this->assertFalse($attendance->is_outside_geofence);
        $this->assertNotNull($attendance->clock_out_at);
        $this->assertSame(30, $attendance->clock_out_distance_meters);
        $this->assertNull($attendance->notes);
    }

    public function test_module_2_clock_out_outside_radius_triggers_pending_verification_and_appends_system_note(): void
    {
        Storage::fake('local');
        $fixture = $this->createFixture();

        WorkSchedule::withoutGlobalScopes()->create([
            'company_id' => $fixture['company']->id,
            'employee_id' => $fixture['staffEmp']->id,
            'shift_id' => $fixture['shiftMo']->id,
            'schedule_date' => '2026-11-29',
            'status' => 'published',
        ]);

        Carbon::setTestNow(Carbon::create(2026, 11, 29, 7, 0, 0, 'Asia/Jakarta'));
        $this->actingAs($fixture['staffUser'])
            ->postJson(route('attendance.clockIn'), [
                'latitude' => -7.9043753, // ~50m inside
                'longitude' => 110.0572110,
                'photo' => UploadedFile::fake()->image('in.jpg'),
            ])
            ->assertOk();

        // Regular Clock-out ~350m outside hotel radius (> 100m) is strictly rejected (HTTP 422)
        Carbon::setTestNow(Carbon::create(2026, 11, 29, 15, 5, 0, 'Asia/Jakarta'));
        $rejectResp = $this->actingAs($fixture['staffUser'])
            ->postJson(route('attendance.clockOut'), [
                'latitude' => -7.9016774,
                'longitude' => 110.0572110,
                'photo' => UploadedFile::fake()->image('out_outside.jpg'),
                'notes' => 'Pulang dari lokasi tugas',
            ]);

        $rejectResp->assertStatus(422)
            ->assertJsonPath('success', false)
            ->assertJsonPath('is_outside', true)
            ->assertJsonPath('distance', 350);

        $unchanged = Attendance::withoutGlobalScopes()
            ->where('employee_id', $fixture['staffEmp']->id)
            ->firstOrFail();
        $this->assertNull($unchanged->clock_out_at);
        $this->assertSame('on_time', $unchanged->status);

        // Secondary Outside Area Clock-Out route succeeds with mandatory reason and appends system note
        $resp = $this->actingAs($fixture['staffUser'])
            ->postJson(route('attendance.clock-out-outside'), [
                'latitude' => -7.9016774,
                'longitude' => 110.0572110,
                'photo' => UploadedFile::fake()->image('out_outside.jpg'),
                'outside_reason' => 'Pulang dari lokasi tugas',
            ]);

        $resp->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('is_outside', true)
            ->assertJsonPath('distance', 350)
            ->assertJsonPath('data.status', 'pending_verification')
            ->assertJsonPath('data.is_outside_geofence', true);

        $attendance = Attendance::withoutGlobalScopes()
            ->where('employee_id', $fixture['staffEmp']->id)
            ->firstOrFail();

        $this->assertNotNull($attendance->clock_out_at);
        $this->assertSame('pending_verification', $attendance->status);
        $this->assertTrue($attendance->is_outside_geofence);
        $this->assertSame(350, $attendance->clock_out_distance_meters);
        $this->assertStringContainsString('[Clock-Out Luar Area] Pulang dari lokasi tugas', (string) $attendance->notes);
        $this->assertStringContainsString('[SISTEM] Clock-Out di luar radius hotel (Jarak: 350 meter).', (string) $attendance->notes);
    }

    public function test_module_2_clock_out_without_gps_coordinates_is_rejected_with_validation_error(): void
    {
        Storage::fake('local');
        $fixture = $this->createFixture();

        WorkSchedule::withoutGlobalScopes()->create([
            'company_id' => $fixture['company']->id,
            'employee_id' => $fixture['staffEmp']->id,
            'shift_id' => $fixture['shiftMo']->id,
            'schedule_date' => '2026-11-29',
            'status' => 'published',
        ]);

        Carbon::setTestNow(Carbon::create(2026, 11, 29, 7, 0, 0, 'Asia/Jakarta'));
        $this->actingAs($fixture['staffUser'])
            ->postJson(route('attendance.clockIn'), [
                'latitude' => -7.9043753,
                'longitude' => 110.0572110,
                'photo' => UploadedFile::fake()->image('in.jpg'),
            ])
            ->assertOk();

        // Anti-bypass: Clock-Out with null coordinates (even with gps_denied flag) must fail with HTTP 422
        Carbon::setTestNow(Carbon::create(2026, 11, 29, 15, 0, 0, 'Asia/Jakarta'));
        $resp = $this->actingAs($fixture['staffUser'])
            ->postJson(route('attendance.clockOut'), [
                'latitude' => null,
                'longitude' => null,
                'gps_denied' => true,
                'photo' => UploadedFile::fake()->image('out_nogps.jpg'),
            ]);

        $resp->assertStatus(422)
            ->assertJsonValidationErrors(['latitude', 'longitude']);

        $attendance = Attendance::withoutGlobalScopes()
            ->where('employee_id', $fixture['staffEmp']->id)
            ->firstOrFail();

        $this->assertNull($attendance->clock_out_at);
        $this->assertSame('on_time', $attendance->status);
    }
}
