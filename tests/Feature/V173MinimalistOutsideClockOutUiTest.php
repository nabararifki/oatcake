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
use Database\Seeders\LeaveTypeSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class V173MinimalistOutsideClockOutUiTest extends TestCase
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
     *     staffEmp: Employee,
     *     schedule: WorkSchedule
     * }
     */
    protected function createFixture(int $radiusMeters = 25): array
    {
        Storage::fake('local');
        $this->seed(LeaveTypeSeeder::class);

        $company = Company::create([
            'code' => 'OAT-V173',
            'name' => 'Oatcake V173 Minimalist Hotel',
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

        $staffUser = User::create([
            'company_id' => $company->id,
            'name' => 'Staff V173',
            'username' => 'staff_v173',
            'email' => 'staff.v173@oatcake.test',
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

        $schedule = WorkSchedule::withoutGlobalScopes()->create([
            'company_id' => $company->id,
            'employee_id' => $staffEmp->id,
            'shift_id' => $shift->id,
            'schedule_date' => '2027-01-02',
            'status' => 'published',
        ]);

        return compact('company', 'department', 'shift', 'staffUser', 'staffEmp', 'schedule');
    }

    protected function extractWidgetHtml(string $html): string
    {
        $startPos = strpos($html, '<section id="dashboard-attendance-widget"');
        $this->assertNotFalse($startPos);
        $endPos = strpos($html, '</script>', $startPos);
        $this->assertNotFalse($endPos);

        return substr($html, $startPos, ($endPos - $startPos) + strlen('</script>'));
    }

    protected function createActiveAttendance(array $f): Attendance
    {
        return Attendance::withoutGlobalScopes()->create([
            'company_id' => $f['company']->id,
            'employee_id' => $f['staffEmp']->id,
            'work_schedule_id' => $f['schedule']->id,
            'clock_in_at' => Carbon::create(2027, 1, 2, 8, 0, 0, 'Asia/Jakarta'),
            'clock_in_latitude' => -7.8874280,
            'clock_in_longitude' => 110.0730700,
            'clock_in_distance_meters' => 7,
            'status' => 'on_time',
            'is_outside_geofence' => false,
        ]);
    }

    /**
     * 1. Tombol Clock-Out reguler dan Clock-Out Luar Area bersifat saling eksklusif
     *    mengikuti pola Clock-In vs Dinas Luar, serta tetap terkunci saat checking/denied/error.
     */
    public function test_clock_out_buttons_swap_mutually_exclusively_matching_clock_in_pattern_and_preserving_gps_lock(): void
    {
        Carbon::setTestNow(Carbon::create(2027, 1, 2, 12, 0, 0, 'Asia/Jakarta'));
        $f = $this->createFixture(25);
        $this->createActiveAttendance($f);

        $html = $this->actingAs($f['staffUser'])
            ->get(route('dashboard'))
            ->assertOk()
            ->getContent();

        $widgetHtml = $this->extractWidgetHtml($html);

        // Regular Clock-Out button is shown only when !isGpsVerified || isInsideGeofence and starts disabled
        $this->assertSame(
            1,
            preg_match('/<button[^>]*x-show="!isGpsVerified \|\| isInsideGeofence"[^>]*@click="startClockOut\(\)"[^>]*\bdisabled\b[^>]*:disabled="isClockOutLocked"/s', $widgetHtml),
            'Regular Clock-Out button must be mutually exclusive with Outside Clock-Out and locked via isClockOutLocked.'
        );

        // Outside Clock-Out button replaces it when isGpsVerified && !isInsideGeofence with matching sizing and lock
        $this->assertSame(
            1,
            preg_match('/<button[^>]*x-show="isGpsVerified && !isInsideGeofence"[^>]*x-cloak[^>]*@click="startOutsideClockOut\(\)"[^>]*\bdisabled\b[^>]*:disabled="isOutsideClockOutLocked"[^>]*py-4 px-6 text-base sm:text-lg/s', $widgetHtml),
            'Outside Clock-Out button must swap in place of regular Clock-Out with matching size and disabled lock.'
        );

        // Preserves v1.4.0 lock notice and v1.7.2 calibration guide & outside modal
        $this->assertStringContainsString('x-show="isGpsChecking || isGpsFailed"', $widgetHtml);
        $this->assertStringContainsString('retryGps()', $widgetHtml);
        $this->assertStringContainsString('id="gps-calibration-guide"', $widgetHtml);
        $this->assertStringContainsString('id="modal-title-clock-out-outside-modal"', $widgetHtml);
    }

    /**
     * 2. Kedua kalimat peringatan panjang tidak lagi dirender sebelum maupun sesudah Clock-In (ID & EN).
     */
    public function test_verbose_gps_weak_signal_and_outside_clock_out_banners_are_absent_in_both_states_and_locales(): void
    {
        Carbon::setTestNow(Carbon::create(2027, 1, 2, 12, 0, 0, 'Asia/Jakarta'));
        $f = $this->createFixture(25);

        $forbiddenStrings = [
            'Sinyal GPS dalam ruangan lemah',
            'Weak indoor GPS signal',
            'Masuk ke area hotel untuk Clock-Out reguler',
            'Move inside the hotel area for regular Clock-Out',
            'gpsWeakSignalHint',
            'clockOutOutsideRadiusBanner',
            'gpsAccuracyLabel',
        ];

        // State 1: Before Clock-In
        foreach (['id', 'en'] as $locale) {
            app()->setLocale($locale);
            $f['staffUser']->update(['locale' => $locale]);

            $html = $this->actingAs($f['staffUser'])
                ->withSession(['locale' => $locale])
                ->get(route('dashboard'))
                ->assertOk()
                ->getContent();

            foreach ($forbiddenStrings as $forbidden) {
                $this->assertStringNotContainsString($forbidden, $html, "Before Clock-In ({$locale}) must not contain '{$forbidden}'.");
            }
        }

        // State 2: After Clock-In (awaiting Clock-Out)
        $this->createActiveAttendance($f);

        foreach (['id', 'en'] as $locale) {
            app()->setLocale($locale);
            $f['staffUser']->update(['locale' => $locale]);

            $html = $this->actingAs($f['staffUser'])
                ->withSession(['locale' => $locale])
                ->get(route('dashboard'))
                ->assertOk()
                ->getContent();

            foreach ($forbiddenStrings as $forbidden) {
                $this->assertStringNotContainsString($forbidden, $html, "After Clock-In ({$locale}) must not contain '{$forbidden}'.");
            }
        }
    }

    /**
     * 3. Pill status GPS di samping shift menggunakan format ringkas tanpa koma menggantung
     *    (termasuk di dalam modal Clock-Out Luar Area).
     */
    public function test_minimalist_gps_status_pill_uses_compact_distance_and_accuracy_format_without_dangling_comma(): void
    {
        Carbon::setTestNow(Carbon::create(2027, 1, 2, 12, 0, 0, 'Asia/Jakarta'));
        $f = $this->createFixture(25);
        $this->createActiveAttendance($f);

        foreach ([
            'id' => ['Di Luar Area Hotel', 'Dalam Radius Hotel'],
            'en' => ['Outside Hotel Area', 'Inside Hotel Radius'],
        ] as $locale => [$outsideLabel, $insideLabel]) {
            app()->setLocale($locale);
            $f['staffUser']->update(['locale' => $locale]);

            $html = $this->actingAs($f['staffUser'])
                ->withSession(['locale' => $locale])
                ->get(route('dashboard'))
                ->assertOk()
                ->getContent();

            $widgetHtml = $this->extractWidgetHtml($html);

            $this->assertStringContainsString($outsideLabel, $widgetHtml);
            $this->assertStringContainsString($insideLabel, $widgetHtml);
            $this->assertStringContainsString('x-text="formatDistanceAndAccuracy(isGpsWeakAccuracy)"', $widgetHtml);
            $this->assertStringContainsString('x-text="formatDistanceAndAccuracy(true)"', $widgetHtml);
            $this->assertStringContainsString('formatDistanceAndAccuracy(includeAccuracy = true)', $widgetHtml);
            $this->assertStringContainsString('return `(${dist}m, ±${acc}m)`;', $widgetHtml);
            $this->assertStringContainsString('return `(${dist}m)`;', $widgetHtml);

            // Compact badge also used inside clock-out-outside-modal
            $renderedModalStart = strpos($widgetHtml, 'id="modal-title-clock-out-outside-modal"');
            $this->assertNotFalse($renderedModalStart);
            $renderedModalEnd = strpos($widgetHtml, 'id="modal-title-dashboard-outside-attendance-modal"', $renderedModalStart);
            $this->assertNotFalse($renderedModalEnd);
            $modalSnippet = substr($widgetHtml, $renderedModalStart, $renderedModalEnd - $renderedModalStart);
            $this->assertStringContainsString($outsideLabel, $modalSnippet);
            $this->assertStringContainsString('x-text="formatDistanceAndAccuracy(true)"', $modalSnippet);
        }
    }

    /**
     * 4. Validasi backend tetap ketat: POST /attendance/clock-out tetap HTTP 422 di luar radius,
     *    dan POST /attendance/clock-out-outside tetap sukses menjadi pending_verification.
     */
    public function test_backend_strict_clock_out_422_and_outside_clock_out_pending_verification_remain_unchanged(): void
    {
        app()->setLocale('id');
        $f = $this->createFixture(25);

        Carbon::setTestNow(Carbon::create(2027, 1, 2, 8, 0, 0, 'Asia/Jakarta'));
        $clockInResp = $this->actingAs($f['staffUser'])->postJson(route('attendance.clockIn'), [
            'latitude' => -7.8874280,
            'longitude' => 110.0730700,
            'gps_accuracy' => 5,
            'photo' => UploadedFile::fake()->image('in_v173.jpg'),
        ])->assertOk();

        $clockInPhoto = (string) $clockInResp->json('data.clock_in_photo_path');

        Carbon::setTestNow(Carbon::create(2027, 1, 2, 16, 5, 0, 'Asia/Jakarta'));

        // Regular Clock-Out at 74m (±19m) -> hard HTTP 422
        $this->actingAs($f['staffUser'])->postJson(route('attendance.clockOut'), [
            'latitude' => -7.8870420,
            'longitude' => 110.0725280,
            'gps_accuracy' => 19,
            'photo' => UploadedFile::fake()->image('out_reject.jpg'),
        ])->assertStatus(422)
            ->assertJsonPath('success', false)
            ->assertJsonPath('is_outside', true);

        $att = Attendance::withoutGlobalScopes()->where('employee_id', $f['staffEmp']->id)->firstOrFail();
        $this->assertNull($att->clock_out_at);

        // Secondary Outside Clock-Out -> HTTP 200 pending_verification
        $this->actingAs($f['staffUser'])->postJson(route('attendance.clock-out-outside'), [
            'latitude' => -7.8870420,
            'longitude' => 110.0725280,
            'gps_accuracy' => 19,
            'outside_reason' => 'Menyelesaikan pengantaran tamu ke bandara.',
            'photo' => UploadedFile::fake()->image('out_outside_v173.jpg'),
        ])->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('is_outside', true)
            ->assertJsonPath('data.status', 'pending_verification')
            ->assertJsonPath('data.is_outside_geofence', true);

        $att->refresh();
        $this->assertNotNull($att->clock_out_at);
        $this->assertSame($clockInPhoto, $att->clock_in_photo_path);
        $this->assertNotEmpty($att->clock_out_photo_path);
        $this->assertNotSame($clockInPhoto, $att->clock_out_photo_path);
    }

    /**
     * 5. Kepatuhan UI bebas bg-white & emoji mentah serta paritas kamus attendance ID/EN 100%.
     */
    public function test_dashboard_ui_compliance_and_attendance_dictionary_parity(): void
    {
        Carbon::setTestNow(Carbon::create(2027, 1, 2, 12, 0, 0, 'Asia/Jakarta'));
        $f = $this->createFixture(25);
        $this->createActiveAttendance($f);

        $emojiRegex = '/[\x{1F300}-\x{1FAFF}\x{2600}-\x{27BF}\x{2300}-\x{23FF}\x{2B00}-\x{2BFF}]/u';

        foreach (['id', 'en'] as $locale) {
            app()->setLocale($locale);
            $f['staffUser']->update(['locale' => $locale]);

            $html = $this->actingAs($f['staffUser'])
                ->withSession(['locale' => $locale])
                ->get(route('dashboard'))
                ->assertOk()
                ->getContent();

            $widgetHtml = $this->extractWidgetHtml($html);
            $this->assertSame(0, preg_match('/\bbg-white(?![\/\w-])/', $widgetHtml), "Widget ({$locale}) must not contain raw bg-white.");
            $this->assertSame(0, preg_match($emojiRegex, $widgetHtml), "Widget ({$locale}) must not contain raw Unicode emojis.");
        }

        $idDict = require lang_path('id/attendance.php');
        $enDict = require lang_path('en/attendance.php');

        $idKeys = array_keys($idDict);
        $enKeys = array_keys($enDict);
        sort($idKeys);
        sort($enKeys);

        $this->assertSame($idKeys, $enKeys, 'attendance.php dictionaries must have 100% key parity.');

        foreach (['gps_weak_signal_hint', 'clock_out_outside_radius_banner', 'gps_accuracy_label'] as $removedKey) {
            $this->assertArrayNotHasKey($removedKey, $idDict);
            $this->assertArrayNotHasKey($removedKey, $enDict);
        }
    }
}
