<?php

namespace Tests\Feature;

use App\Http\Controllers\CompanySettingsController;
use App\Models\Attendance;
use App\Models\Company;
use App\Models\Department;
use App\Models\Employee;
use App\Models\LeaveLedgerEntry;
use App\Models\LeaveRequest;
use App\Models\LeaveType;
use App\Models\PublicHoliday;
use App\Models\User;
use App\Services\AttendanceGeofenceService;
use App\Services\DpCommitService;
use App\Services\LeaveLedgerService;
use App\Services\NationalHolidaySyncService;
use Carbon\Carbon;
use Database\Seeders\LeaveTypeSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Route;
use ReflectionMethod;
use RuntimeException;
use Tests\TestCase;

class V170SqaRemediationTest extends TestCase
{
    use RefreshDatabase;

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    /**
     * SQA #1: Paritas 3 arah saldo cuti (index controller, getBalance, getEmployeeBalanceBreakdown)
     * termasuk zona waktu WITA, kadaluarsa hari ini/kemarin/null, pecahan desimal 0.5/1.5,
     * defisit negatif, serta verifikasi klausa SQL aman untuk PostgreSQL.
     */
    public function test_sqa01_three_way_leave_balance_parity_and_postgresql_safe_sql(): void
    {
        $this->seed(LeaveTypeSeeder::class);

        // 2027-01-01 23:30 WIB == 2027-01-02 00:30 WITA
        Carbon::setTestNow(Carbon::create(2027, 1, 1, 23, 30, 0, 'Asia/Jakarta'));

        $company = Company::create([
            'code' => 'OAT-SQA-01',
            'name' => 'Oatcake Makassar WITA',
            'latitude' => -5.1476651,
            'longitude' => 119.4327314,
            'geofence_radius' => 100,
            'geofence_radius_meters' => 100,
            'timezone' => 'Asia/Makassar',
            'is_active' => true,
        ]);

        $dept = Department::withoutGlobalScopes()->create([
            'company_id' => $company->id,
            'code' => 'FO',
            'name' => 'Front Office',
            'is_operational' => true,
            'min_staff_per_shift' => 1,
            'is_executive_oversight' => false,
        ]);

        $user = User::create([
            'company_id' => $company->id,
            'name' => 'WITA Staff',
            'username' => 'wita_sqa01',
            'email' => 'wita.sqa01@oatcake.test',
            'password' => Hash::make('Password123!'),
            'role' => 'user',
            'is_active' => true,
            'locale' => 'id',
        ]);

        $employee = Employee::withoutGlobalScopes()->create([
            'company_id' => $company->id,
            'user_id' => $user->id,
            'department_id' => $dept->id,
            'position' => 'Agent',
            'join_date' => '2025-01-01',
            'status' => 'active',
        ]);

        $dpType = LeaveType::findByCode('DP', $company->id);
        $alType = LeaveType::findByCode('AL', $company->id);
        $ledgerService = app(LeaveLedgerService::class);

        // Lot expiring on 2027-01-01: expired in WITA (today is 2027-01-02!)
        LeaveLedgerEntry::withoutGlobalScopes()->create([
            'company_id' => $company->id,
            'employee_id' => $employee->id,
            'leave_type_id' => $dpType->id,
            'transaction_type' => LeaveLedgerEntry::TYPE_CREDIT,
            'amount' => 2,
            'remaining_amount' => 2,
            'balance_after' => 2,
            'expires_at' => '2027-01-01',
            'notes' => 'Expired in WITA',
        ]);

        // Lot expiring today in WITA (2027-01-02) -> ACTIVE
        LeaveLedgerEntry::withoutGlobalScopes()->create([
            'company_id' => $company->id,
            'employee_id' => $employee->id,
            'leave_type_id' => $dpType->id,
            'transaction_type' => LeaveLedgerEntry::TYPE_CREDIT,
            'amount' => 1.5,
            'remaining_amount' => 1.5,
            'balance_after' => 1.5,
            'expires_at' => '2027-01-02',
            'notes' => 'Expires Today WITA',
        ]);

        // Non-expiring lot (0.5 fractional) -> ACTIVE
        LeaveLedgerEntry::withoutGlobalScopes()->create([
            'company_id' => $company->id,
            'employee_id' => $employee->id,
            'leave_type_id' => $dpType->id,
            'transaction_type' => LeaveLedgerEntry::TYPE_CREDIT,
            'amount' => 1,
            'remaining_amount' => 0.5,
            'balance_after' => 2,
            'expires_at' => null,
            'notes' => 'No Expiry Half Day',
        ]);

        // Negative deficit on AL -> -2
        LeaveLedgerEntry::withoutGlobalScopes()->create([
            'company_id' => $company->id,
            'employee_id' => $employee->id,
            'leave_type_id' => $alType->id,
            'transaction_type' => LeaveLedgerEntry::TYPE_ADJUSTMENT,
            'amount' => -2,
            'remaining_amount' => -2,
            'balance_after' => -2,
            'notes' => 'Manual Deficit',
        ]);

        $dpGetBalance = $ledgerService->getBalance($employee, $dpType);
        $dpBreakdown = $ledgerService->getEmployeeBalanceBreakdown($employee, $dpType);
        $alGetBalance = $ledgerService->getBalance($employee, $alType);
        $alBreakdown = $ledgerService->getEmployeeBalanceBreakdown($employee, $alType);

        $this->assertEquals(2, $dpGetBalance);
        $this->assertEquals(2, $dpBreakdown['active_balance']);
        $this->assertSame(1.5, $dpBreakdown['lots'][0]['remaining_amount']);
        $this->assertSame(0.5, $dpBreakdown['lots'][1]['remaining_amount']);

        $this->assertSame(-2, $alGetBalance);
        $this->assertSame(-2, $alBreakdown['active_balance']);
        $this->assertSame(2, $alBreakdown['deficit_amount']);

        $indexResp = $this->actingAs($user)->get(route('leave.index'))->assertOk();
        $balanceCards = collect($indexResp->viewData('balanceCards'))->keyBy('code');

        $this->assertEquals($dpGetBalance, $balanceCards['DP']['ledger_balance']);
        $this->assertEquals($alGetBalance, $balanceCards['AL']['ledger_balance']);

        // PostgreSQL-safe SQL contract checks
        $serviceSource = File::get(app_path('Services/LeaveLedgerService.php'));
        $this->assertStringContainsString('COALESCE(SUM(remaining_amount), 0) as balance_sum', $serviceSource);
        $this->assertStringContainsString('CASE WHEN expires_at IS NULL THEN 1 ELSE 0 END ASC', $serviceSource);
    }

