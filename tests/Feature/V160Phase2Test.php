<?php

namespace Tests\Feature;

use App\Models\Attendance;
use App\Models\Company;
use App\Models\Department;
use App\Models\Employee;
use App\Models\LeaveRequest;
use App\Models\LeaveType;
use App\Models\Shift;
use App\Models\Tag;
use App\Models\User;
use App\Models\WorkSchedule;
use App\Services\AttendanceExportService;
use Carbon\Carbon;
use Database\Seeders\CompanySeeder;
use Database\Seeders\LeaveTypeSeeder;
use Database\Seeders\NovotelOrganizationSeeder;
use Database\Seeders\NovotelShiftSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Tests\TestCase;

class V160Phase2Test extends TestCase
{
    use RefreshDatabase;

    protected Company $company;
    protected Department $foDept;
    protected Department $hkDept;
    protected Shift $shiftMo;
    protected LeaveType $dpType;
    protected LeaveType $alType;
    protected User $adminUser;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed([
            CompanySeeder::class,
            NovotelOrganizationSeeder::class,
            NovotelShiftSeeder::class,
            LeaveTypeSeeder::class,
        ]);

        $this->company = Company::where('code', 'NOVOTEL-YIA')->firstOrFail();
        $this->foDept = Department::withoutGlobalScopes()
            ->where('company_id', $this->company->id)
            ->where('code', 'FO')
            ->firstOrFail();
        $this->hkDept = Department::withoutGlobalScopes()
            ->where('company_id', $this->company->id)
            ->where('code', 'HK')
            ->firstOrFail();
        $this->shiftMo = Shift::withoutGlobalScopes()
            ->where('company_id', $this->company->id)
            ->where('code', 'MO')
            ->firstOrFail();

        $this->dpType = LeaveType::findByCode('DP', $this->company->id);
        $this->alType = LeaveType::findByCode('AL', $this->company->id);

