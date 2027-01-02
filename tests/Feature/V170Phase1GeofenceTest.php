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
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class V170Phase1GeofenceTest extends TestCase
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
     *     shift: Shift,
     *     staffUser: User,
     *     staffEmp: Employee
     * }
     */
    protected function createFixture(int $radiusMeters = 30): array
    {
        Storage::fake('local');

        $company = Company::create([
            'code' => 'OAT-V170-P1',
            'name' => 'Oatcake Geofence Hardening Hotel',
            'latitude' => -7.9048250,
            'longitude' => 110.0572110,
            'geofence_radius' => $radiusMeters,
            'geofence_radius_meters' => $radiusMeters,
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

        $shift = Shift::withoutGlobalScopes()->create([
            'company_id' => $company->id,
            'code' => 'MO',
            'name' => 'Morning Shift',
            'start_time' => '07:00:00',
            'end_time' => '15:00:00',
            'cross_day' => false,
            'grace_period_minutes' => 15,
            'color_badge' => '#3B82F6',
            'is_active' => true,
            'is_auto_assignable' => true,
        ]);

        $staffUser = User::create([
            'company_id' => $company->id,
            'name' => 'Andi Geofence',
            'username' => 'andi_v170_p1',
            'email' => 'andi.v170@oatcake.test',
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

        WorkSchedule::withoutGlobalScopes()->create([
            'company_id' => $company->id,
            'employee_id' => $staffEmp->id,
            'shift_id' => $shift->id,
            'schedule_date' => '2026-12-31',
            'status' => 'published',
        ]);

        return compact('company', 'department', 'shift', 'staffUser', 'staffEmp');
    }

    /**
     * 1. Paritas Haversine Clock-In & Clock-Out terhadap titik pusat perusahaan.
     */
    public function test_haversine_parity_between_clock_in_and_clock_out_against_company_center(): void
    {
        $fixture = $this->createFixture(30);
        $service = app(AttendanceGeofenceService::class);

        // ~5m north of (-7.9048250, 110.0572110)
        $lat5m = -7.9047800;
        $lon = 110.0572110;
        $eval5m = $service->validateGeofence($fixture['company'], $lat5m, $lon, 8.0);

        $this->assertTrue($eval5m['is_inside']);
        $this->assertSame(5, $eval5m['distance_meters']);
        $this->assertSame(8, $eval5m['accuracy_buffer_meters']);
        $this->assertSame(0, $eval5m['effective_distance_meters']);
        $this->assertSame(8, $eval5m['gps_accuracy_meters']);

        // Clock-In at ~5m
        Carbon::setTestNow(Carbon::create(2026, 12, 31, 7, 0, 0, 'Asia/Jakarta'));
        $clockInResp = $this->actingAs($fixture['staffUser'])->postJson(route('attendance.clockIn'), [
            'latitude' => $lat5m,
            'longitude' => $lon,
            'gps_accuracy' => 8,
            'photo' => UploadedFile::fake()->image('in_5m.jpg'),
        ]);

        $clockInResp->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('distance', 5)
            ->assertJsonPath('effective_distance', 0)
            ->assertJsonPath('accuracy_buffer', 8)
            ->assertJsonPath('gps_accuracy', 8)
            ->assertJsonPath('is_outside', false);

        // Clock-Out at ~5m produces identical distance
        Carbon::setTestNow(Carbon::create(2026, 12, 31, 15, 0, 0, 'Asia/Jakarta'));
        $clockOutResp = $this->actingAs($fixture['staffUser'])->postJson(route('attendance.clockOut'), [
            'latitude' => $lat5m,
            'longitude' => $lon,
            'gps_accuracy' => 8,
            'photo' => UploadedFile::fake()->image('out_5m.jpg'),
        ]);

        $clockOutResp->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('distance', 5)
            ->assertJsonPath('effective_distance', 0)
            ->assertJsonPath('accuracy_buffer', 8)
            ->assertJsonPath('gps_accuracy', 8)
            ->assertJsonPath('is_outside', false);

        // Verify parity for ~45m coordinate as well
        $lat45m = -7.9044203;
        $eval45m = $service->validateGeofence($fixture['company'], $lat45m, $lon);
        $this->assertSame(45, $eval45m['distance_meters']);
        $this->assertFalse($eval45m['is_inside']);
    }

    /**
     * 2. Kasus Indoor GPS Drift: jarak mentah 45m pada radius 30m dengan akurasi ±35m.
     * Buffer terbatas min(35, 30) = 30m -> effective_distance = 15m <= 30m.
     * Baik Clock-In maupun Clock-Out TIDAK ditandai di luar radius.
     */
    public function test_indoor_gps_drift_45m_with_35m_accuracy_is_accepted_inside_30m_radius_for_clock_in_and_out(): void
    {
        app()->setLocale('id');
        $fixture = $this->createFixture(30);

        $lat45m = -7.9044203;
        $lon = 110.0572110;

        Carbon::setTestNow(Carbon::create(2026, 12, 31, 7, 0, 0, 'Asia/Jakarta'));
        $clockInResp = $this->actingAs($fixture['staffUser'])->postJson(route('attendance.clockIn'), [
            'latitude' => $lat45m,
            'longitude' => $lon,
            'gps_accuracy' => 35,
            'photo' => UploadedFile::fake()->image('in_drift.jpg'),
        ]);

        $clockInResp->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('distance', 45)
            ->assertJsonPath('accuracy_buffer', 30)
            ->assertJsonPath('effective_distance', 15)
            ->assertJsonPath('gps_accuracy', 35)
            ->assertJsonPath('is_outside', false)
            ->assertJsonPath('data.status', 'on_time');

        Carbon::setTestNow(Carbon::create(2026, 12, 31, 15, 0, 0, 'Asia/Jakarta'));
        $clockOutResp = $this->actingAs($fixture['staffUser'])->postJson(route('attendance.clockOut'), [
            'latitude' => $lat45m,
            'longitude' => $lon,
            'gps_accuracy' => 35,
            'photo' => UploadedFile::fake()->image('out_drift.jpg'),
        ]);

        $clockOutResp->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('distance', 45)
            ->assertJsonPath('accuracy_buffer', 30)
            ->assertJsonPath('effective_distance', 15)
            ->assertJsonPath('gps_accuracy', 35)
            ->assertJsonPath('is_outside', false)
            ->assertJsonPath('data.status', 'on_time')
            ->assertJsonPath('data.is_outside_geofence', false);

        $attendance = Attendance::withoutGlobalScopes()
            ->where('employee_id', $fixture['staffEmp']->id)
            ->firstOrFail();

        $this->assertSame('on_time', $attendance->status);
        $this->assertFalse($attendance->is_outside_geofence);
        $this->assertSame(45, $attendance->clock_in_distance_meters);
        $this->assertSame(45, $attendance->clock_out_distance_meters);
        $this->assertNull($attendance->notes);
    }

    /**
     * 3. Proteksi Anti-Spoofing:
     *    - Jarak mentah 120m dengan akurasi 50m -> effective 90m > 30m (tetap ditandai + catatan akurasi ID & EN).
     *    - Jarak mentah 45m dengan akurasi 500m (> 100m threshold) -> buffer 0 (tetap ditandai).
     *    - Nilai gps_accuracy tidak valid ditolak HTTP 422.
     */
    public function test_anti_spoofing_limits_accuracy_buffer_and_logs_accuracy_diagnostics_in_id_and_en(): void
    {
        $fixture = $this->createFixture(30);
        $lat45m = -7.9044203;
        $lat120m = -7.9037458;
        $lon = 110.0572110;

        // Invalid gps_accuracy rejected by validation
        Carbon::setTestNow(Carbon::create(2026, 12, 31, 7, 0, 0, 'Asia/Jakarta'));
        $this->actingAs($fixture['staffUser'])->postJson(route('attendance.clockIn'), [
            'latitude' => $lat45m,
            'longitude' => $lon,
            'gps_accuracy' => -1,
            'photo' => UploadedFile::fake()->image('bad_neg.jpg'),
        ])->assertStatus(422)->assertJsonValidationErrors(['gps_accuracy']);

        $this->actingAs($fixture['staffUser'])->postJson(route('attendance.clockIn'), [
            'latitude' => $lat45m,
            'longitude' => $lon,
            'gps_accuracy' => 60000,
            'photo' => UploadedFile::fake()->image('bad_high.jpg'),
        ])->assertStatus(422)->assertJsonValidationErrors(['gps_accuracy']);

        // Case A: 120m raw with gps_accuracy = 50 -> buffer 30 -> effective 90m > 30m
        app()->setLocale('id');
        $in120 = $this->actingAs($fixture['staffUser'])->postJson(route('attendance.clockIn'), [
            'latitude' => $lat120m,
            'longitude' => $lon,
            'gps_accuracy' => 50,
            'photo' => UploadedFile::fake()->image('in_120m.jpg'),
        ]);

        $in120->assertStatus(422)
            ->assertJsonPath('distance', 120)
            ->assertJsonPath('accuracy_buffer', 30)
            ->assertJsonPath('effective_distance', 90)
            ->assertJsonPath('gps_accuracy', 50)
            ->assertJsonPath('is_outside', true);
        $this->assertStringContainsString('120', (string) $in120->json('message'));
        $this->assertStringContainsString('±50', (string) $in120->json('message'));

        // Case B: 45m raw with gps_accuracy = 500 (> 100m ceiling) -> buffer 0 -> rejected
        $inSpoof = $this->actingAs($fixture['staffUser'])->postJson(route('attendance.clockIn'), [
            'latitude' => $lat45m,
            'longitude' => $lon,
            'gps_accuracy' => 500,
            'photo' => UploadedFile::fake()->image('in_spoof.jpg'),
        ]);

        $inSpoof->assertStatus(422)
            ->assertJsonPath('distance', 45)
            ->assertJsonPath('accuracy_buffer', 0)
            ->assertJsonPath('effective_distance', 45)
            ->assertJsonPath('gps_accuracy', 500)
            ->assertJsonPath('is_outside', true);

        // Create valid clock-in, then test Clock-Out 120m / ±50m (ID)
        $this->actingAs($fixture['staffUser'])->postJson(route('attendance.clockIn'), [
            'latitude' => -7.9047800,
            'longitude' => $lon,
            'gps_accuracy' => 5,
            'photo' => UploadedFile::fake()->image('in_ok.jpg'),
        ])->assertOk();

        Carbon::setTestNow(Carbon::create(2026, 12, 31, 15, 0, 0, 'Asia/Jakarta'));
        $regularOut120Reject = $this->actingAs($fixture['staffUser'])->postJson(route('attendance.clockOut'), [
            'latitude' => $lat120m,
            'longitude' => $lon,
            'gps_accuracy' => 50,
            'photo' => UploadedFile::fake()->image('out_120_id.jpg'),
        ]);

        $regularOut120Reject->assertStatus(422)
            ->assertJsonPath('success', false)
            ->assertJsonPath('distance', 120)
            ->assertJsonPath('accuracy_buffer', 30)
            ->assertJsonPath('effective_distance', 90)
            ->assertJsonPath('gps_accuracy', 50)
            ->assertJsonPath('is_outside', true);
        $this->assertStringContainsString('120', (string) $regularOut120Reject->json('message'));
        $this->assertStringContainsString('±50', (string) $regularOut120Reject->json('message'));

        $out120Id = $this->actingAs($fixture['staffUser'])->postJson(route('attendance.clock-out-outside'), [
            'latitude' => $lat120m,
            'longitude' => $lon,
            'gps_accuracy' => 50,
            'outside_reason' => 'Menyelesaikan pengantaran tamu di luar hotel.',
            'photo' => UploadedFile::fake()->image('out_120_id.jpg'),
        ]);

        $out120Id->assertOk()
            ->assertJsonPath('distance', 120)
            ->assertJsonPath('accuracy_buffer', 30)
            ->assertJsonPath('effective_distance', 90)
            ->assertJsonPath('gps_accuracy', 50)
            ->assertJsonPath('is_outside', true)
            ->assertJsonPath('data.status', 'pending_verification')
            ->assertJsonPath('data.is_outside_geofence', true);
        $this->assertStringContainsString(
            '[SISTEM] Clock-Out di luar radius hotel (Jarak: 120 meter, Akurasi GPS: ±50 meter).',
            (string) $out120Id->json('data.notes')
        );

        // Test EN locale diagnostic note for 45m / ±500m (buffer 0)
        $fixture['staffUser']->update(['locale' => 'en']);
        app()->setLocale('en');
        Attendance::withoutGlobalScopes()->where('employee_id', $fixture['staffEmp']->id)->delete();

        $this->actingAs($fixture['staffUser'])->postJson(route('attendance.clockIn'), [
            'latitude' => -7.9047800,
            'longitude' => $lon,
            'gps_accuracy' => 5,
            'photo' => UploadedFile::fake()->image('in_ok_en.jpg'),
        ])->assertOk();

        $regularOutSpoofReject = $this->actingAs($fixture['staffUser'])->postJson(route('attendance.clockOut'), [
            'latitude' => $lat45m,
            'longitude' => $lon,
            'gps_accuracy' => 500,
            'photo' => UploadedFile::fake()->image('out_spoof_en.jpg'),
        ]);

        $regularOutSpoofReject->assertStatus(422)
            ->assertJsonPath('success', false)
            ->assertJsonPath('distance', 45)
            ->assertJsonPath('accuracy_buffer', 0)
            ->assertJsonPath('effective_distance', 45)
            ->assertJsonPath('gps_accuracy', 500)
            ->assertJsonPath('is_outside', true);

        $outSpoofEn = $this->actingAs($fixture['staffUser'])->postJson(route('attendance.clock-out-outside'), [
            'latitude' => $lat45m,
            'longitude' => $lon,
            'gps_accuracy' => 500,
            'outside_reason' => 'Completing off-site guest assistance duty.',
            'photo' => UploadedFile::fake()->image('out_spoof_en.jpg'),
        ]);

        $outSpoofEn->assertOk()
            ->assertJsonPath('distance', 45)
            ->assertJsonPath('accuracy_buffer', 0)
            ->assertJsonPath('effective_distance', 45)
            ->assertJsonPath('gps_accuracy', 500)
            ->assertJsonPath('is_outside', true)
            ->assertJsonPath('data.status', 'pending_verification');
        $this->assertStringContainsString(
            '[SYSTEM] Clock-Out outside hotel geofence radius (Distance: 45 meters, GPS Accuracy: ±500 meters).',
            (string) $outSpoofEn->json('data.notes')
        );
    }

    /**
     * 4. Kompatibilitas mundur: tanpa gps_accuracy (null), evaluasi ketat jarak mentah
     * dan catatan sistem tetap menggunakan format ringkas tanpa klausa akurasi.
     */
    public function test_backward_compatibility_when_gps_accuracy_is_omitted(): void
    {
        app()->setLocale('id');
        $fixture = $this->createFixture(30);
        $lat45m = -7.9044203;
        $lon = 110.0572110;

        Carbon::setTestNow(Carbon::create(2026, 12, 31, 7, 0, 0, 'Asia/Jakarta'));
        $clockInResp = $this->actingAs($fixture['staffUser'])->postJson(route('attendance.clockIn'), [
            'latitude' => $lat45m,
            'longitude' => $lon,
            'photo' => UploadedFile::fake()->image('in_no_acc.jpg'),
        ]);

        $clockInResp->assertStatus(422)
            ->assertJsonPath('distance', 45)
            ->assertJsonPath('accuracy_buffer', 0)
            ->assertJsonPath('effective_distance', 45)
            ->assertJsonPath('gps_accuracy', null)
            ->assertJsonPath('is_outside', true);
        $this->assertStringNotContainsString('Akurasi GPS', (string) $clockInResp->json('message'));

        // Clock-In inside, Clock-Out at 45m without gps_accuracy
        $this->actingAs($fixture['staffUser'])->postJson(route('attendance.clockIn'), [
            'latitude' => -7.9047800,
            'longitude' => $lon,
            'photo' => UploadedFile::fake()->image('in_ok.jpg'),
        ])->assertOk();

        Carbon::setTestNow(Carbon::create(2026, 12, 31, 15, 0, 0, 'Asia/Jakarta'));
        $regularOutReject = $this->actingAs($fixture['staffUser'])->postJson(route('attendance.clockOut'), [
            'latitude' => $lat45m,
            'longitude' => $lon,
            'photo' => UploadedFile::fake()->image('out_no_acc.jpg'),
        ]);

        $regularOutReject->assertStatus(422)
            ->assertJsonPath('success', false)
            ->assertJsonPath('distance', 45)
            ->assertJsonPath('accuracy_buffer', 0)
            ->assertJsonPath('effective_distance', 45)
            ->assertJsonPath('gps_accuracy', null)
            ->assertJsonPath('is_outside', true);

        $clockOutResp = $this->actingAs($fixture['staffUser'])->postJson(route('attendance.clock-out-outside'), [
            'latitude' => $lat45m,
            'longitude' => $lon,
            'outside_reason' => 'Tugas penjemputan logistik selesai di luar.',
            'photo' => UploadedFile::fake()->image('out_no_acc.jpg'),
        ]);

        $clockOutResp->assertOk()
            ->assertJsonPath('distance', 45)
            ->assertJsonPath('accuracy_buffer', 0)
            ->assertJsonPath('effective_distance', 45)
            ->assertJsonPath('gps_accuracy', null)
            ->assertJsonPath('is_outside', true)
            ->assertJsonPath('data.status', 'pending_verification');

        $notes = (string) $clockOutResp->json('data.notes');
        $this->assertStringContainsString('[SISTEM] Clock-Out di luar radius hotel (Jarak: 45 meter).', $notes);
        $this->assertStringNotContainsString('Akurasi GPS', $notes);
    }

    /**
     * 5. Dinas Luar (Field Duty) tetap pending_verification & is_outside_geofence = true
     * tanpa terpengaruh buffer geofence.
     */
    public function test_outside_duty_clock_in_is_unaffected_by_accuracy_buffer(): void
    {
        $fixture = $this->createFixture(30);

        Carbon::setTestNow(Carbon::create(2026, 12, 31, 8, 0, 0, 'Asia/Jakarta'));
        $resp = $this->actingAs($fixture['staffUser'])->postJson(route('attendance.clockInOutside'), [
            'latitude' => -7.9044203, // 45m raw
            'longitude' => 110.0572110,
            'gps_accuracy' => 35, // would be buffered inside for regular clock-in
            'outside_category' => 'client_visit',
            'outside_location_name' => 'Kantor Klien Terdekat',
            'notes' => 'Kunjungan koordinasi acara bersama klien.',
            'photo' => UploadedFile::fake()->image('outside.jpg'),
        ]);

        $resp->assertCreated()
            ->assertJsonPath('success', true)
            ->assertJsonPath('status', 'pending_verification')
            ->assertJsonPath('is_outside', true)
            ->assertJsonPath('data.status', 'pending_verification')
            ->assertJsonPath('data.is_outside_geofence', true);
    }

    /**
     * 6. Verifikasi klien & UI pada dashboard: maximumAge: 0, enableHighAccuracy: true,
     * watchPosition, clearWatch, gps_accuracy, ensureFreshGps, isGpsStale, penguncian tombol v1.4.0,
     * serta bebas bg-white mentah dan emoji.
     */
    public function test_dashboard_client_gps_hardening_and_ui_compliance(): void
    {
        Carbon::setTestNow(Carbon::create(2026, 12, 31, 8, 0, 0, 'Asia/Jakarta'));
        $fixture = $this->createFixture(30);

        $html = $this->actingAs($fixture['staffUser'])
            ->get(route('dashboard'))
            ->assertOk()
            ->getContent();

        $this->assertStringContainsString('maximumAge: 0', $html);
        $this->assertStringContainsString('enableHighAccuracy: true, timeout: 10000, maximumAge: 0', $html);
        $this->assertStringNotContainsString('enableHighAccuracy: false', $html);
        $this->assertStringContainsString('navigator.geolocation.watchPosition', $html);
        $this->assertStringContainsString('navigator.geolocation.clearWatch', $html);
        $this->assertStringContainsString("formData.append('gps_accuracy', this.gpsAccuracyMeters)", $html);
        $this->assertStringContainsString('ensureFreshGps()', $html);
        $this->assertStringContainsString('isGpsStale', $html);
        $this->assertStringContainsString("gpsState: 'checking'", $html);
        $this->assertStringContainsString(':disabled="isClockInLocked"', $html);
        $this->assertStringContainsString('get isClockOutLocked()', $html);
        $this->assertStringContainsString('retryGps()', $html);

        // Extract dashboard attendance widget markup + its Alpine script
        $startPos = strpos($html, '<section id="dashboard-attendance-widget"');
        $this->assertNotFalse($startPos);
        $endPos = strpos($html, '</script>', $startPos);
        $this->assertNotFalse($endPos);
        $widgetHtml = substr($html, $startPos, ($endPos - $startPos) + strlen('</script>'));

        $this->assertSame(
            0,
            preg_match('/\bbg-white(?![\/\w-])/', $widgetHtml),
            'Dashboard attendance widget must not contain raw bg-white classes.'
        );

        $emojiRegex = '/[\x{1F300}-\x{1FAFF}\x{2600}-\x{27BF}\x{2300}-\x{23FF}\x{2B00}-\x{2BFF}]/u';
        $this->assertSame(
            0,
            preg_match($emojiRegex, $widgetHtml),
            'Dashboard attendance widget must not contain raw Unicode emojis.'
        );

        // Verify Clock-Out state also locks button via :disabled="isClockOutLocked"
        Attendance::withoutGlobalScopes()->create([
            'company_id' => $fixture['company']->id,
            'employee_id' => $fixture['staffEmp']->id,
            'work_schedule_id' => WorkSchedule::withoutGlobalScopes()->where('employee_id', $fixture['staffEmp']->id)->value('id'),
            'clock_in_at' => Carbon::create(2026, 12, 31, 7, 0, 0, 'Asia/Jakarta'),
            'clock_in_latitude' => -7.9048250,
            'clock_in_longitude' => 110.0572110,
            'clock_in_distance_meters' => 0,
            'status' => 'on_time',
            'is_outside_geofence' => false,
        ]);

        $clockOutHtml = $this->actingAs($fixture['staffUser'])
            ->get(route('dashboard'))
            ->assertOk()
            ->getContent();

        $this->assertStringContainsString(':disabled="isClockOutLocked"', $clockOutHtml);
        $this->assertStringContainsString(':disabled="submitting || !selfieOutFile || !isOnline || !isGpsVerified"', $clockOutHtml);
    }
}