    /**
     * SQA #2: super_admin yang mengelola Perusahaan B via company_id tetap menyinkronkan
     * dan mempaginasi Perusahaan B meskipun session active_company_id menunjuk ke Perusahaan A.
     */
    public function test_sqa02_super_admin_holiday_sync_and_pagination_preserve_target_company_context(): void
    {
        Carbon::setTestNow(Carbon::create(2027, 1, 1, 9, 0, 0, 'Asia/Jakarta'));

        $companyA = Company::create([
            'code' => 'OAT-SQA-02A',
            'name' => 'Alpha Context Hotel',
            'latitude' => -7.9048250,
            'longitude' => 110.0572110,
            'geofence_radius' => 100,
            'geofence_radius_meters' => 100,
            'timezone' => 'Asia/Jakarta',
            'is_active' => true,
        ]);

        $companyB = Company::create([
            'code' => 'OAT-SQA-02B',
            'name' => 'Beta Context Hotel',
            'latitude' => -7.9048250,
            'longitude' => 110.0572110,
            'geofence_radius' => 100,
            'geofence_radius_meters' => 100,
            'timezone' => 'Asia/Jakarta',
            'is_active' => true,
        ]);

        PublicHoliday::withoutGlobalScopes()->whereIn('company_id', [$companyA->id, $companyB->id])->delete();

        PublicHoliday::withoutGlobalScopes()->create([
            'company_id' => $companyA->id,
            'holiday_date' => '2027-05-01',
            'name' => 'Alpha Untouched Holiday',
            'is_national' => true,
            'is_recurring' => false,
        ]);

        PublicHoliday::withoutGlobalScopes()->create([
            'company_id' => $companyB->id,
            'holiday_date' => '2027-05-01',
            'name' => 'Beta Old Holiday',
            'is_national' => true,
            'is_recurring' => false,
        ]);

        $superAdmin = User::create([
            'company_id' => null,
            'name' => 'Global Root SQA',
            'username' => 'root_sqa02',
            'email' => 'root.sqa02@oatcake.test',
            'password' => Hash::make('Password123!'),
            'role' => 'super_admin',
            'is_active' => true,
            'locale' => 'id',
        ]);

        $ics = implode("\r\n", [
            'BEGIN:VCALENDAR',
            'VERSION:2.0',
            'BEGIN:VEVENT',
            'DTSTART;VALUE=DATE:20271225',
            'DTEND;VALUE=DATE:20271226',
            'SUMMARY:Christmas',
            'DESCRIPTION:Public holiday',
            'END:VEVENT',
            'END:VCALENDAR',
        ]);

        Http::fake(['*' => Http::response($ics, 200)]);

        // Session points to Company A, explicit form param targets Company B
        $this->actingAs($superAdmin)
            ->withSession(['active_company_id' => $companyA->id])
            ->post(route('settings.company.holidays.sync'), [
                'company_id' => $companyB->id,
                'include_joint_leave' => false,
            ])
            ->assertRedirect(route('settings.company', [
                'tab' => 'holidays',
                'company_id' => $companyB->id,
            ]));

        // Company A MUST remain completely untouched
        $this->assertDatabaseHas('public_holidays', [
            'company_id' => $companyA->id,
            'name' => 'Alpha Untouched Holiday',
        ]);
        $this->assertDatabaseMissing('public_holidays', [
            'company_id' => $companyA->id,
            'name' => 'Christmas',
        ]);

        // Company B MUST be updated
        $this->assertDatabaseMissing('public_holidays', [
            'company_id' => $companyB->id,
            'name' => 'Beta Old Holiday',
        ]);
        $this->assertDatabaseHas('public_holidays', [
            'company_id' => $companyB->id,
            'name' => 'Christmas',
        ]);

        // Pagination links keep company_id=B & tab=holidays
        for ($i = 1; $i <= 12; $i++) {
            PublicHoliday::withoutGlobalScopes()->create([
                'company_id' => $companyB->id,
                'holiday_date' => sprintf('2027-02-%02d', $i),
                'name' => sprintf('Beta Holiday %02d', $i),
                'is_national' => true,
                'is_recurring' => false,
            ]);
        }

        $html = $this->actingAs($superAdmin)
            ->withSession(['active_company_id' => $companyA->id])
            ->get(route('settings.company', ['tab' => 'holidays', 'company_id' => $companyB->id]))
            ->assertOk()
            ->getContent();

        $this->assertStringContainsString('name="company_id" value="' . $companyB->id . '"', $html);
        $this->assertStringContainsString('company_id=' . $companyB->id, $html);
        $this->assertStringContainsString('tab=holidays', $html);
    }