        $this->adminUser = $this->createUser('hr.v160p2', 'Admin HR', 'admin_hr');
    }

    public function test_attendance_history_renders_export_modal_with_semantic_tokens_and_unchecked_defaults(): void
    {
        foreach (['id', 'en'] as $locale) {
            $this->adminUser->update(['locale' => $locale]);
            app()->setLocale($locale);

            $html = $this->actingAs($this->adminUser)
                ->get(route('attendance.index'))
                ->assertOk()
                ->getContent();

            $this->assertStringContainsString('id="btn-open-attendance-export"', $html);
            $this->assertStringContainsString('attendance-export-modal', $html);
            $this->assertStringContainsString(__('attendance.btn_export'), $html);
            $this->assertStringContainsString('name="export_format"', $html);
            $this->assertStringContainsString('value="csv"', $html);
            $this->assertStringContainsString('value="pdf"', $html);
            $this->assertStringContainsString('id="export_include_day_off"', $html);
            $this->assertStringContainsString('id="export_include_leave"', $html);
            $this->assertStringContainsString("format: 'csv'", $html);
            $this->assertStringContainsString('includeDayOff: false', $html);
            $this->assertStringContainsString('includeLeave: false', $html);

            // Checkboxes must NOT be pre-checked in HTML
            $this->assertDoesNotMatchRegularExpression('/id="export_include_day_off"[^>]*checked/i', $html);
            $this->assertDoesNotMatchRegularExpression('/id="export_include_leave"[^>]*checked/i', $html);

            // Semantic UI compliance: zero raw bg-white, zero raw emoji
            $this->assertStringNotContainsString('bg-white', $html);
            $this->assertDoesNotMatchRegularExpression('/[\x{1F300}-\x{1FAFF}]/u', $html);
        }
    }

    public function test_default_export_includes_only_actual_attendances(): void
    {
        $emp = $this->createEmployee($this->createUser('andi.default', 'Andi Default', 'user'), $this->foDept, 'GSA');

        $moSched = WorkSchedule::withoutGlobalScopes()->create([
            'company_id' => $this->company->id,
            'employee_id' => $emp->id,
            'shift_id' => $this->shiftMo->id,
            'schedule_date' => '2026-12-05',
            'status' => 'published',
        ]);

        Attendance::withoutGlobalScopes()->create([
            'company_id' => $this->company->id,
            'employee_id' => $emp->id,
            'work_schedule_id' => $moSched->id,
            'clock_in_at' => Carbon::create(2026, 12, 5, 7, 0, 0, 'Asia/Jakarta'),
            'clock_out_at' => Carbon::create(2026, 12, 5, 15, 0, 0, 'Asia/Jakarta'),
            'status' => 'on_time',
            'late_minutes' => 0,
            'early_leave_minutes' => 0,
        ]);

        // Weekly day off & approved leave in the same range MUST NOT appear by default
        WorkSchedule::withoutGlobalScopes()->create([
            'company_id' => $this->company->id,
            'employee_id' => $emp->id,
            'shift_id' => null,
            'schedule_date' => '2026-12-06',
            'status' => 'published',
        ]);
        $this->createApprovedLeave($emp, $this->dpType, '2026-12-07', '2026-12-07', 'Urusan keluarga');

        $resp = $this->actingAs($this->adminUser)->get(route('attendance.export', [
            'date_from' => '2026-12-01',
            'date_to' => '2026-12-10',
        ]))->assertOk();

        $rows = $this->parseCsvRows($resp->streamedContent());
        $this->assertCount(2, $rows); // header + 1 attendance row
        $this->assertSame('2026-12-05', $rows[1][3]);
        $this->assertSame('Tepat Waktu', $rows[1][9]);
    }

    public function test_include_day_off_only_merges_builtin_and_legacy_off_without_duplicates_or_notes(): void
    {
        app()->setLocale('id');
        $emp = $this->createEmployee($this->createUser('budi.off', 'Budi Off', 'user'), $this->foDept, 'GSA');

        $legacyOffShift = Shift::withoutGlobalScopes()->create([
            'company_id' => $this->company->id,
            'code' => 'OFF',
            'name' => 'Day Off',
            'start_time' => '00:00:00',
            'end_time' => '00:00:00',
            'is_active' => true,
        ]);

        // Built-in OFF (shift_id = null)
        WorkSchedule::withoutGlobalScopes()->create([
            'company_id' => $this->company->id,
            'employee_id' => $emp->id,
            'shift_id' => null,
            'schedule_date' => '2026-12-06',
            'status' => 'published',
            'notes' => 'Catatan internal tidak boleh tampil',
        ]);

        // Legacy OFF shift with 2 split rows on the same date (must deduplicate to 1 row)
        for ($i = 0; $i < 2; $i++) {
            WorkSchedule::withoutGlobalScopes()->create([
                'company_id' => $this->company->id,
                'employee_id' => $emp->id,
                'shift_id' => $legacyOffShift->id,
                'schedule_date' => '2026-12-07',
                'status' => 'published',
            ]);
        }

        // Approved leave (MUST NOT appear when only include_day_off=1)
        $this->createApprovedLeave($emp, $this->dpType, '2026-12-08', '2026-12-08', 'Keperluan pribadi');

        $resp = $this->actingAs($this->adminUser)->get(route('attendance.export', [
            'date_from' => '2026-12-05',
            'date_to' => '2026-12-10',
            'include_day_off' => '1',
            'include_leave' => '0',
        ]))->assertOk();

        $rows = $this->parseCsvRows($resp->streamedContent());
        $this->assertCount(3, $rows); // header + 2026-12-06 + 2026-12-07

        $this->assertSame('2026-12-06', $rows[1][3]);
        $this->assertSame('OFF', $rows[1][4]);
        $this->assertSame(__('roster.day_off_label'), $rows[1][9]);
        $this->assertSame('', $rows[1][10]); // Strictly empty notes

        $this->assertSame('2026-12-07', $rows[2][3]);
        $this->assertSame('OFF', $rows[2][4]);
        $this->assertSame(__('roster.day_off_label'), $rows[2][9]);
        $this->assertSame('', $rows[2][10]);
    }

    public function test_include_leave_only_formats_leave_type_and_reason_properly(): void
    {
        app()->setLocale('id');
        $emp = $this->createEmployee($this->createUser('citra.leave', 'Citra Leave', 'user'), $this->foDept, 'GSA');

        // Leave with reason (with LEAVE:... roster row)
        $leaveWithReason = $this->createApprovedLeave($emp, $this->dpType, '2026-12-10', '2026-12-10', 'Acara keluarga di Solo');
        WorkSchedule::withoutGlobalScopes()->create([
            'company_id' => $this->company->id,
            'employee_id' => $emp->id,
            'shift_id' => null,
            'schedule_date' => '2026-12-10',
            'status' => 'published',
            'notes' => "LEAVE:DP:{$leaveWithReason->id}|Day Off Payment (DP): Acara keluarga di Solo",
        ]);

        // Leave with empty reason (NO roster row — fallback overlap matching)
        $this->createApprovedLeave($emp, $this->dpType, '2026-12-11', '2026-12-11', '   ');

        // Regular weekly Day Off (MUST NOT appear when only include_leave=1)
        WorkSchedule::withoutGlobalScopes()->create([
            'company_id' => $this->company->id,
            'employee_id' => $emp->id,
            'shift_id' => null,
            'schedule_date' => '2026-12-12',
            'status' => 'published',
        ]);

        $resp = $this->actingAs($this->adminUser)->get(route('attendance.export', [
            'date_from' => '2026-12-09',
            'date_to' => '2026-12-13',
            'include_day_off' => '0',
            'include_leave' => '1',
        ]))->assertOk();

        $rows = $this->parseCsvRows($resp->streamedContent());
        $this->assertCount(3, $rows); // header + 2 leave rows

        $this->assertSame('2026-12-10', $rows[1][3]);
        $this->assertSame(__('attendance.export_status_leave'), $rows[1][9]);
        $this->assertSame('Day Off Payment (DP) — Acara keluarga di Solo', $rows[1][10]);

        $this->assertSame('2026-12-11', $rows[2][3]);
        $this->assertSame(__('attendance.export_status_leave'), $rows[2][9]);
        $this->assertSame('Day Off Payment (DP)', $rows[2][10]); // No dangling em-dash
    }

    public function test_precedence_with_status_late_filter_and_day_off_inside_leave_range(): void
    {
        app()->setLocale('id');
        $empA = $this->createEmployee($this->createUser('dewi.prec', 'Dewi Prec', 'user'), $this->foDept, 'GSA');

        // 2026-12-14: Employee has regular Day Off AND approved leave overlap, yet actually clocked in ON TIME
        WorkSchedule::withoutGlobalScopes()->create([
            'company_id' => $this->company->id,
            'employee_id' => $empA->id,
            'shift_id' => null,
            'schedule_date' => '2026-12-14',
            'status' => 'published',
        ]);
        Attendance::withoutGlobalScopes()->create([
            'company_id' => $this->company->id,
            'employee_id' => $empA->id,
            'clock_in_at' => Carbon::create(2026, 12, 14, 7, 0, 0, 'Asia/Jakarta'),
            'clock_out_at' => Carbon::create(2026, 12, 14, 15, 0, 0, 'Asia/Jakarta'),
            'status' => 'on_time',
            'late_minutes' => 0,
            'early_leave_minutes' => 0,
        ]);

        // 2026-12-15: Employee clocked in LATE
        Attendance::withoutGlobalScopes()->create([
            'company_id' => $this->company->id,
            'employee_id' => $empA->id,
            'clock_in_at' => Carbon::create(2026, 12, 15, 7, 25, 0, 'Asia/Jakarta'),
            'clock_out_at' => Carbon::create(2026, 12, 15, 15, 0, 0, 'Asia/Jakarta'),
            'status' => 'late',
            'late_minutes' => 25,
            'early_leave_minutes' => 0,
        ]);

        // 2026-12-16..2026-12-18: Leave range where 2026-12-17 is a regular published weekly Day Off
        $this->createApprovedLeave($empA, $this->alType, '2026-12-16', '2026-12-18', 'Cuti akhir tahun');
        WorkSchedule::withoutGlobalScopes()->create([
            'company_id' => $this->company->id,
            'employee_id' => $empA->id,
            'shift_id' => null,
            'schedule_date' => '2026-12-17',
            'status' => 'published',
        ]);

        $resp = $this->actingAs($this->adminUser)->get(route('attendance.export', [
            'date_from' => '2026-12-14',
            'date_to' => '2026-12-18',
            'status' => 'late',
            'include_day_off' => '1',
            'include_leave' => '1',
        ]))->assertOk();

        $rows = $this->parseCsvRows($resp->streamedContent());
        // Expected: header + 15 (Late) + 16 (Leave) + 17 (Day Off, NOT double-counted as Leave) + 18 (Leave)
        // 14 MUST NOT appear as Day Off because employee had non-rejected on_time attendance!
        $this->assertCount(5, $rows);

        $this->assertSame('2026-12-15', $rows[1][3]);
        $this->assertSame('Terlambat', $rows[1][9]);

        $this->assertSame('2026-12-16', $rows[2][3]);
        $this->assertSame(__('attendance.export_status_leave'), $rows[2][9]);

        $this->assertSame('2026-12-17', $rows[3][3]);
        $this->assertSame(__('roster.day_off_label'), $rows[3][9]);
        $this->assertSame('', $rows[3][10]);

        $this->assertSame('2026-12-18', $rows[4][3]);
        $this->assertSame(__('attendance.export_status_leave'), $rows[4][9]);
    }

    public function test_chronological_daily_ordering_across_employees_and_multiple_shifts(): void
    {
        $empZara = $this->createEmployee($this->createUser('zara.sort', 'Zara Sort', 'user'), $this->foDept, 'GSA');
        $empAbel = $this->createEmployee($this->createUser('abel.sort', 'Abel Sort', 'user'), $this->foDept, 'GSA');

        // Date 2026-12-20: Zara has two attendances (15:00 then 07:00 inserted out of order); Abel has Day Off
        Attendance::withoutGlobalScopes()->create([
            'company_id' => $this->company->id,
            'employee_id' => $empZara->id,
            'clock_in_at' => Carbon::create(2026, 12, 20, 15, 0, 0, 'Asia/Jakarta'),
            'status' => 'on_time',
        ]);
        Attendance::withoutGlobalScopes()->create([
            'company_id' => $this->company->id,
            'employee_id' => $empZara->id,
            'clock_in_at' => Carbon::create(2026, 12, 20, 7, 0, 0, 'Asia/Jakarta'),
            'status' => 'on_time',
        ]);
        WorkSchedule::withoutGlobalScopes()->create([
            'company_id' => $this->company->id,
            'employee_id' => $empAbel->id,
            'shift_id' => null,
            'schedule_date' => '2026-12-20',
            'status' => 'published',
        ]);

        // Date 2026-12-19: Zara has Leave
        $this->createApprovedLeave($empZara, $this->dpType, '2026-12-19', '2026-12-19', 'Libur pengganti');

        $dataset = app(AttendanceExportService::class)->buildExportDataset(
            $this->adminUser,
            ['date_from' => '2026-12-19', 'date_to' => '2026-12-20'],
            true,
            true
        );

        $ordered = array_map(
            static fn (array $r): string => "{$r['date']}|{$r['employee_name']}|{$r['clock_in']}",
            $dataset['rows']
        );

        $this->assertSame([
            '2026-12-19|Zara Sort|',
            '2026-12-20|Abel Sort|',
            '2026-12-20|Zara Sort|07:00:00',
            '2026-12-20|Zara Sort|15:00:00',
        ], $ordered);
    }

    public function test_csv_utf8_bom_and_formula_injection_sanitization(): void
    {
        $emp = $this->createEmployee($this->createUser('eko.sec', 'Eko Security', 'user'), $this->foDept, 'GSA');

        $this->createApprovedLeave($emp, $this->dpType, '2026-12-03', '2026-12-03', '=HYPERLINK("http://evil.test","click")');
        Attendance::withoutGlobalScopes()->create([
            'company_id' => $this->company->id,
            'employee_id' => $emp->id,
            'clock_in_at' => Carbon::create(2026, 12, 4, 7, 0, 0, 'Asia/Jakarta'),
            'status' => 'on_time',
            'notes' => '+1+1',
        ]);
        Attendance::withoutGlobalScopes()->create([
            'company_id' => $this->company->id,
            'employee_id' => $emp->id,
            'clock_in_at' => Carbon::create(2026, 12, 5, 7, 0, 0, 'Asia/Jakarta'),
            'status' => 'on_time',
            'notes' => '@SUM(A1:A5)',
        ]);
        Attendance::withoutGlobalScopes()->create([
            'company_id' => $this->company->id,
            'employee_id' => $emp->id,
            'clock_in_at' => Carbon::create(2026, 12, 6, 7, 0, 0, 'Asia/Jakarta'),
            'status' => 'on_time',
            'notes' => '-2+3',
        ]);

        $this->assertSame("'=HYPERLINK(\"x\")", AttendanceExportService::sanitizeCsvCell('=HYPERLINK("x")'));
        $this->assertSame("'+1+1", AttendanceExportService::sanitizeCsvCell('+1+1'));
        $this->assertSame("'-2+3", AttendanceExportService::sanitizeCsvCell('-2+3'));
        $this->assertSame("'@SUM(A1)", AttendanceExportService::sanitizeCsvCell('@SUM(A1)'));
        $this->assertSame('-', AttendanceExportService::sanitizeCsvCell('-'));
        $this->assertSame('', AttendanceExportService::sanitizeCsvCell(''));

        $resp = $this->actingAs($this->adminUser)->get(route('attendance.export', [
            'date_from' => '2026-12-03',
            'date_to' => '2026-12-06',
            'include_leave' => '1',
        ]))->assertOk();

        $content = $resp->streamedContent();
        $this->assertStringStartsWith("\xEF\xBB\xBF", $content);
        $this->assertStringNotContainsString('HYPERLINK("http://evil.test","click"),', $content);

        $rows = $this->parseCsvRows($content);
        $this->assertSame("'+1+1", $rows[2][10]);
        $this->assertSame("'@SUM(A1:A5)", $rows[3][10]);
        $this->assertSame("'-2+3", $rows[4][10]);
    }

    public function test_pdf_export_returns_valid_pdf_and_enforces_row_limit_guardrail(): void
    {
        $emp = $this->createEmployee($this->createUser('fani.pdf', 'Fani PDF', 'user'), $this->foDept, 'GSA');

        $this->createApprovedLeave($emp, $this->dpType, '2026-12-02', '2026-12-02', 'Cuti DP PDF');
        WorkSchedule::withoutGlobalScopes()->create([
            'company_id' => $this->company->id,
            'employee_id' => $emp->id,
            'shift_id' => null,
            'schedule_date' => '2026-12-03',
            'status' => 'published',
        ]);
        Attendance::withoutGlobalScopes()->create([
            'company_id' => $this->company->id,
            'employee_id' => $emp->id,
            'clock_in_at' => Carbon::create(2026, 12, 4, 7, 10, 0, 'Asia/Jakarta'),
            'clock_out_at' => Carbon::create(2026, 12, 4, 15, 0, 0, 'Asia/Jakarta'),
            'status' => 'on_time',
        ]);

        $pdfResp = $this->actingAs($this->adminUser)->get(route('attendance.export', [
            'format' => 'pdf',
            'date_from' => '2026-12-01',
            'date_to' => '2026-12-05',
            'include_day_off' => '1',
            'include_leave' => '1',
        ]))->assertOk();

        $this->assertStringStartsWith('application/pdf', (string) $pdfResp->headers->get('Content-Type'));
        $this->assertStringContainsString('attendance-report-20261201-20261205.pdf', (string) $pdfResp->headers->get('Content-Disposition'));
        $this->assertStringStartsWith('%PDF-', $pdfResp->getContent());

        // Bulk insert MAX_PDF_ROWS + 1 lightweight attendance records to verify HTTP 422 guardrail
        $nowStr = Carbon::now('Asia/Jakarta')->format('Y-m-d H:i:s');
        $clockIn = Carbon::create(2026, 12, 10, 8, 0, 0, 'Asia/Jakarta')->format('Y-m-d H:i:s');
        $batch = [];
        for ($i = 0; $i < AttendanceExportService::MAX_PDF_ROWS + 1; $i++) {
            $batch[] = [
                'uuid' => (string) Str::uuid(),
                'company_id' => $this->company->id,
                'employee_id' => $emp->id,
                'clock_in_at' => $clockIn,
                'status' => 'on_time',
                'late_minutes' => 0,
                'early_leave_minutes' => 0,
                'is_outside_geofence' => false,
                'is_provisional_dp' => false,
                'created_at' => $nowStr,
                'updated_at' => $nowStr,
            ];
            if (count($batch) === 500) {
                DB::table('attendances')->insert($batch);
                $batch = [];
            }
        }
        if ($batch !== []) {
            DB::table('attendances')->insert($batch);
        }

        $this->actingAs($this->adminUser)->getJson(route('attendance.export', [
            'format' => 'pdf',
            'date_from' => '2026-12-10',
            'date_to' => '2026-12-10',
        ]))->assertStatus(422)
            ->assertJsonValidationErrors(['format']);
    }

    public function test_rbac_and_tenant_isolation_for_merged_day_off_and_leave_exports(): void
    {
        $foMgrUser = $this->createUser('mgr.fo.p2', 'Manager FO', 'manager');
        $this->createEmployee($foMgrUser, $this->foDept, 'FO Manager');

        $foUser = $this->createUser('staff.fo.p2', 'Staff FO', 'user');
        $foEmp = $this->createEmployee($foUser, $this->foDept, 'GSA');

        $hkUser = $this->createUser('staff.hk.p2', 'Staff HK', 'user');
        $hkEmp = $this->createEmployee($hkUser, $this->hkDept, 'Room Attendant');

        $otherCompany = Company::create([
            'code' => 'OTHER-P2',
            'name' => 'Other Property P2',
            'timezone' => 'Asia/Jakarta',
            'latitude' => -7.79,
            'longitude' => 110.36,
            'geofence_radius' => 150,
            'is_active' => true,
        ]);
        $otherDept = Department::withoutGlobalScopes()->create([
            'company_id' => $otherCompany->id,
            'code' => 'OTFO',
            'name' => 'Other FO',
        ]);
        $otherEmp = $this->createEmployee(
            $this->createUser('other.p2', 'Other Tenant Staff', 'user', $otherCompany->id),
            $otherDept,
            'Clerk',
            $otherCompany->id
        );

        foreach ([$foEmp, $hkEmp, $otherEmp] as $e) {
            WorkSchedule::withoutGlobalScopes()->create([
                'company_id' => $e->company_id,
                'employee_id' => $e->id,
                'shift_id' => null,
                'schedule_date' => '2026-12-15',
                'status' => 'published',
            ]);
            $this->createApprovedLeave($e, $this->dpType, '2026-12-16', '2026-12-16', 'Tenant scoped leave');
        }

        // Regular user sees only self
        $userCsv = $this->actingAs($foUser)->get(route('attendance.export', [
            'date_from' => '2026-12-15',
            'date_to' => '2026-12-16',
            'include_day_off' => '1',
            'include_leave' => '1',
        ]))->streamedContent();
        $this->assertStringContainsString('Staff FO', $userCsv);
        $this->assertStringNotContainsString('Staff HK', $userCsv);
        $this->assertStringNotContainsString('Other Tenant Staff', $userCsv);

        // Manager FO sees FO only (not HK, not other tenant)
        $mgrCsv = $this->actingAs($foMgrUser)->get(route('attendance.export', [
            'date_from' => '2026-12-15',
            'date_to' => '2026-12-16',
            'include_day_off' => '1',
            'include_leave' => '1',
        ]))->streamedContent();
        $this->assertStringContainsString('Staff FO', $mgrCsv);
        $this->assertStringNotContainsString('Staff HK', $mgrCsv);
        $this->assertStringNotContainsString('Other Tenant Staff', $mgrCsv);

        // Staff with VIEW_ALL_ATTENDANCES sees FO + HK within own company, never other tenant
        $viewAllTag = Tag::withoutGlobalScopes()->firstOrCreate(
            [
                'company_id' => $this->company->id,
                'system_code' => 'VIEW_ALL_ATTENDANCES',
            ],
            [
                'code' => 'VIEW_ALL_ATTENDANCES',
                'name' => 'View All Attendances',
                'badge_color' => '#3B82F6',
            ]
        );
        $foEmp->tags()->sync([$viewAllTag->id]);

        $viewAllCsv = $this->actingAs($foUser->fresh())->get(route('attendance.export', [
            'date_from' => '2026-12-15',
            'date_to' => '2026-12-16',
            'include_day_off' => '1',
            'include_leave' => '1',
        ]))->streamedContent();
        $this->assertStringContainsString('Staff FO', $viewAllCsv);
        $this->assertStringContainsString('Staff HK', $viewAllCsv);
        $this->assertStringNotContainsString('Other Tenant Staff', $viewAllCsv);
    }

    public function test_blank_date_filter_with_merge_clamps_safely_to_current_month(): void
    {
        Carbon::setTestNow(Carbon::create(2026, 12, 28, 10, 0, 0, 'Asia/Jakarta'));

        $emp = $this->createEmployee($this->createUser('gina.month', 'Gina Month', 'user'), $this->foDept, 'GSA');

        // Previous month Day Off (MUST be excluded when date filter is blank)
        WorkSchedule::withoutGlobalScopes()->create([
            'company_id' => $this->company->id,
            'employee_id' => $emp->id,
            'shift_id' => null,
            'schedule_date' => '2026-11-25',
            'status' => 'published',
        ]);

        // Current month Day Off (MUST be included)
        WorkSchedule::withoutGlobalScopes()->create([
            'company_id' => $this->company->id,
            'employee_id' => $emp->id,
            'shift_id' => null,
            'schedule_date' => '2026-12-20',
            'status' => 'published',
        ]);

        // Next month Leave (MUST be excluded)
        $this->createApprovedLeave($emp, $this->dpType, '2027-01-05', '2027-01-05', 'Next month leave');

        $resp = $this->actingAs($this->adminUser)->get(route('attendance.export', [
            'include_day_off' => '1',
            'include_leave' => '1',
        ]))->assertOk();

        $rows = $this->parseCsvRows($resp->streamedContent());
        $this->assertCount(2, $rows); // header + only 2026-12-20
        $this->assertSame('2026-12-20', $rows[1][3]);
    }

    private function createUser(string $username, string $name, string $role, ?int $companyId = null): User
    {
        return User::create([
            'company_id' => $companyId ?? $this->company->id,
            'name' => $name,
            'username' => $username,
            'email' => "{$username}@oatcake.test",
            'password' => Hash::make('password123'),
            'role' => $role,
            'is_active' => true,
        ]);
    }

    private function createEmployee(User $user, Department $dept, string $position, ?int $companyId = null): Employee
    {
        return Employee::withoutGlobalScopes()->create([
            'company_id' => $companyId ?? $this->company->id,
            'user_id' => $user->id,
            'department_id' => $dept->id,
            'position' => $position,
            'join_date' => '2025-01-10',
            'status' => 'active',
        ]);
    }

    private function createApprovedLeave(Employee $employee, LeaveType $leaveType, string $start, string $end, string $reason): LeaveRequest
    {
        $days = Carbon::parse($start, 'Asia/Jakarta')->diffInDays(Carbon::parse($end, 'Asia/Jakarta')) + 1;

        return LeaveRequest::withoutGlobalScopes()->create([
            'company_id' => $employee->company_id,
            'employee_id' => $employee->id,
            'leave_type_id' => $leaveType->id,
            'start_date' => $start,
            'end_date' => $end,
            'total_days' => $days,
            'reason' => $reason,
            'status' => LeaveRequest::STATUS_APPROVED,
        ]);
    }

    /**
     * @return list<list<string>>
     */
    private function parseCsvRows(string $csvContent): array
    {
        $clean = preg_replace('/^\xEF\xBB\xBF/', '', $csvContent) ?? $csvContent;
        $lines = preg_split('/\r\n|\n|\r/', trim($clean)) ?: [];

        return array_map(
            static fn (string $line): array => str_getcsv($line),
            array_values(array_filter($lines, static fn (string $line): bool => $line !== ''))
        );
    }
}
