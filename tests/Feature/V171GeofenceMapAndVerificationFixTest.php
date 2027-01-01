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
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class V171GeofenceMapAndVerificationFixTest extends TestCase
{
    use RefreshDatabase;

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        DB::disableQueryLog();
        parent::tearDown();
    }

    /**
     * @return array{
     *     company: Company,
     *     department: Department,
     *     shift: Shift,
     *     adminUser: User,
     *     managerUser: User,
     *     staffUser: User,
     *     staffEmp: Employee,
     *     schedule: WorkSchedule
     * }
     */
    protected function createFixture(): array
    {
        Storage::fake('local');

        $company = Company::create([
            'code' => 'OAT-V171',
            'name' => 'Oatcake V171 Strict 25m Hotel',
            'latitude' => -7.8874810,
            'longitude' => 110.0730340,
            'geofence_radius' => 25,
            'geofence_radius_meters' => 25,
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
            'end_time' => '21:00:00',
            'cross_day' => false,
            'grace_period_minutes' => 15,
            'color_badge' => '#3B82F6',
            'is_active' => true,
            'is_auto_assignable' => true,
        ]);

        $adminUser = User::create([
            'company_id' => $company->id,
            'name' => 'HR Admin V171',
            'username' => 'admin_v171',
            'email' => 'admin.v171@oatcake.test',
            'password' => Hash::make('Password123!'),
            'role' => 'admin_hr',
            'is_active' => true,
            'locale' => 'id',
        ]);

        $managerUser = User::create([
            'company_id' => $company->id,
            'name' => 'Manager V171',
            'username' => 'manager_v171',
            'email' => 'manager.v171@oatcake.test',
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
            'name' => 'Staff V171',
            'username' => 'staff_v171',
            'email' => 'staff.v171@oatcake.test',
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
            'schedule_date' => '2027-01-01',
            'status' => 'published',
        ]);

        return compact('company', 'department', 'shift', 'adminUser', 'managerUser', 'staffUser', 'staffEmp', 'schedule');
    }

    /**
     * Bug #2 Case 1: Clock-In valid (7 m) + Clock-Out di luar radius (74 m) pada radius perusahaan 25 m.
     */
    public function test_clock_out_violation_surfaces_clock_out_coords_distance_time_and_photo_on_25m_geofence(): void
    {
        $fixture = $this->createFixture();
        $companyId = $fixture['company']->id;

        $clockInPhotoPath = "attendance_proofs/{$companyId}/2027-01/clock_in_valid.webp";
        $clockOutPhotoPath = "attendance_proofs/{$companyId}/2027-01/clock_out_outside.webp";

        $inContent = UploadedFile::fake()->image('in.jpg', 320, 240)->get();
        $outContent = UploadedFile::fake()->image('out.jpg', 400, 300)->get();
        Storage::disk('local')->put($clockInPhotoPath, $inContent);
        Storage::disk('local')->put($clockOutPhotoPath, $outContent);

        $attendance = Attendance::withoutGlobalScopes()->create([
            'company_id' => $companyId,
            'employee_id' => $fixture['staffEmp']->id,
            'work_schedule_id' => $fixture['schedule']->id,
            'clock_in_at' => Carbon::create(2027, 1, 1, 8, 49, 59, 'Asia/Jakarta'),
            'clock_out_at' => Carbon::create(2027, 1, 1, 21, 11, 35, 'Asia/Jakarta'),
            'clock_in_latitude' => -7.8874280,
            'clock_in_longitude' => 110.0730700,
            'clock_out_latitude' => -7.8870420,
            'clock_out_longitude' => 110.0725280,
            'clock_in_distance_meters' => 7,
            'clock_out_distance_meters' => 74,
            'clock_in_photo_path' => $clockInPhotoPath,
            'clock_out_photo_path' => $clockOutPhotoPath,
            'proof_photo_path' => $clockInPhotoPath,
            'status' => 'pending_verification',
            'is_outside_geofence' => true,
            'notes' => '[SISTEM] Clock-Out di luar radius hotel (Jarak: 74 meter, Akurasi GPS: ±19 meter).',
        ]);

        // Locale ID
        app()->setLocale('id');
        $fixture['managerUser']->update(['locale' => 'id']);

        $conn = DB::connection();
        $conn->flushQueryLog();
        $conn->enableQueryLog();

        $responseId = $this->actingAs($fixture['managerUser'])
            ->withSession(['locale' => 'id'])
            ->get(route('attendance.verifications.index'));

        $queries = $conn->getQueryLog();
        $conn->disableQueryLog();

        $responseId->assertOk();
        $this->assertLessThanOrEqual(
            15,
            count($queries),
            'GET /attendance/verifications exceeded query budget ('.count($queries).' queries).'
        );

        $payloads = $responseId->viewData('verificationPayloads');
        $this->assertArrayHasKey($attendance->id, $payloads);
        $p = $payloads[$attendance->id];

        $this->assertSame('clock_out', $p['violation_source']);
        $this->assertFalse($p['is_clock_in_outside']);
        $this->assertTrue($p['is_clock_out_outside']);
        $this->assertSame('clock_out', $p['primary_event']);
        $this->assertSame(74, $p['primary_distance_meters']);
        $this->assertEqualsWithDelta(-7.887042, $p['primary_latitude'], 0.0000001);
        $this->assertEqualsWithDelta(110.072528, $p['primary_longitude'], 0.0000001);
        $this->assertStringContainsString('21:11:35', (string) $p['primary_time']);
        $this->assertSame('clock_out', $p['primary_photo_type']);
        $this->assertStringContainsString('type=clock_out', (string) $p['primary_photo_url']);
        $this->assertStringNotContainsString('type=clock_in', (string) $p['primary_photo_url']);

        // Companion Clock-In data & photo URL are preserved for secondary pin & switcher
        $this->assertSame(7, $p['clock_in_distance_meters']);
        $this->assertEqualsWithDelta(-7.887428, $p['clock_in_latitude'], 0.0000001);
        $this->assertEqualsWithDelta(110.073070, $p['clock_in_longitude'], 0.0000001);
        $this->assertStringContainsString('08:49:59', (string) $p['clock_in_at_formatted']);
        $this->assertStringContainsString('type=clock_in', (string) $p['clock_in_photo_url']);
        $this->assertStringContainsString('type=clock_out', (string) $p['clock_out_photo_url']);

        $htmlId = $responseId->getContent();
        $this->assertStringContainsString('74 m dari hotel', $htmlId);
        $this->assertStringContainsString('Clock-Out di Luar Radius', $htmlId);
        $this->assertStringContainsString('21:11:35', $htmlId);
        $this->assertStringContainsString('Foto Clock-Out', $htmlId);
        $this->assertStringContainsString('Foto Clock-In', $htmlId);

        // Locale EN
        app()->setLocale('en');
        $fixture['managerUser']->update(['locale' => 'en']);

        $responseEn = $this->actingAs($fixture['managerUser'])
            ->withSession(['locale' => 'en'])
            ->get(route('attendance.verifications.index'));

        $responseEn->assertOk();
        $htmlEn = $responseEn->getContent();
        $this->assertStringContainsString('74 m from hotel', $htmlEn);
        $this->assertStringContainsString('Clock-Out Outside Radius', $htmlEn);
        $this->assertStringContainsString('Clock-Out Photo', $htmlEn);
        $this->assertStringContainsString('Clock-In Photo', $htmlEn);

        // Both proof photo stream URLs work and serve distinct files
        $streamOut = $this->actingAs($fixture['managerUser'])
            ->get(route('attendance.proof', ['attendance' => $attendance, 'type' => 'clock_out']))
            ->assertOk();
        $streamIn = $this->actingAs($fixture['managerUser'])
            ->get(route('attendance.proof', ['attendance' => $attendance, 'type' => 'clock_in']))
            ->assertOk();

        $this->assertNotSame($streamOut->baseResponse->getFile()->getPathname(), $streamIn->baseResponse->getFile()->getPathname());
        $this->assertStringEndsWith('clock_out_outside.webp', $streamOut->baseResponse->getFile()->getPathname());
        $this->assertStringEndsWith('clock_in_valid.webp', $streamIn->baseResponse->getFile()->getPathname());
    }

    /**
     * Bug #2 Case 2: Dinas Luar (Clock-In di luar radius) & kasus keduanya di luar radius ('both').
     */
    public function test_outside_duty_clock_in_and_both_outside_violations_are_classified_and_approve_reject_work(): void
    {
        $fixture = $this->createFixture();
        $companyId = $fixture['company']->id;

        $inPhoto = "attendance_proofs/{$companyId}/2027-01/duty_in.webp";
        $bothInPhoto = "attendance_proofs/{$companyId}/2027-01/both_in.webp";
        $bothOutPhoto = "attendance_proofs/{$companyId}/2027-01/both_out.webp";
        Storage::disk('local')->put($inPhoto, 'in');
        Storage::disk('local')->put($bothInPhoto, 'both-in');
        Storage::disk('local')->put($bothOutPhoto, 'both-out');

        $outsideDuty = Attendance::withoutGlobalScopes()->create([
            'company_id' => $companyId,
            'employee_id' => $fixture['staffEmp']->id,
            'clock_in_at' => Carbon::create(2027, 1, 1, 9, 0, 0, 'Asia/Jakarta'),
            'clock_in_latitude' => -7.8800000,
            'clock_in_longitude' => 110.0700000,
            'clock_in_distance_meters' => 890,
            'clock_in_photo_path' => $inPhoto,
            'proof_photo_path' => $inPhoto,
            'status' => 'pending_verification',
            'is_outside_geofence' => true,
            'outside_category' => 'client_visit',
            'outside_location_name' => 'Kantor Klien Mitra',
            'notes' => 'Kunjungan klien pagi.',
        ]);

        $bothOutside = Attendance::withoutGlobalScopes()->create([
            'company_id' => $companyId,
            'employee_id' => $fixture['staffEmp']->id,
            'clock_in_at' => Carbon::create(2027, 1, 2, 8, 15, 0, 'Asia/Jakarta'),
            'clock_out_at' => Carbon::create(2027, 1, 2, 17, 45, 0, 'Asia/Jakarta'),
            'clock_in_latitude' => -7.8850000,
            'clock_in_longitude' => 110.0710000,
            'clock_out_latitude' => -7.8840000,
            'clock_out_longitude' => 110.0690000,
            'clock_in_distance_meters' => 350,
            'clock_out_distance_meters' => 610,
            'clock_in_photo_path' => $bothInPhoto,
            'clock_out_photo_path' => $bothOutPhoto,
            'proof_photo_path' => $bothInPhoto,
            'status' => 'pending_verification',
            'is_outside_geofence' => true,
            'outside_category' => 'event',
            'outside_location_name' => 'Lokasi Event Eksternal',
            'notes' => 'Pameran penuh satu hari.',
        ]);

        $response = $this->actingAs($fixture['managerUser'])
            ->get(route('attendance.verifications.index'))
            ->assertOk();

        $payloads = $response->viewData('verificationPayloads');

        // Dinas Luar (belum Clock-Out) -> violation_source = 'clock_in'
        $pDuty = $payloads[$outsideDuty->id];
        $this->assertSame('clock_in', $pDuty['violation_source']);
        $this->assertTrue($pDuty['is_clock_in_outside']);
        $this->assertFalse($pDuty['is_clock_out_outside']);
        $this->assertSame(890, $pDuty['primary_distance_meters']);
        $this->assertEqualsWithDelta(-7.880000, $pDuty['primary_latitude'], 0.0000001);
        $this->assertStringContainsString('09:00:00', (string) $pDuty['primary_time']);
        $this->assertStringContainsString('type=clock_in', (string) $pDuty['primary_photo_url']);

        // Keduanya di luar radius -> violation_source = 'both'
        $pBoth = $payloads[$bothOutside->id];
        $this->assertSame('both', $pBoth['violation_source']);
        $this->assertTrue($pBoth['is_clock_in_outside']);
        $this->assertTrue($pBoth['is_clock_out_outside']);
        $this->assertSame(610, $pBoth['primary_distance_meters']);
        $this->assertSame(350, $pBoth['clock_in_distance_meters']);
        $this->assertStringContainsString('type=clock_out', (string) $pBoth['clock_out_photo_url']);
        $this->assertStringContainsString('type=clock_in', (string) $pBoth['clock_in_photo_url']);
        $this->assertStringContainsString('Clock-In &amp; Clock-Out di Luar Radius', $response->getContent());

        // Existing Approve/Reject flow remains intact
        $this->actingAs($fixture['managerUser'])
            ->postJson(route('attendance.verifications.approve', $outsideDuty))
            ->assertOk()
            ->assertJsonPath('data.status', 'on_time');

        $this->actingAs($fixture['managerUser'])
            ->postJson(route('attendance.verifications.reject', $bothOutside), [
                'rejection_reason' => 'Lokasi event tidak sesuai jadwal tugas.',
            ])
            ->assertOk()
            ->assertJsonPath('data.status', 'rejected');
    }

    /**
     * Bug #1 & #2: Kontrak anti-Proxy Leaflet, urutan setView + tileLayer, logging error non-silent,
     * serta kepatuhan UI bebas bg-white & emoji mentah pada ID & EN.
     */
    public function test_anti_proxy_leaflet_contract_error_logging_and_ui_compliance(): void
    {
        $mapJs = File::get(resource_path('js/geofence-map.js'));
        $verificationsBlade = File::get(resource_path('views/attendance/verifications/index.blade.php'));
        $css = File::get(resource_path('css/app.css'));

        // Company geofence map JS must NOT store Leaflet/observer objects on reactive `this`
        foreach (['this.map ', 'this.map.', 'this._map', 'this._tileLayer', 'this._marker', 'this._circle', 'this._resizeObserver', 'this._L'] as $forbidden) {
            $this->assertStringNotContainsString(
                $forbidden,
                $mapJs,
                "geofence-map.js must not store {$forbidden} on reactive Alpine `this`."
            );
        }
        $this->assertSame(0, preg_match('/\bthis\.map\b/', $mapJs), 'geofence-map.js must not reference reactive this.map.');

        // Guaranteed initialization order: setView() before circle.getBounds(), tileLayer + attribution always added
        $setViewPos = strpos($mapJs, '.setView(initialCenter, initialZoom)');
        $tileLayerPos = strpos($mapJs, "L.tileLayer('https://tile.openstreetmap.org/{z}/{x}/{y}.png'");
        $tileAddToPos = strpos($mapJs, 'tileLayer.addTo(map)');
        $updateLayersPos = strpos($mapJs, 'this.updateMapLayers(coords.lat, coords.lng, radius, { fitViewport: true })');

        $this->assertNotFalse($setViewPos);
        $this->assertNotFalse($tileLayerPos);
        $this->assertNotFalse($tileAddToPos);
        $this->assertNotFalse($updateLayersPos);
        $this->assertLessThan($tileLayerPos, $setViewPos);
        $this->assertLessThan($tileAddToPos, $tileLayerPos);
        $this->assertLessThan($updateLayersPos, $tileAddToPos);

        $this->assertStringContainsString("attribution: '&copy; OpenStreetMap contributors'", $mapJs);
        $this->assertStringContainsString('clientWidth > 0 && el.clientHeight > 0', $mapJs);
        $this->assertStringContainsString('console.error(', $mapJs);
        $this->assertStringContainsString('mapInitError', $mapJs);

        // Verification modal Leaflet must also be Proxy-free with console.error and multi-pin fitBounds
        $this->assertStringNotContainsString('this.mapInstance', $verificationsBlade);
        $this->assertStringNotContainsString('this.mapLayerGroup', $verificationsBlade);
        $this->assertStringContainsString('let mapInstance = null;', $verificationsBlade);
        $this->assertStringContainsString('let mapLayerGroup = null;', $verificationsBlade);
        $this->assertStringContainsString('geofenceCircle.getBounds()', $verificationsBlade);
        $this->assertStringContainsString('mapInstance.fitBounds(', $verificationsBlade);
        $this->assertStringContainsString('console.error(', $verificationsBlade);
        $this->assertStringContainsString('primaryMarker.openPopup()', $verificationsBlade);

        // Dark-mode CSS keeps gentle dim filter without invert
        $this->assertStringContainsString('.dark .geofence-map-canvas .leaflet-tile-pane', $css);
        $this->assertStringNotContainsString('invert(', $css);

        // Rendered HTML compliance (no raw bg-white, no raw emojis) in ID and EN
        $fixture = $this->createFixture();
        $emojiRegex = '/[\x{1F300}-\x{1FAFF}\x{2600}-\x{27BF}\x{2300}-\x{23FF}\x{2B00}-\x{2BFF}]/u';

        foreach (['id', 'en'] as $locale) {
            app()->setLocale($locale);
            $fixture['adminUser']->update(['locale' => $locale]);
            $fixture['managerUser']->update(['locale' => $locale]);

            $companyHtml = $this->actingAs($fixture['adminUser'])
                ->withSession(['locale' => $locale])
                ->get(route('settings.company'))
                ->assertOk()
                ->getContent();

            $this->assertStringContainsString('mapInitError', $companyHtml);
            $mapStart = strpos($companyHtml, 'id="company-geofence-map-card"');
            $this->assertNotFalse($mapStart);
            $mapEnd = strpos($companyHtml, '</form>', $mapStart);
            $this->assertNotFalse($mapEnd);
            $mapCardHtml = substr($companyHtml, $mapStart, $mapEnd - $mapStart);
            $this->assertSame(0, preg_match('/\bbg-white(?![\/\w-])/', $mapCardHtml), "company-geofence-map-card ({$locale}) must not contain raw bg-white.");
            $this->assertSame(0, preg_match($emojiRegex, $mapCardHtml), "company-geofence-map-card ({$locale}) must not contain raw emojis.");

            $verifyHtml = $this->actingAs($fixture['managerUser'])
                ->withSession(['locale' => $locale])
                ->get(route('attendance.verifications.index'))
                ->assertOk()
                ->getContent();

            $this->assertSame(0, preg_match('/\bbg-white(?![\/\w-])/', $verifyHtml), "attendance.verifications ({$locale}) must not contain raw bg-white.");
            $this->assertSame(0, preg_match($emojiRegex, $verifyHtml), "attendance.verifications ({$locale}) must not contain raw emojis.");
        }
    }
}