    /**
     * SQA #3: Clamping multibyte panjang notes Auto DP <= 255 karakter &
     * bulk update efisien tanpa duplikasi pada syncAttendancesForHolidayAdded().
     */
    public function test_sqa03_auto_dp_notes_multibyte_clamping_and_efficient_holiday_attendance_sync(): void
    {
        $this->seed(LeaveTypeSeeder::class);
        Carbon::setTestNow(Carbon::create(2027, 1, 1, 18, 0, 0, 'Asia/Jakarta'));

        $company = Company::create([
            'code' => 'OAT-SQA-03',
            'name' => 'Oatcake Bulk DP Hotel',
            'latitude' => -7.9048250,
            'longitude' => 110.0572110,
            'geofence_radius' => 100,
            'geofence_radius_meters' => 100,
            'timezone' => 'Asia/Jakarta',
            'is_active' => true,
        ]);

        $dept = Department::withoutGlobalScopes()->create([
            'company_id' => $company->id,
            'code' => 'FO',
            'name' => 'Front Office',
            'is_operational' => true,
            'min_staff_per_shift' => 1,
            'is_executive_oversight' => false,
        ]);

        $admin = User::create([
            'company_id' => $company->id,
            'name' => 'Admin SQA03',
            'username' => 'admin_sqa03',
            'email' => 'admin.sqa03@oatcake.test',
            'password' => Hash::make('Password123!'),
            'role' => 'admin_hr',
            'is_active' => true,
        ]);

        PublicHoliday::withoutGlobalScopes()->where('company_id', $company->id)->delete();

        // Insert a long multibyte holiday name exceeding 255 chars when combined
        $longName = str_repeat('Hari Libur Nasional — ', 15);
        PublicHoliday::withoutGlobalScopes()->create([
            'company_id' => $company->id,
            'holiday_date' => '2027-01-01',
            'name' => mb_substr($longName, 0, 150, 'UTF-8'),
            'is_national' => true,
            'is_recurring' => false,
        ]);
        PublicHoliday::withoutGlobalScopes()->create([
            'company_id' => $company->id,
            'holiday_date' => '2027-01-02',
            'name' => 'Normal Holiday',
            'is_national' => true,
            'is_recurring' => false,
        ]);

        $dpService = app(DpCommitService::class);
        $notes = $dpService->buildAutoDpNotes((int) $company->id, Carbon::create(2027, 1, 1, 8, 0, 0, 'Asia/Jakarta'));
        $this->assertLessThanOrEqual(255, mb_strlen($notes, 'UTF-8'));
        $this->assertStringStartsWith('Auto DP - ', $notes);

        // Verify precomputedNotes > 255 chars is clamped safely
        $veryLongPrecomputed = 'Auto DP - ' . str_repeat('É', 300);

        for ($i = 1; $i <= 5; $i++) {
            $u = User::create([
                'company_id' => $company->id,
                'name' => "Staff {$i}",
                'username' => "staff_sqa03_{$i}",
                'email' => "staff{$i}.sqa03@oatcake.test",
                'password' => Hash::make('Password123!'),
                'role' => 'user',
                'is_active' => true,
            ]);
            $emp = Employee::withoutGlobalScopes()->create([
                'company_id' => $company->id,
                'user_id' => $u->id,
                'department_id' => $dept->id,
                'position' => 'GSA',
                'join_date' => '2025-01-01',
                'status' => 'active',
            ]);
            Attendance::withoutGlobalScopes()->create([
                'company_id' => $company->id,
                'employee_id' => $emp->id,
                'clock_in_at' => Carbon::create(2027, 1, 1, 7, 0, 0, 'Asia/Jakarta'),
                'clock_out_at' => Carbon::create(2027, 1, 1, 15, 0, 0, 'Asia/Jakarta'),
                'status' => 'on_time',
                'is_provisional_dp' => false,
            ]);
        }

        // Invoke protected syncAttendancesForHolidayAdded twice to verify bulk update + idempotency
        $controller = app(CompanySettingsController::class);
        $method = new ReflectionMethod($controller, 'syncAttendancesForHolidayAdded');
        $method->setAccessible(true);

        DB::flushQueryLog();
        DB::enableQueryLog();
        $method->invoke($controller, (int) $company->id, '2027-01-01', $admin);
        $firstRunQueries = count(DB::getQueryLog());
        DB::disableQueryLog();

        $this->assertSame(5, LeaveLedgerEntry::withoutGlobalScopes()->where('company_id', $company->id)->count());
        $this->assertSame(0, Attendance::withoutGlobalScopes()->where('company_id', $company->id)->where('is_provisional_dp', false)->count());
        $this->assertGreaterThan(0, $firstRunQueries);

        // Repeat invocation commits ZERO duplicates
        $method->invoke($controller, (int) $company->id, '2027-01-01', $admin);
        $this->assertSame(5, LeaveLedgerEntry::withoutGlobalScopes()->where('company_id', $company->id)->count());

        // Direct clamp check via attemptCommitFromAttendance
        $singleEmp = Employee::withoutGlobalScopes()->where('company_id', $company->id)->firstOrFail();
        $attClamp = Attendance::withoutGlobalScopes()->create([
            'company_id' => $company->id,
            'employee_id' => $singleEmp->id,
            'clock_in_at' => Carbon::create(2027, 1, 2, 7, 0, 0, 'Asia/Jakarta'),
            'clock_out_at' => Carbon::create(2027, 1, 2, 15, 0, 0, 'Asia/Jakarta'),
            'status' => 'on_time',
            'is_provisional_dp' => true,
        ]);
        $clampedEntry = $dpService->attemptCommitFromAttendance($attClamp, $admin, $veryLongPrecomputed);
        $this->assertSame(255, mb_strlen((string) $clampedEntry->notes, 'UTF-8'));
    }

