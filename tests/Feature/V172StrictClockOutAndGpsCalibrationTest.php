<?php

namespace Tests\Feature;

use App\Models\Attendance;
use App\Models\Company;
use App\Models\Department;
use App\Models\Employee;
use App\Models\PublicHoliday;
use App\Models\Shift;
use App\Models\User;
use App\Models\WorkSchedule;
use Carbon\Carbon;
use Database\Seeders\LeaveTypeSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class V172StrictClockOutAndGpsCalibrationTest extends TestCase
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
     *     managerUser: User,
     *     staffUser: User,
     *     staffEmp: Employee,
     *     peerUser: User,
     *     peerEmp: Employee,
     *     schedule: WorkSchedule
     * }
     */
    protected function createFixture(int $radiusMeters = 25): array
    {
        Storage::fake('local');
        $this->seed(LeaveTypeSeeder::class);

        $company = Company::create([
            'code' => 'OAT-V172',
            'name' => 'Oatcake V172 Strict 25m Hotel',
            'latitude' => -7.8874810,
            'longitude' => 110.0730340,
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
            'start_time' => '08:00:00',
            'end_time' => '16:00:00',
            'cross_day' => false,
            'grace_period_minutes' => 15,
            'color_badge' => '#3B82F6',
            'is_active' => true,
            'is_auto_assignable' => true,
        ]);

        $managerUser = User::create([
            'company_id' => $company->id,
            'name' => 'Manager V172',
            'username' => 'manager_v172',
            'email' => 'manager.v172@oatcake.test',
            'password' => Hash::make('Password123!'),
            'role' => 'manager',
            'is_active' => true,
            'locale' => 'id',
        ]);

        Employee::withoutGlobalScopes()->create([
            'company_id' => $company->id,
            'user_id' => $managerUser->id,
            'department_id' => $department->id,
            'position' => 'FO Manager',
            'join_date' => '2024-01-01',
            'status' => 'active',
        ]);

        $staffUser = User::create([
            'company_id' => $company->id,
            'name' => 'Staff V172',
            'username' => 'staff_v172',
            'email' => 'staff.v172@oatcake.test',
            'password' => Hash::make('Password123!'),
            'role' => 'user',
            'is_active' => true,
            'locale' => 'id',
        ]);

        $staffEmp = Employee::withoutGlobalScopes()->create([
            'company_id' => $company->id,
            'user_id' => $staffUser->id,
            'department_id' => $department->id,
            'position' => 'Guest Service Agent',
            'join_date' => '2025-01-01',
            'status' => 'active',
        ]);

        $peerUser = User::create([
            'company_id' => $company->id,
            'name' => 'Peer V172',
            'username' => 'peer_v172',
            'email' => 'peer.v172@oatcake.test',
            'password' => Hash::make('Password123!'),
            'role' => 'user',
            'is_active' => true,
            'locale' => 'id',
        ]);

        $peerEmp = Employee::withoutGlobalScopes()->create([
            'company_id' => $company->id,
            'user_id' => $peerUser->id,
            'department_id' => $department->id,
            'position' => 'Bellman',
            'join_date' => '2025-01-01',
            'status' => 'active',
        ]);

        $schedule = WorkSchedule::withoutGlobalScopes()->create([
            'company_id' => $company->id,
            'employee_id' => $staffEmp->id,
            'shift_id' => $shift->id,
            'schedule_date' => '2027-01-01',
            'status' => 'published',
        ]);

        return compact('company', 'department', 'shift', 'managerUser', 'staffUser', 'staffEmp', 'peerUser', 'peerEmp', 'schedule');
    }

    /**
     * 1. Blokir keras Clock-Out reguler di luar radius 25 m, tetap mempertahankan
     *    buffer indoor drift (max 30 m) dan batas reliabilitas anti-spoofing (100 m).
     */
    public function test_strict_regular_clock_out_enforcement_on_25m_geofence_preserves_anti_spoofing_rules(): void
    {
        app()->setLocale('id');
        $f = $this->createFixture(25);

        Carbon::setTestNow(Carbon::create(2027, 1, 1, 8, 0, 0, 'Asia/Jakarta'));
        $this->actingAs($f['staffUser'])->postJson(route('attendance.clockIn'), [
            'latitude' => -7.8874280,
            'longitude' => 110.0730700,
            'gps_accuracy' => 5,
            'photo' => UploadedFile::fake()->image('in_7m.jpg'),
        ])->assertOk();

        Carbon::setTestNow(Carbon::create(2027, 1, 1, 16, 10, 0, 'Asia/Jakarta'));

        // Case A: 74m (±19m -> eff 55m > 25m) -> HARD REJECT HTTP 422
        $reject74 = $this->actingAs($f['staffUser'])->postJson(route('attendance.clockOut'), [
            'latitude' => -7.8870420,
            'longitude' => 110.0725280,
            'gps_accuracy' => 19,
            'photo' => UploadedFile::fake()->image('out_74m.jpg'),
        ]);

        $reject74->assertStatus(422)
            ->assertJsonPath('success', false)
            ->assertJsonPath('is_outside', true)
            ->assertJsonPath('distance', 74)
            ->assertJsonPath('accuracy_buffer', 19)
            ->assertJsonPath('effective_distance', 55)
            ->assertJsonPath('radius_limit', 25);
        $this->assertStringContainsString('Clock-Out Luar Area', (string) $reject74->json('message'));

        $att = Attendance::withoutGlobalScopes()->where('employee_id', $f['staffEmp']->id)->firstOrFail();
        $this->assertNull($att->clock_out_at);
        $this->assertSame('on_time', $att->status);

        // Case B: Anti-spoofing 45m (±500m > 100m threshold -> buffer 0 -> eff 45m > 25m) -> HARD REJECT HTTP 422
        $lat45m = -7.8870763;
        $rejectSpoof = $this->actingAs($f['staffUser'])->postJson(route('attendance.clockOut'), [
            'latitude' => $lat45m,
            'longitude' => 110.0730340,
            'gps_accuracy' => 500,
            'photo' => UploadedFile::fake()->image('out_spoof.jpg'),
        ]);

        $rejectSpoof->assertStatus(422)
            ->assertJsonPath('success', false)
            ->assertJsonPath('is_outside', true)
            ->assertJsonPath('distance', 45)
            ->assertJsonPath('accuracy_buffer', 0)
            ->assertJsonPath('effective_distance', 45)
            ->assertJsonPath('gps_accuracy', 500);

        // Case C: Indoor drift 45m (±35m -> buffer min(35,30)=30 -> eff 15m <= 25m) -> ACCEPTED HTTP 200
        $acceptDrift = $this->actingAs($f['staffUser'])->postJson(route('attendance.clockOut'), [
            'latitude' => $lat45m,
            'longitude' => 110.0730340,
            'gps_accuracy' => 35,
            'photo' => UploadedFile::fake()->image('out_drift.jpg'),
        ]);

        $acceptDrift->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('is_outside', false)
            ->assertJsonPath('distance', 45)
            ->assertJsonPath('accuracy_buffer', 30)
            ->assertJsonPath('effective_distance', 15)
            ->assertJsonPath('data.status', 'on_time');
    }

    /**
     * 2. Alur Clock-Out Luar Area: wajib alasan >= 5 karakter, simpan foto terpisah,
     *    tahan Auto DP sementara hingga HR menyetujui, dan selaras dengan modal v1.7.1.
     */
    public function test_outside_clock_out_requires_reason_holds_auto_dp_and_surfaces_in_verifications(): void
    {
        app()->setLocale('id');
        $f = $this->createFixture(25);

        PublicHoliday::withoutGlobalScopes()->updateOrCreate(
            ['company_id' => $f['company']->id, 'holiday_date' => '2027-01-01'],
            ['name' => 'Tahun Baru Masehi', 'is_national' => true]
        );

        Carbon::setTestNow(Carbon::create(2027, 1, 1, 8, 0, 0, 'Asia/Jakarta'));
        $clockInResp = $this->actingAs($f['staffUser'])->postJson(route('attendance.clockIn'), [
            'latitude' => -7.8874280,
            'longitude' => 110.0730700,
            'gps_accuracy' => 5,
            'photo' => UploadedFile::fake()->image('in_valid.jpg'),
        ])->assertOk();

        $originalClockInPhoto = (string) $clockInResp->json('data.clock_in_photo_path');
        $this->assertNotEmpty($originalClockInPhoto);

        Carbon::setTestNow(Carbon::create(2027, 1, 1, 16, 30, 0, 'Asia/Jakarta'));

        // Missing reason -> 422
        $this->actingAs($f['staffUser'])->postJson(route('attendance.clock-out-outside'), [
            'latitude' => -7.8870420,
            'longitude' => 110.0725280,
            'gps_accuracy' => 19,
            'photo' => UploadedFile::fake()->image('out_no_reason.jpg'),
        ])->assertStatus(422)->assertJsonValidationErrors(['outside_reason']);

        // Too short reason (< 5 chars after trim) -> 422
        $this->actingAs($f['staffUser'])->postJson(route('attendance.clock-out-outside'), [
            'latitude' => -7.8870420,
            'longitude' => 110.0725280,
            'gps_accuracy' => 19,
            'outside_reason' => '  ok  ',
            'photo' => UploadedFile::fake()->image('out_short_reason.jpg'),
        ])->assertStatus(422)->assertJsonValidationErrors(['outside_reason']);

        // Valid reason + selfie at 74m (±19m) -> 200 pending_verification, Auto DP held
        $resp = $this->actingAs($f['staffUser'])->postJson(route('attendance.clock-out-outside'), [
            'latitude' => -7.8870420,
            'longitude' => 110.0725280,
            'gps_accuracy' => 19,
            'outside_reason' => 'Mengantar dokumen event ke vendor di luar hotel.',
            'photo' => UploadedFile::fake()->image('out_outside.jpg'),
        ]);

        $resp->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('is_outside', true)
            ->assertJsonPath('distance', 74)
            ->assertJsonPath('data.status', 'pending_verification')
            ->assertJsonPath('data.is_outside_geofence', true)
            ->assertJsonPath('data.is_provisional_dp', true)
            ->assertJsonPath('data.dp_committed_at', null);

        $attendance = Attendance::withoutGlobalScopes()
            ->where('employee_id', $f['staffEmp']->id)
            ->firstOrFail();

        $this->assertSame($originalClockInPhoto, $attendance->clock_in_photo_path);
        $this->assertNotEmpty($attendance->clock_out_photo_path);
        $this->assertNotSame($originalClockInPhoto, $attendance->clock_out_photo_path);
        $this->assertSame(74, $attendance->clock_out_distance_meters);
        $this->assertNull($attendance->dp_committed_at);
        $this->assertStringContainsString(
            '[Clock-Out Luar Area] Mengantar dokumen event ke vendor di luar hotel.',
            (string) $attendance->notes
        );
        $this->assertStringContainsString(
            '[SISTEM] Clock-Out di luar radius hotel (Jarak: 74 meter, Akurasi GPS: ±19 meter).',
            (string) $attendance->notes
        );

        // Surfaces accurately in Verifikasi Presensi v1.7.1
        $verifResp = $this->actingAs($f['managerUser'])
            ->get(route('attendance.verifications.index'))
            ->assertOk();

        $payload = $verifResp->viewData('verificationPayloads')[$attendance->id];
        $this->assertSame('clock_out', $payload['violation_source']);
        $this->assertSame(74, $payload['primary_distance_meters']);
        $this->assertStringContainsString('type=clock_out', (string) $payload['primary_photo_url']);
        $this->assertStringContainsString('Mengantar dokumen event ke vendor di luar hotel.', (string) $payload['notes']);

        // HR Approval commits Auto DP
        $this->actingAs($f['managerUser'])
            ->postJson(route('attendance.verifications.approve', $attendance))
            ->assertOk()
            ->assertJsonPath('data.status', 'on_time');

        $attendance->refresh();
        $this->assertNotNull($attendance->dp_committed_at);
    }

    /**
     * 3. Kombinasi Clock-In Dinas Luar dengan Clock-Out luar area ('both') maupun Clock-Out reguler di dalam radius.
     */
    public function test_outside_duty_clock_in_combined_with_outside_and_inside_clock_out(): void
    {
        app()->setLocale('id');
        $f = $this->createFixture(25);

        // Scenario A: Outside Duty Clock-In + Outside Clock-Out -> preserves both notes, violation_source = 'both'
        Carbon::setTestNow(Carbon::create(2027, 1, 1, 8, 0, 0, 'Asia/Jakarta'));
        $this->actingAs($f['staffUser'])->postJson(route('attendance.clockInOutside'), [
            'latitude' => -7.8860000,
            'longitude' => 110.0720000,
            'gps_accuracy' => 10,
            'outside_category' => 'client_visit',
            'outside_location_name' => 'Kantor Klien A',
            'notes' => 'Agenda kunjungan klien pagi hari.',
            'photo' => UploadedFile::fake()->image('duty_in.jpg'),
        ])->assertCreated();

        Carbon::setTestNow(Carbon::create(2027, 1, 1, 16, 15, 0, 'Asia/Jakarta'));
        $this->actingAs($f['staffUser'])->postJson(route('attendance.clock-out-outside'), [
            'latitude' => -7.8870420,
            'longitude' => 110.0725280,
            'gps_accuracy' => 19,
            'outside_reason' => 'Selesai kunjungan klien sore di luar area.',
            'photo' => UploadedFile::fake()->image('duty_out.jpg'),
        ])->assertOk();

        $attBoth = Attendance::withoutGlobalScopes()->where('employee_id', $f['staffEmp']->id)->firstOrFail();
        $this->assertStringContainsString('Agenda kunjungan klien pagi hari.', (string) $attBoth->notes);
        $this->assertStringContainsString('[Clock-Out Luar Area] Selesai kunjungan klien sore di luar area.', (string) $attBoth->notes);

        $verifResp = $this->actingAs($f['managerUser'])
            ->get(route('attendance.verifications.index'))
            ->assertOk();
        $this->assertSame('both', $verifResp->viewData('verificationPayloads')[$attBoth->id]['violation_source']);

        // Scenario B: Outside Duty Clock-In + Regular Clock-Out INSIDE radius (7m) -> status stays pending_verification
        Carbon::setTestNow(Carbon::create(2027, 1, 2, 8, 0, 0, 'Asia/Jakarta'));
        WorkSchedule::withoutGlobalScopes()->create([
            'company_id' => $f['company']->id,
            'employee_id' => $f['staffEmp']->id,
            'shift_id' => $f['shift']->id,
            'schedule_date' => '2027-01-02',
            'status' => 'published',
        ]);

        $this->actingAs($f['staffUser'])->postJson(route('attendance.clockInOutside'), [
            'latitude' => -7.8860000,
            'longitude' => 110.0720000,
            'gps_accuracy' => 10,
            'outside_category' => 'procurement',
            'outside_location_name' => 'Pasar Logistik',
            'notes' => 'Belanja bahan dapur pagi.',
            'photo' => UploadedFile::fake()->image('duty_in_2.jpg'),
        ])->assertCreated();

        Carbon::setTestNow(Carbon::create(2027, 1, 2, 16, 15, 0, 'Asia/Jakarta'));
        $insideOutResp = $this->actingAs($f['staffUser'])->postJson(route('attendance.clockOut'), [
            'latitude' => -7.8874280,
            'longitude' => 110.0730700,
            'gps_accuracy' => 5,
            'photo' => UploadedFile::fake()->image('inside_out_2.jpg'),
        ]);

        $insideOutResp->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('is_outside', false)
            ->assertJsonPath('data.status', 'pending_verification')
            ->assertJsonPath('data.is_outside_geofence', true);
    }

    /**
     * 4. Isolasi & otorisasi: tidak bisa Clock-Out Luar Area tanpa presensi aktif sendiri
     *    atau atas nama karyawan lain.
     */
    public function test_outside_clock_out_enforces_open_session_and_self_only_authorization(): void
    {
        $f = $this->createFixture(25);
        Carbon::setTestNow(Carbon::create(2027, 1, 1, 16, 0, 0, 'Asia/Jakarta'));

        // Without active Clock-In -> 422
        $this->actingAs($f['staffUser'])->postJson(route('attendance.clock-out-outside'), [
            'latitude' => -7.8870420,
            'longitude' => 110.0725280,
            'outside_reason' => 'Alasan valid tetapi belum Clock-In.',
            'photo' => UploadedFile::fake()->image('no_open.jpg'),
        ])->assertStatus(422)
            ->assertJsonPath('success', false);

        // Cross-employee spoofing -> 403
        $this->actingAs($f['staffUser'])->postJson(route('attendance.clock-out-outside'), [
            'employee_id' => $f['peerEmp']->id,
            'latitude' => -7.8870420,
            'longitude' => 110.0725280,
            'outside_reason' => 'Percobaan spoofing staf lain.',
            'photo' => UploadedFile::fake()->image('spoof.jpg'),
        ])->assertStatus(403)
            ->assertJsonPath('success', false);
    }

    /**
     * 5. UI Dashboard & Panduan Kalibrasi GPS Angka 8 (ID & EN), prefers-reduced-motion,
     *    bebas bg-white mentah dan emoji mentah.
     */
    public function test_dashboard_renders_strict_clock_out_lock_outside_modal_and_figure8_calibration_guide(): void
    {
        $f = $this->createFixture(25);
        Carbon::setTestNow(Carbon::create(2027, 1, 1, 12, 0, 0, 'Asia/Jakarta'));

        Attendance::withoutGlobalScopes()->create([
            'company_id' => $f['company']->id,
            'employee_id' => $f['staffEmp']->id,
            'work_schedule_id' => $f['schedule']->id,
            'clock_in_at' => Carbon::create(2027, 1, 1, 8, 0, 0, 'Asia/Jakarta'),
            'clock_in_latitude' => -7.8874280,
            'clock_in_longitude' => 110.0730700,
            'clock_in_distance_meters' => 7,
            'status' => 'on_time',
            'is_outside_geofence' => false,
        ]);

        $css = File::get(resource_path('css/app.css'));
        $this->assertStringContainsString('.gps-figure8-trace', $css);
        $this->assertStringContainsString('@keyframes gpsFigure8Trace', $css);
        $this->assertStringContainsString('@media (prefers-reduced-motion: reduce)', $css);

        $emojiRegex = '/[\x{1F300}-\x{1FAFF}\x{2600}-\x{27BF}\x{2300}-\x{23FF}\x{2B00}-\x{2BFF}]/u';

        foreach ([
            'id' => ['Clock-Out Luar Area', 'Formulir Clock-Out Luar Area', 'Kalibrasi Sensor GPS (Gerakan Angka 8)'],
            'en' => ['Outside Clock-Out', 'Outside Area Clock-Out Form', 'GPS Sensor Calibration (Figure-8 Motion)'],
        ] as $locale => $expectedLabels) {
            app()->setLocale($locale);
            $f['staffUser']->update(['locale' => $locale]);

            $html = $this->actingAs($f['staffUser'])
                ->withSession(['locale' => $locale])
                ->get(route('dashboard'))
                ->assertOk()
                ->getContent();

            $this->assertStringContainsString('!this.isGpsVerified || !this.isInsideGeofence', $html);
            $this->assertStringContainsString('x-show="!isGpsVerified || isInsideGeofence"', $html);
            $this->assertStringContainsString('x-show="isGpsVerified && !isInsideGeofence"', $html);
            $this->assertStringContainsString('id="modal-title-clock-out-outside-modal"', $html);
            $this->assertStringContainsString('startOutsideClockOut()', $html);
            $this->assertStringContainsString('submitOutsideClockOut()', $html);
            $this->assertStringContainsString(trim(json_encode(route('attendance.clock-out-outside')), '"'), $html);
            $this->assertStringContainsString('id="gps-calibration-guide"', $html);
            $this->assertStringContainsString('showGpsCalibrationGuide', $html);
            $this->assertStringContainsString('gps-figure8-trace', $html);
            $this->assertStringNotContainsString('clock-out-gps-warning-modal', $html);
            $this->assertStringNotContainsString('clockOutOutsideRadiusBanner', $html);

            foreach ($expectedLabels as $label) {
                $this->assertStringContainsString($label, $html);
            }

            $startPos = strpos($html, '<section id="dashboard-attendance-widget"');
            $this->assertNotFalse($startPos);
            $endPos = strpos($html, '</script>', $startPos);
            $this->assertNotFalse($endPos);
            $widgetHtml = substr($html, $startPos, ($endPos - $startPos) + strlen('</script>'));

            $this->assertSame(0, preg_match('/\bbg-white(?![\/\w-])/', $widgetHtml), "Dashboard attendance widget ({$locale}) must not contain raw bg-white.");
            $this->assertSame(0, preg_match($emojiRegex, $widgetHtml), "Dashboard attendance widget ({$locale}) must not contain raw emojis.");
        }
    }
}
