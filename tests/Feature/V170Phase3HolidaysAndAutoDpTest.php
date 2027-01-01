<?php

namespace Tests\Feature;

use App\Models\Attendance;
use App\Models\Company;
use App\Models\Department;
use App\Models\Employee;
use App\Models\LeaveLedgerEntry;
use App\Models\PublicHoliday;
use App\Models\Shift;
use App\Models\User;
use App\Services\DpCommitService;
use App\Services\LeaveLedgerService;
use App\Services\NationalHolidaySyncService;
use Carbon\Carbon;
use Database\Seeders\LeaveTypeSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class V170Phase3HolidaysAndAutoDpTest extends TestCase
{
    use RefreshDatabase;

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    /**
     * @return array{
     *     companyA: Company,
     *     companyB: Company,
     *     adminA: User,
     *     superUserA: User,
     *     managerA: User,
     *     staffUserA: User,
     *     staffEmpA: Employee,
     *     deptA: Department,
     *     shiftA: Shift
     * }
     */
    protected function createFixture(): array
    {
        $this->seed(LeaveTypeSeeder::class);

        $companyA = Company::create([
            'code' => 'OAT-V170-P3A',
            'name' => 'Oatcake Holiday Alpha Hotel',
            'latitude' => -7.9048250,
            'longitude' => 110.0572110,
            'geofence_radius' => 100,
            'geofence_radius_meters' => 100,
            'timezone' => 'Asia/Jakarta',
            'is_active' => true,
        ]);

        $companyB = Company::create([
            'code' => 'OAT-V170-P3B',
            'name' => 'Oatcake Holiday Beta Hotel',
            'latitude' => -7.9048250,
            'longitude' => 110.0572110,
            'geofence_radius' => 100,
            'geofence_radius_meters' => 100,
            'timezone' => 'Asia/Jakarta',
            'is_active' => true,
        ]);

        $deptA = Department::withoutGlobalScopes()->create([
            'company_id' => $companyA->id,
            'code' => 'FO',
            'name' => 'Front Office',
            'is_operational' => true,
            'min_staff_per_shift' => 1,
            'is_executive_oversight' => false,
        ]);

        $shiftA = Shift::withoutGlobalScopes()->create([
            'company_id' => $companyA->id,
            'code' => 'MO',
            'name' => 'Morning',
            'start_time' => '07:00:00',
            'end_time' => '15:00:00',
            'cross_day' => false,
            'grace_period_minutes' => 15,
            'color_badge' => '#3B82F6',
            'is_active' => true,
            'is_auto_assignable' => true,
        ]);

        $adminA = User::create([
            'company_id' => $companyA->id,
            'name' => 'Admin Alpha',
            'username' => 'admin_v170_p3',
            'email' => 'admin.p3@oatcake.test',
            'password' => Hash::make('Password123!'),
            'role' => 'admin_hr',
            'is_active' => true,
            'locale' => 'id',
        ]);

        $superUserA = User::create([
            'company_id' => $companyA->id,
            'name' => 'Super User Alpha',
            'username' => 'su_v170_p3',
            'email' => 'su.p3@oatcake.test',
            'password' => Hash::make('Password123!'),
            'role' => 'super_user',
            'is_active' => true,
            'locale' => 'id',
        ]);

        $managerA = User::create([
            'company_id' => $companyA->id,
            'name' => 'Manager Alpha',
            'username' => 'mgr_v170_p3',
            'email' => 'mgr.p3@oatcake.test',
            'password' => Hash::make('Password123!'),
            'role' => 'manager',
            'is_active' => true,
            'locale' => 'id',
        ]);

        $staffUserA = User::create([
            'company_id' => $companyA->id,
            'name' => 'Staff Alpha',
            'username' => 'staff_v170_p3',
            'email' => 'staff.p3@oatcake.test',
            'password' => Hash::make('Password123!'),
            'role' => 'user',
            'is_active' => true,
            'locale' => 'id',
        ]);

        $staffEmpA = Employee::withoutGlobalScopes()->create([
            'company_id' => $companyA->id,
            'user_id' => $staffUserA->id,
            'department_id' => $deptA->id,
            'position' => 'Guest Service Agent',
            'join_date' => '2025-01-10',
            'status' => 'active',
        ]);

        return compact(
            'companyA',
            'companyB',
            'adminA',
            'superUserA',
            'managerA',
            'staffUserA',
            'staffEmpA',
            'deptA',
            'shiftA'
        );
    }

    protected function sampleGoogleIcs(): string
    {
        return implode("\r\n", [
            'BEGIN:VCALENDAR',
            'VERSION:2.0',
            'PRODID:-//Google Inc//Google Calendar 70.9054//EN',
            // Past holiday (before 2027-01-01) -> must be ignored
            'BEGIN:VEVENT',
            'DTSTART;VALUE=DATE:20261225',
            'DTEND;VALUE=DATE:20261226',
            'SUMMARY:Christmas Day',
            'DESCRIPTION:Public holiday',
            'END:VEVENT',
            // In window: single day with folded SUMMARY & escaped comma/semicolon
            'BEGIN:VEVENT',
            'DTSTART;VALUE=DATE:20270101',
            'DTEND;VALUE=DATE:20270102',
            'SUMMARY:New Year\'s Day\,',
            '  First Day',
            'DESCRIPTION:Public holiday\; Official national',
            '  day off',
            'END:VEVENT',
            // In window: multi-day exclusive DTEND (2 days: 2027-03-10 & 2027-03-11)
            'BEGIN:VEVENT',
            'DTSTART;VALUE=DATE:20270310',
            'DTEND;VALUE=DATE:20270312',
            'SUMMARY:Eid al-Fitr',
            'DESCRIPTION:Public holiday',
            'END:VEVENT',
            // Observance (Kartini Day) -> ALWAYS excluded
            'BEGIN:VEVENT',
            'DTSTART;VALUE=DATE:20270421',
            'DTEND;VALUE=DATE:20270422',
            'SUMMARY:Kartini Day',
            'DESCRIPTION:Observance',
            'END:VEVENT',
            // Observance (Mother's Day) -> ALWAYS excluded
            'BEGIN:VEVENT',
            'DTSTART;VALUE=DATE:20271222',
            'DTEND;VALUE=DATE:20271223',
            'SUMMARY:Mother\'s Day',
            'DESCRIPTION:Observance',
            'END:VEVENT',
            // Joint Leave -> only when include_joint_leave = true
            'BEGIN:VEVENT',
            'DTSTART;VALUE=DATE:20270312',
            'DTEND;VALUE=DATE:20270313',
            'SUMMARY:Eid al-Fitr Joint Holiday',
            'DESCRIPTION:Public holiday\nCuti Bersama',
            'END:VEVENT',
            // Duplicate valid holiday on same date as Christmas 2027-12-25 -> merged cleanly with " / "
            'BEGIN:VEVENT',
            'DTSTART;VALUE=DATE:20271225',
            'DTEND;VALUE=DATE:20271226',
            'SUMMARY:Christmas',
            'DESCRIPTION:Public holiday',
            'END:VEVENT',
            'BEGIN:VEVENT',
            'DTSTART;VALUE=DATE:20271225',
            'DTEND;VALUE=DATE:20271226',
            'SUMMARY:Nativity Feast',
            'DESCRIPTION:National holiday',
            'END:VEVENT',
            // Cancelled event -> excluded
            'BEGIN:VEVENT',
            'DTSTART;VALUE=DATE:20270817',
            'DTEND;VALUE=DATE:20270818',
            'SUMMARY:Cancelled Holiday',
            'DESCRIPTION:Public holiday',
            'STATUS:CANCELLED',
            'END:VEVENT',
            // Beyond +1 year window (2028-01-02 > 2028-01-01) -> excluded
            'BEGIN:VEVENT',
            'DTSTART;VALUE=DATE:20280102',
            'DTEND;VALUE=DATE:20280103',
            'SUMMARY:Too Far Future Holiday',
            'DESCRIPTION:Public holiday',
            'END:VEVENT',
            'END:VCALENDAR',
        ]);
    }

    /**
     * 1. Parser RFC 5545 & Klasifikasi Feed Google ICS:
     *    unfolding, unescaping, DTEND eksklusif multi-hari, anti-observance,
     *    toggle joint leave, dan batas ketat [today, today + 1 year].
     */
    public function test_rfc5545_parser_handles_unfolding_unescaping_multiday_observance_and_joint_leave(): void
    {
        $service = app(NationalHolidaySyncService::class);
        $ics = $this->sampleGoogleIcs();

        // Default: include_joint_leave = false
        $withoutJoint = $service->parseIcs($ics, '2027-01-01', '2028-01-01', false);

        $this->assertSame([
            '2027-01-01' => "New Year's Day, First Day",
            '2027-03-10' => 'Eid al-Fitr',
            '2027-03-11' => 'Eid al-Fitr',
            '2027-12-25' => 'Christmas / Nativity Feast',
        ], $withoutJoint);

        $this->assertArrayNotHasKey('2026-12-25', $withoutJoint);
        $this->assertArrayNotHasKey('2027-04-21', $withoutJoint); // Kartini Day (Observance)
        $this->assertArrayNotHasKey('2027-12-22', $withoutJoint); // Mother's Day (Observance)
        $this->assertArrayNotHasKey('2027-03-12', $withoutJoint); // Joint Leave excluded
        $this->assertArrayNotHasKey('2027-08-17', $withoutJoint); // Cancelled
        $this->assertArrayNotHasKey('2028-01-02', $withoutJoint); // Beyond +1 year

        // With include_joint_leave = true
        $withJoint = $service->parseIcs($ics, '2027-01-01', '2028-01-01', true);
        $this->assertArrayHasKey('2027-03-12', $withJoint);
        $this->assertSame('Eid al-Fitr Joint Holiday', $withJoint['2027-03-12']);
        $this->assertArrayNotHasKey('2027-04-21', $withJoint); // Observance STILL excluded
        $this->assertArrayNotHasKey('2027-12-22', $withJoint);
    }

    /**
     * 2. Endpoint sinkronisasi: RBAC, isolasi tenant & special event,
     *    penjaga kolisi tanggal, dan atomisitas fetch-first tanpa kehilangan data.
     */
    public function test_sync_endpoint_enforces_rbac_preserves_past_and_special_events_and_is_atomic_on_failure(): void
    {
        Carbon::setTestNow(Carbon::create(2027, 1, 1, 9, 0, 0, 'Asia/Jakarta'));
        $fixture = $this->createFixture();

        // Clear any auto-seeded default holidays so test assertions reflect exact seeded scenarios
        PublicHoliday::withoutGlobalScopes()
            ->whereIn('company_id', [$fixture['companyA']->id, $fixture['companyB']->id])
            ->delete();

        // Seed past national holiday (< today), current-window old national holiday,
        // special event colliding with 2027-03-10, special event in past, and Company B holiday
        PublicHoliday::withoutGlobalScopes()->create([
            'company_id' => $fixture['companyA']->id,
            'holiday_date' => '2026-08-17',
            'name' => 'Past Independence Day',
            'is_national' => true,
            'is_recurring' => false,
        ]);
        PublicHoliday::withoutGlobalScopes()->create([
            'company_id' => $fixture['companyA']->id,
            'holiday_date' => '2027-05-01',
            'name' => 'Old Future National Holiday',
            'is_national' => true,
            'is_recurring' => false,
        ]);
        PublicHoliday::withoutGlobalScopes()->create([
            'company_id' => $fixture['companyA']->id,
            'holiday_date' => '2027-03-10',
            'name' => 'Hotel Anniversary Gala',
            'is_national' => false,
            'is_recurring' => false,
        ]);
        PublicHoliday::withoutGlobalScopes()->create([
            'company_id' => $fixture['companyA']->id,
            'holiday_date' => '2026-10-10',
            'name' => 'Past Special Event',
            'is_national' => false,
            'is_recurring' => false,
        ]);
        PublicHoliday::withoutGlobalScopes()->create([
            'company_id' => $fixture['companyB']->id,
            'holiday_date' => '2027-05-01',
            'name' => 'Beta National Holiday',
            'is_national' => true,
            'is_recurring' => false,
        ]);

        // RBAC: user & manager forbidden (403)
        Http::fake([
            '*' => Http::response($this->sampleGoogleIcs(), 200, ['Content-Type' => 'text/calendar']),
        ]);

        $this->actingAs($fixture['staffUserA'])
            ->postJson(route('settings.company.holidays.sync'))
            ->assertForbidden();

        $this->actingAs($fixture['managerA'])
            ->postJson(route('settings.company.holidays.sync'))
            ->assertForbidden();

        // Failure case 1: HTTP 500 -> zero data loss
        Http::swap(new \Illuminate\Http\Client\Factory());
        Http::fake(['*' => Http::response('Server Error', 500)]);

        $this->actingAs($fixture['adminA'])
            ->post(route('settings.company.holidays.sync'))
            ->assertRedirect(route('settings.company', ['tab' => 'holidays']))
            ->assertSessionHas('error');

        $this->assertDatabaseHas('public_holidays', [
            'company_id' => $fixture['companyA']->id,
            'holiday_date' => '2027-05-01',
            'name' => 'Old Future National Holiday',
        ]);

        // Failure case 2: Network timeout / connection exception -> zero data loss
        Http::swap(new \Illuminate\Http\Client\Factory());
        Http::fake(['*' => fn () => throw new ConnectionException('Connection timed out')]);

        $this->actingAs($fixture['adminA'])
            ->postJson(route('settings.company.holidays.sync'))
            ->assertStatus(422)
            ->assertJsonPath('success', false);

        $this->assertDatabaseHas('public_holidays', [
            'company_id' => $fixture['companyA']->id,
            'holiday_date' => '2027-05-01',
        ]);

        // Failure case 3: Invalid ICS / empty window -> zero data loss
        Http::swap(new \Illuminate\Http\Client\Factory());
        Http::fake(['*' => Http::response("BEGIN:VCALENDAR\r\nVERSION:2.0\r\nEND:VCALENDAR", 200)]);

        $this->actingAs($fixture['adminA'])
            ->postJson(route('settings.company.holidays.sync'))
            ->assertStatus(422)
            ->assertJsonPath('success', false);

        $this->assertDatabaseHas('public_holidays', [
            'company_id' => $fixture['companyA']->id,
            'holiday_date' => '2027-05-01',
        ]);

        // Successful sync with include_joint_leave = true (via super_user)
        Http::swap(new \Illuminate\Http\Client\Factory());
        Http::fake(['*' => Http::response($this->sampleGoogleIcs(), 200, ['Content-Type' => 'text/calendar'])]);

        $syncRes = $this->actingAs($fixture['superUserA'])
            ->postJson(route('settings.company.holidays.sync'), [
                'include_joint_leave' => true,
            ]);

        $syncRes->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('summary.deleted_count', 1)
            ->assertJsonPath('summary.skipped_collisions', 1)
            ->assertJsonPath('summary.inserted_count', 4); // 2027-01-01, 2027-03-11, 2027-03-12, 2027-12-25 (2027-03-10 skipped!)

        // Old future national holiday replaced
        $this->assertDatabaseMissing('public_holidays', [
            'company_id' => $fixture['companyA']->id,
            'name' => 'Old Future National Holiday',
        ]);

        // Past national holiday untouched
        $this->assertDatabaseHas('public_holidays', [
            'company_id' => $fixture['companyA']->id,
            'name' => 'Past Independence Day',
            'is_national' => true,
        ]);

        // Colliding Company Special Event untouched (NOT overwritten!)
        $this->assertDatabaseHas('public_holidays', [
            'company_id' => $fixture['companyA']->id,
            'name' => 'Hotel Anniversary Gala',
            'is_national' => false,
        ]);

        // Past special event untouched
        $this->assertDatabaseHas('public_holidays', [
            'company_id' => $fixture['companyA']->id,
            'name' => 'Past Special Event',
            'is_national' => false,
        ]);

        // Company B completely untouched
        $this->assertDatabaseHas('public_holidays', [
            'company_id' => $fixture['companyB']->id,
            'name' => 'Beta National Holiday',
            'is_national' => true,
        ]);

        // Synced holidays present, Observance excluded
        $this->assertDatabaseHas('public_holidays', [
            'company_id' => $fixture['companyA']->id,
            'name' => 'Eid al-Fitr Joint Holiday',
            'is_national' => true,
        ]);
        $this->assertDatabaseMissing('public_holidays', [
            'company_id' => $fixture['companyA']->id,
            'name' => 'Kartini Day',
        ]);

        // Summary audit log recorded
        $this->assertDatabaseHas('audit_logs', [
            'company_id' => $fixture['companyA']->id,
            'event_type' => 'synced',
            'auditable_type' => 'company',
            'auditable_id' => $fixture['companyA']->id,
        ]);
    }

    /**
     * 3. Paginasi 10 baris per halaman, persistensi tab holidays,
     *    checkbox joint leave default unchecked, modal konfirmasi, bebas bg-white & emoji.
     */
    public function test_holidays_table_paginates_ten_per_page_persists_tab_and_renders_sync_modal_cleanly(): void
    {
        $fixture = $this->createFixture();

        for ($i = 1; $i <= 15; $i++) {
            PublicHoliday::withoutGlobalScopes()->create([
                'company_id' => $fixture['companyA']->id,
                'holiday_date' => sprintf('2027-01-%02d', $i),
                'name' => sprintf('Sample Holiday #%02d', $i),
                'is_national' => true,
                'is_recurring' => false,
            ]);
        }

        // Page 1 shows 10 newest (15 down to 06)
        $page1 = $this->actingAs($fixture['adminA'])
            ->get(route('settings.company', ['tab' => 'holidays', 'holidays_page' => 1]))
            ->assertOk()
            ->getContent();

        $this->assertStringContainsString('Sample Holiday #15', $page1);
        $this->assertStringContainsString('Sample Holiday #06', $page1);
        $this->assertStringNotContainsString('Sample Holiday #05', $page1);
        $this->assertStringContainsString('holidays_page=2', $page1);
        $this->assertStringContainsString('tab=holidays', $page1);
        $this->assertStringContainsString("activeCategory: 'holidays'", $page1);
        $this->assertStringContainsString('includeJointLeave: false', $page1);
        $this->assertStringContainsString('sync-holidays-confirm-modal', $page1);
        $this->assertStringContainsString('Sinkronkan Libur Nasional', $page1);
        $this->assertStringContainsString('Sertakan Cuti Bersama', $page1);

        // Ensure holidays section has zero raw bg-white and zero raw Unicode emojis
        $startPos = strpos($page1, 'id="company-holidays-section"');
        $this->assertNotFalse($startPos);
        $endPos = strpos($page1, 'id="company-tags-section"', $startPos);
        $holidaysHtml = $endPos !== false
            ? substr($page1, $startPos, $endPos - $startPos)
            : substr($page1, $startPos);

        $this->assertSame(
            0,
            preg_match('/\bbg-white(?![\/\w-])/', $holidaysHtml),
            'Holidays section must not contain raw bg-white classes.'
        );
        $emojiRegex = '/[\x{1F300}-\x{1FAFF}\x{2600}-\x{27BF}\x{2300}-\x{23FF}\x{2B00}-\x{2BFF}]/u';
        $this->assertSame(
            0,
            preg_match($emojiRegex, $holidaysHtml),
            'Holidays section must not contain raw Unicode emojis.'
        );

        // Page 2 shows remaining 5 (05 down to 01) and auto-selects holidays tab even without explicit tab param
        $page2 = $this->actingAs($fixture['adminA'])
            ->get(route('settings.company', ['holidays_page' => 2]))
            ->assertOk()
            ->getContent();

        $this->assertStringContainsString('Sample Holiday #05', $page2);
        $this->assertStringContainsString('Sample Holiday #01', $page2);
        $this->assertStringNotContainsString('Sample Holiday #06', $page2);
        $this->assertStringContainsString("activeCategory: 'holidays'", $page2);
    }

    /**
     * 4. Keterangan Auto DP ringkas ('Auto DP - {Nama Hari Libur}'),
     *    fallback 'Auto DP', dan idempotensi anti-duplikasi terhadap format lama maupun baru.
     */
    public function test_auto_dp_uses_concise_holiday_name_description_and_prevents_duplicates_across_legacy_and_new_entries(): void
    {
        $fixture = $this->createFixture();
        $dpService = app(DpCommitService::class);
        $ledgerService = app(LeaveLedgerService::class);

        // Holiday 1: Christmas
        PublicHoliday::withoutGlobalScopes()->create([
            'company_id' => $fixture['companyA']->id,
            'holiday_date' => '2027-12-25',
            'name' => 'Christmas',
            'is_national' => true,
            'is_recurring' => false,
        ]);

        // Holiday 2: New Year's Day
        PublicHoliday::withoutGlobalScopes()->create([
            'company_id' => $fixture['companyA']->id,
            'holiday_date' => '2027-01-01',
            'name' => "New Year's Day",
            'is_national' => true,
            'is_recurring' => false,
        ]);

        $christmasAtt = Attendance::withoutGlobalScopes()->create([
            'company_id' => $fixture['companyA']->id,
            'employee_id' => $fixture['staffEmpA']->id,
            'clock_in_at' => Carbon::create(2027, 12, 25, 7, 0, 0, 'Asia/Jakarta'),
            'clock_out_at' => Carbon::create(2027, 12, 25, 15, 0, 0, 'Asia/Jakarta'),
            'status' => 'on_time',
            'is_provisional_dp' => true,
        ]);

        $entry1 = $dpService->attemptCommitFromAttendance($christmasAtt, $fixture['adminA']);
        $this->assertNotNull($entry1);
        $this->assertSame('Auto DP - Christmas', $entry1->notes);

        // Re-running on same attendance produces no duplicate
        $this->assertNull($dpService->attemptCommitFromAttendance($christmasAtt->fresh(), $fixture['adminA']));
        $this->assertSame(1, LeaveLedgerEntry::withoutGlobalScopes()->where('reference_id', $christmasAtt->id)->count());

        // New Year's Day formatting
        $newYearAtt = Attendance::withoutGlobalScopes()->create([
            'company_id' => $fixture['companyA']->id,
            'employee_id' => $fixture['staffEmpA']->id,
            'clock_in_at' => Carbon::create(2027, 1, 1, 7, 0, 0, 'Asia/Jakarta'),
            'clock_out_at' => Carbon::create(2027, 1, 1, 15, 0, 0, 'Asia/Jakarta'),
            'status' => 'on_time',
            'is_provisional_dp' => true,
        ]);

        $entry2 = $dpService->attemptCommitFromAttendance($newYearAtt, $fixture['adminA']);
        $this->assertNotNull($entry2);
        $this->assertSame("Auto DP - New Year's Day", $entry2->notes);

        // Fallback when holiday record is absent
        $this->assertSame(
            'Auto DP',
            $dpService->buildAutoDpNotes((int) $fixture['companyA']->id, Carbon::create(2027, 6, 15, 8, 0, 0, 'Asia/Jakarta'))
        );

        // Structural idempotency against a pre-v1.7.0 legacy ledger entry even if attendance flags were cleared
        $legacyAtt = Attendance::withoutGlobalScopes()->create([
            'company_id' => $fixture['companyA']->id,
            'employee_id' => $fixture['staffEmpA']->id,
            'clock_in_at' => Carbon::create(2027, 12, 25, 15, 0, 0, 'Asia/Jakarta'),
            'clock_out_at' => Carbon::create(2027, 12, 25, 23, 0, 0, 'Asia/Jakarta'),
            'status' => 'on_time',
            'is_provisional_dp' => true,
            'dp_committed_at' => null,
            'dp_ledger_entry_id' => null,
        ]);

        $legacyEntry = $ledgerService->recordCredit($fixture['staffEmpA'], 'DP', 1, [
            'reference_type' => 'attendance',
            'reference_id' => $legacyAtt->id,
            'notes' => 'Two-Phase DP Commit from public holiday attendance #' . $legacyAtt->id,
            'created_by' => $fixture['adminA']->id,
        ]);

        $reattempted = $dpService->attemptCommitFromAttendance($legacyAtt, $fixture['adminA']);
        $this->assertNotNull($reattempted);
        $this->assertSame($legacyEntry->id, $reattempted->id);
        $this->assertSame(
            1,
            LeaveLedgerEntry::withoutGlobalScopes()
                ->where('reference_type', 'attendance')
                ->where('reference_id', $legacyAtt->id)
                ->count()
        );
    }
}