    /**
     * SQA #4: Kontrak kode async verification map (request sequence guard, teardown, _leaflet_id,
     * error handling loadLeaflet, dan UI bebas bg-white/emoji).
     */
    public function test_sqa04_verification_map_async_race_guard_teardown_and_error_handling(): void
    {
        $blade = File::get(resource_path('views/attendance/verifications/index.blade.php'));

        $this->assertStringContainsString('mapRequestSeq', $blade);
        $this->assertStringContainsString('teardownLeafletMap()', $blade);
        $this->assertStringContainsString('mapInstance.remove()', $blade);
        $this->assertStringContainsString('mapContainer._leaflet_id', $blade);
        $this->assertStringContainsString('mapInstance.invalidateSize(', $blade);
        $this->assertStringNotContainsString('this.mapInstance', $blade);
        $this->assertStringContainsString('window.loadLeaflet()', $blade);
        $this->assertStringContainsString('this.mapLoadError = this.errNetwork', $blade);
        $this->assertStringContainsString('close-modal', $blade);
        $this->assertStringContainsString('pagehide', $blade);
        $this->assertStringNotContainsString('bg-white', $blade);
    }

    /**
     * SQA #5: Guard visibilitychange terhadap permission denied/unsupported,
     * reset flag loading pada ensureFreshGps(), dan keamanan koordinat perusahaan null.
     */
    public function test_sqa05_dashboard_visibilitychange_denied_guard_ensure_fresh_gps_reset_and_null_company_coords(): void
    {
        $dashboard = File::get(resource_path('views/dashboard.blade.php'));

        $this->assertStringContainsString("this.gpsState !== 'denied'", $dashboard);
        $this->assertStringContainsString("this.gpsPermissionState !== 'denied'", $dashboard);
        $this->assertStringContainsString("this.gpsState !== 'unsupported'", $dashboard);
        $this->assertStringContainsString('this.submitting = false;', $dashboard);
        $this->assertStringContainsString('this.submittingOutside = false;', $dashboard);
        $this->assertStringContainsString('Number.isFinite(v)', $dashboard);

        // Server geofence fallback when company latitude/longitude are null
        $company = new Company([
            'code' => 'NULL-GEO',
            'name' => 'Null Coords Hotel',
            'latitude' => null,
            'longitude' => null,
            'geofence_radius' => 100,
        ]);

        $eval = app(AttendanceGeofenceService::class)->validateGeofence(
            $company,
            AttendanceGeofenceService::DEFAULT_LATITUDE,
            AttendanceGeofenceService::DEFAULT_LONGITUDE,
            5.0
        );

        $this->assertTrue($eval['is_inside']);
        $this->assertSame(0, $eval['distance_meters']);
    }

    /**
     * SQA #6: Parser RFC 5545 mendukung TZID & UTC Z, menolak respons ICS > 2 MB tanpa menghapus data,
     * dan menghitung jendela tahun kabisat (2028-02-29 -> 2029-02-28).
     */
    public function test_sqa06_ics_datetime_tzid_utc_oversize_guard_and_leap_year_window(): void
    {
        $service = app(NationalHolidaySyncService::class);

        $ics = implode("\r\n", [
            'BEGIN:VCALENDAR',
            'VERSION:2.0',
            // TZID local datetime
            'BEGIN:VEVENT',
            'DTSTART;TZID=Asia/Jakarta:20270501T000000',
            'DTEND;TZID=Asia/Jakarta:20270502T000000',
            'SUMMARY:Labor Day TZID',
            'DESCRIPTION:Public holiday',
            'END:VEVENT',
            // UTC Z datetime (17:00 UTC on 2027-05-01 == 00:00 WIB on 2027-05-02)
            'BEGIN:VEVENT',
            'DTSTART:20270501T170000Z',
            'DTEND:20270502T170000Z',
            'SUMMARY:UTC Converted Holiday',
            'DESCRIPTION:Public holiday',
            'END:VEVENT',
            // Leap year boundary event on 2029-03-01 (OUTSIDE [2028-02-29, 2029-02-28])
            'BEGIN:VEVENT',
            'DTSTART;VALUE=DATE:20290301',
            'DTEND;VALUE=DATE:20290302',
            'SUMMARY:Outside Leap Window',
            'DESCRIPTION:Public holiday',
            'END:VEVENT',
            // Leap year boundary event on 2029-02-28 (INSIDE [2028-02-29, 2029-02-28])
            'BEGIN:VEVENT',
            'DTSTART;VALUE=DATE:20290228',
            'DTEND;VALUE=DATE:20290301',
            'SUMMARY:Last Day Leap Window',
            'DESCRIPTION:Public holiday',
            'END:VEVENT',
            'END:VCALENDAR',
        ]);

        $parsed = $service->parseIcs($ics, '2027-01-01', '2028-01-01', false, 'Asia/Jakarta');
        $this->assertSame([
            '2027-05-01' => 'Labor Day TZID',
            '2027-05-02' => 'UTC Converted Holiday',
        ], $parsed);

        // Leap year window test via sync()
        $company = Company::create([
            'code' => 'OAT-SQA-06',
            'name' => 'Leap Hotel',
            'latitude' => -7.9048250,
            'longitude' => 110.0572110,
            'geofence_radius' => 100,
            'geofence_radius_meters' => 100,
            'timezone' => 'Asia/Jakarta',
            'is_active' => true,
        ]);

        PublicHoliday::withoutGlobalScopes()->where('company_id', $company->id)->delete();
        PublicHoliday::withoutGlobalScopes()->create([
            'company_id' => $company->id,
            'holiday_date' => '2028-06-01',
            'name' => 'Keep On Oversize',
            'is_national' => true,
            'is_recurring' => false,
        ]);

        // Oversize ICS (> 2 MB) rejected without deleting existing rows
        $oversizeBody = "BEGIN:VCALENDAR\r\n" . str_repeat('X', NationalHolidaySyncService::MAX_ICS_BYTES + 10);
        Http::fake(['*' => Http::response($oversizeBody, 200)]);

        try {
            $service->sync($company, false, Carbon::create(2028, 2, 29, 8, 0, 0, 'Asia/Jakarta'));
            $this->fail('Expected oversize ICS response to throw RuntimeException.');
        } catch (RuntimeException $e) {
            $this->assertSame(__('company.holiday_sync_err_too_large'), $e->getMessage());
        }

        $this->assertDatabaseHas('public_holidays', [
            'company_id' => $company->id,
            'name' => 'Keep On Oversize',
        ]);

        // Valid sync on leap day 2028-02-29 ends on 2029-02-28 (no overflow to 2029-03-01)
        Http::swap(new \Illuminate\Http\Client\Factory());
        Http::fake(['*' => Http::response($ics, 200)]);

        $result = $service->sync($company, false, Carbon::create(2028, 2, 29, 8, 0, 0, 'Asia/Jakarta'));
        $this->assertSame('2028-02-29', $result['window_start']);
        $this->assertSame('2029-02-28', $result['window_end']);
        $this->assertDatabaseHas('public_holidays', ['company_id' => $company->id, 'name' => 'Last Day Leap Window']);
        $this->assertDatabaseMissing('public_holidays', ['company_id' => $company->id, 'name' => 'Outside Leap Window']);
    }

    /**
     * SQA #7: Paritas middleware leaves.balance-breakdown vs leave.index,
     * tampilan available_balance negatif, dan batas tepat expires_at == today (days_until_expiry === 0).
     */
    public function test_sqa07_route_middleware_parity_negative_available_balance_and_exact_expiry_today(): void
    {
        $leaveIndexRoute = Route::getRoutes()->getByName('leave.index');
        $breakdownRoute = Route::getRoutes()->getByName('leaves.balance-breakdown');

        $this->assertNotNull($leaveIndexRoute);
        $this->assertNotNull($breakdownRoute);
        $this->assertSame($leaveIndexRoute->gatherMiddleware(), $breakdownRoute->gatherMiddleware());

        $this->seed(LeaveTypeSeeder::class);
        Carbon::setTestNow(Carbon::create(2027, 1, 1, 10, 0, 0, 'Asia/Jakarta'));

        $company = Company::create([
            'code' => 'OAT-SQA-07',
            'name' => 'Expiry Boundary Hotel',
            'latitude' => -7.9048250,
            'longitude' => 110.0572110,
            'geofence_radius' => 100,
            'geofence_radius_meters' => 100,
            'timezone' => 'Asia/Jakarta',
            'is_active' => true,
        ]);

        $dept = Department::withoutGlobalScopes()->create([
            'company_id' => $company->id,
            'code' => 'FO',
            'name' => 'Front Office',
            'is_operational' => true,
            'min_staff_per_shift' => 1,
            'is_executive_oversight' => false,
        ]);

        $user = User::create([
            'company_id' => $company->id,
            'name' => 'Boundary User',
            'username' => 'boundary_sqa07',
            'email' => 'boundary.sqa07@oatcake.test',
            'password' => Hash::make('Password123!'),
            'role' => 'user',
            'is_active' => true,
            'locale' => 'id',
        ]);

        $emp = Employee::withoutGlobalScopes()->create([
            'company_id' => $company->id,
            'user_id' => $user->id,
            'department_id' => $dept->id,
            'position' => 'Agent',
            'join_date' => '2025-01-01',
            'status' => 'active',
        ]);

        $dpType = LeaveType::findByCode('DP', $company->id);
        app(LeaveLedgerService::class)->recordCredit($emp, $dpType, 2, [
            'expires_at' => '2027-01-01',
            'notes' => 'Expires Exact Today',
        ]);

        LeaveRequest::withoutGlobalScopes()->create([
            'company_id' => $company->id,
            'employee_id' => $emp->id,
            'leave_type_id' => $dpType->id,
            'start_date' => '2027-01-10',
            'end_date' => '2027-01-14',
            'total_days' => 5,
            'reason' => 'Over-requested pending',
            'status' => LeaveRequest::STATUS_PENDING_MANAGER,
        ]);

        $this->actingAs($user)
            ->getJson(route('leaves.balance-breakdown', $dpType))
            ->assertOk()
            ->assertJsonPath('active_balance', 2)
            ->assertJsonPath('pending_balance', 5)
            ->assertJsonPath('available_balance', -3)
            ->assertJsonPath('lots.0.days_until_expiry', 0)
            ->assertJsonPath('lots.0.is_expiring_soon', true);

        $html = $this->actingAs($user)->get(route('leave.index'))->assertOk()->getContent();
        $this->assertStringContainsString('border-red-500/30 bg-red-500/10', $html);
        $this->assertStringContainsString('-3', $html);
        $this->assertStringContainsString('Kadaluarsa hari ini', $html);
    }

    /**
     * SQA #8: Guard validasi koordinat/radius ekstrem pada geofence-map.js &
     * pelestarian tab/pencarian pada paginasi holidays_page.
     */
    public function test_sqa08_geofence_map_invalid_input_guards_and_company_pagination_tab_search_preservation(): void
    {
        $mapJs = File::get(resource_path('js/geofence-map.js'));

        $this->assertStringContainsString('isValidLatLng(', $mapJs);
        $this->assertStringContainsString('normalizeLatLng(', $mapJs);
        $this->assertStringContainsString('clampRadius(', $mapJs);
        $this->assertStringContainsString('bounds.isValid()', $mapJs);
        $this->assertStringContainsString('catch (e)', $mapJs);

        $company = Company::create([
            'code' => 'OAT-SQA-08',
            'name' => 'Search Pagination Hotel',
            'latitude' => -7.9048250,
            'longitude' => 110.0572110,
            'geofence_radius' => 100,
            'geofence_radius_meters' => 100,
            'timezone' => 'Asia/Jakarta',
            'is_active' => true,
        ]);

        $admin = User::create([
            'company_id' => $company->id,
            'name' => 'Admin SQA08',
            'username' => 'admin_sqa08',
            'email' => 'admin.sqa08@oatcake.test',
            'password' => Hash::make('Password123!'),
            'role' => 'admin_hr',
            'is_active' => true,
            'locale' => 'id',
        ]);

        PublicHoliday::withoutGlobalScopes()->where('company_id', $company->id)->delete();
        for ($i = 1; $i <= 12; $i++) {
            PublicHoliday::withoutGlobalScopes()->create([
                'company_id' => $company->id,
                'holiday_date' => sprintf('2027-03-%02d', $i),
                'name' => sprintf('Searchable Holiday %02d', $i),
                'is_national' => true,
                'is_recurring' => false,
            ]);
        }

        $html = $this->actingAs($admin)
            ->get(route('settings.company', ['tab' => 'holidays', 'holidays_page' => 2]))
            ->assertOk()
            ->getContent();

        $this->assertStringContainsString('id="company-settings-search"', $html);
        $this->assertStringContainsString("activeCategory: 'holidays'", $html);
        $this->assertStringContainsString('tab=holidays', $html);
        $this->assertStringContainsString('holidays_page=1', $html);
    }
}
