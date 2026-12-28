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
use App\Services\CompanyBackupService;
use App\Services\CompanyRestoreService;
use App\Services\LeaveRosterSyncService;
use App\Services\UserQrPayloadResolver;
use Carbon\Carbon;
use Database\Seeders\CompanySeeder;
use Database\Seeders\LeaveTypeSeeder;
use Database\Seeders\NovotelOrganizationSeeder;
use Database\Seeders\NovotelShiftSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\TestCase;

class V160SqaRemediationTest extends TestCase
{
    use RefreshDatabase;

    protected Company $company;
    protected Department $foDept;
    protected Shift $shiftMo;
    protected Shift $shiftAf;
    protected LeaveType $alType;
    protected LeaveType $dpType;
    protected User $adminUser;
    protected Employee $adminEmp;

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
        $this->shiftMo = Shift::withoutGlobalScopes()
            ->where('company_id', $this->company->id)
            ->where('code', 'MO')
            ->firstOrFail();
        $this->shiftAf = Shift::withoutGlobalScopes()
            ->where('company_id', $this->company->id)
            ->where('code', 'AF')
            ->firstOrFail();
        $this->alType = LeaveType::findByCode('AL', $this->company->id);
        $this->dpType = LeaveType::findByCode('DP', $this->company->id);

        $this->adminUser = $this->createUser('sqa.admin', 'SQA Admin', 'admin_hr');
        $this->adminEmp = $this->createEmployee($this->adminUser, $this->foDept, 'HR Manager');
    }

    public function test_sqa01_postgres_sqlite_timestamp_bound_parity_and_non_utc_midnight_window(): void
    {
        $service = app(AttendanceExportService::class);

        $wibStart = Carbon::create(2026, 12, 6, 0, 0, 0, 'Asia/Jakarta');
        $witaStart = Carbon::create(2026, 12, 6, 0, 0, 0, 'Asia/Makassar');

        // Explicit PostgreSQL UTC ISO-8601 bounds
        $this->assertSame('2026-12-05T17:00:00+00:00', $service->formatTimestampBoundForDb($wibStart, 'pgsql'));
        $this->assertSame('2026-12-05T16:00:00+00:00', $service->formatTimestampBoundForDb($witaStart, 'pgsql'));

        // SQLite app-timezone naive bounds (app.timezone = Asia/Jakarta)
        $appTz = (string) config('app.timezone', 'Asia/Jakarta');
        $this->assertSame(
            $wibStart->copy()->utc()->timezone($appTz)->format('Y-m-d H:i:s'),
            $service->formatTimestampBoundForDb($wibStart, 'sqlite')
        );
        $this->assertSame(
            $witaStart->copy()->utc()->timezone($appTz)->format('Y-m-d H:i:s'),
            $service->formatTimestampBoundForDb($witaStart, 'sqlite')
        );

        // Verify half-open '<' upper bound & exact non-UTC day boundaries for WITA (UTC+8)
        $witaCompany = Company::create([
            'code' => 'SQA-WITA',
            'name' => 'SQA WITA Hotel',
            'latitude' => -8.65,
            'longitude' => 115.22,
            'geofence_radius' => 100,
            'timezone' => 'Asia/Makassar',
            'is_active' => true,
        ]);
        $witaDept = Department::withoutGlobalScopes()->create([
            'company_id' => $witaCompany->id,
            'code' => 'OPS',
            'name' => 'Operations',
            'is_operational' => true,
            'min_staff_per_shift' => 1,
        ]);
        $witaUser = User::create([
            'company_id' => $witaCompany->id,
            'name' => 'Wita Staff',
            'username' => 'wita.staff',
            'email' => 'wita.staff@oatcake.test',
            'password' => Hash::make('password123'),
            'role' => 'admin_hr',
            'is_active' => true,
        ]);
        $witaEmp = Employee::withoutGlobalScopes()->create([
            'company_id' => $witaCompany->id,
            'user_id' => $witaUser->id,
            'department_id' => $witaDept->id,
            'position' => 'Staff',
            'join_date' => '2025-01-01',
            'status' => 'active',
        ]);

        // Previous day 23:30 WITA -> MUST be excluded
        Attendance::withoutGlobalScopes()->create([
            'company_id' => $witaCompany->id,
            'employee_id' => $witaEmp->id,
            'clock_in_at' => Carbon::create(2026, 12, 5, 23, 30, 0, 'Asia/Makassar')->timezone($appTz),
            'clock_out_at' => Carbon::create(2026, 12, 6, 7, 0, 0, 'Asia/Makassar')->timezone($appTz),
            'status' => 'on_time',
        ]);
        // Target day 00:30 WITA -> MUST be included
        Attendance::withoutGlobalScopes()->create([
            'company_id' => $witaCompany->id,
            'employee_id' => $witaEmp->id,
            'clock_in_at' => Carbon::create(2026, 12, 6, 0, 30, 0, 'Asia/Makassar')->timezone($appTz),
            'clock_out_at' => Carbon::create(2026, 12, 6, 8, 30, 0, 'Asia/Makassar')->timezone($appTz),
            'status' => 'on_time',
        ]);
        // Target day 23:30 WITA -> MUST be included
        Attendance::withoutGlobalScopes()->create([
            'company_id' => $witaCompany->id,
            'employee_id' => $witaEmp->id,
            'clock_in_at' => Carbon::create(2026, 12, 6, 23, 30, 0, 'Asia/Makassar')->timezone($appTz),
            'clock_out_at' => Carbon::create(2026, 12, 7, 7, 30, 0, 'Asia/Makassar')->timezone($appTz),
            'status' => 'on_time',
        ]);
        // Next day 00:30 WITA -> MUST be excluded
        Attendance::withoutGlobalScopes()->create([
            'company_id' => $witaCompany->id,
            'employee_id' => $witaEmp->id,
            'clock_in_at' => Carbon::create(2026, 12, 7, 0, 30, 0, 'Asia/Makassar')->timezone($appTz),
            'clock_out_at' => Carbon::create(2026, 12, 7, 8, 30, 0, 'Asia/Makassar')->timezone($appTz),
            'status' => 'on_time',
        ]);

        DB::flushQueryLog();
        DB::enableQueryLog();

        $dataset = $service->buildExportDataset($witaUser, [
            'date_from' => '2026-12-06',
            'date_to' => '2026-12-06',
        ], false, false);

        $queries = DB::getQueryLog();
        DB::disableQueryLog();

        $this->assertCount(2, $dataset['rows']);
        $this->assertSame(['00:30:00', '23:30:00'], array_column($dataset['rows'], 'clock_in'));
        $this->assertSame(['2026-12-06', '2026-12-06'], array_column($dataset['rows'], 'date'));

        $attQuery = collect($queries)->first(fn (array $q): bool => str_contains($q['query'], 'attendances') && str_contains($q['query'], 'clock_in_at'));
        $this->assertNotNull($attQuery);
        $this->assertStringContainsString('"clock_in_at" >= ?', $attQuery['query']);
        $this->assertStringContainsString('"clock_in_at" < ?', $attQuery['query']);
    }

    public function test_sqa02_dompdf_security_options_and_max_pdf_rows_guardrail(): void
    {
        $this->assertFalse(AttendanceExportService::PDF_OPTIONS['isRemoteEnabled']);
        $this->assertFalse(AttendanceExportService::PDF_OPTIONS['isPhpEnabled']);
        $this->assertSame(500, AttendanceExportService::MAX_PDF_ROWS);

        $now = Carbon::now('Asia/Jakarta');
        $bulk = [];
        for ($i = 0; $i < (AttendanceExportService::MAX_PDF_ROWS + 1); $i++) {
            $bulk[] = [
                'uuid' => (string) Str::uuid(),
                'company_id' => $this->company->id,
                'employee_id' => $this->adminEmp->id,
                'clock_in_at' => $now->copy()->subMinutes($i)->toDateTimeString(),
                'clock_out_at' => $now->copy()->subMinutes($i)->addHours(8)->toDateTimeString(),
                'status' => 'on_time',
                'late_minutes' => 0,
                'early_leave_minutes' => 0,
                'created_at' => $now->toDateTimeString(),
                'updated_at' => $now->toDateTimeString(),
            ];
        }
        DB::table('attendances')->insert($bulk);

        $this->adminUser->update(['locale' => 'en']);
        $response = $this->actingAs($this->adminUser)
            ->getJson(route('attendance.export', [
                'format' => 'pdf',
                'date_from' => $now->copy()->subDays(5)->toDateString(),
                'date_to' => $now->toDateString(),
            ]));

        $response->assertStatus(422)
            ->assertJsonValidationErrors(['format']);

        $this->assertStringContainsString('500', implode(' ', $response->json('errors.format')));
    }

    public function test_sqa03_deleting_tag_cleans_qr_template_fields_and_keeps_settings_and_dashboard_safe(): void
    {
        $customTag = Tag::withoutGlobalScopes()->create([
            'company_id' => $this->company->id,
            'code' => 'SQA_BADGE',
            'name' => 'SQA Badge',
            'badge_color' => '#0EA5E9',
        ]);

        $this->company->update([
            'qr_enabled' => true,
            'qr_allow_user_custom' => false,
            'qr_template_fields' => [
                ['type' => 'name', 'default_value' => ''],
                ['type' => 'static_string', 'value' => '-'],
                ['type' => 'tag', 'tag_id' => $customTag->id, 'default_value' => 'NONE'],
            ],
        ]);

        // Deleting tag cleans its reference from companies.qr_template_fields atomically
        $this->actingAs($this->adminUser)
            ->deleteJson(route('settings.tags.destroy', $customTag))
            ->assertOk();

        $freshCompany = $this->company->fresh();
        $this->assertCount(2, $freshCompany->qr_template_fields);
        $this->assertSame('name', $freshCompany->qr_template_fields[0]['type']);
        $this->assertSame('static_string', $freshCompany->qr_template_fields[1]['type']);

        // Subsequent save succeeds without unexplained 422
        $this->actingAs($this->adminUser)
            ->putJson(route('settings.company.qr.update'), [
                'qr_enabled' => true,
                'qr_allow_user_custom' => false,
                'qr_template_fields' => $freshCompany->qr_template_fields,
            ])
            ->assertOk();

        // Deleting the ONLY tag field while qr_enabled=true leaves [] safely -> Dashboard QR returns not configured
        $soloTag = Tag::withoutGlobalScopes()->create([
            'company_id' => $this->company->id,
            'code' => 'SOLO_TAG',
            'name' => 'Solo Tag',
            'badge_color' => '#6366F1',
        ]);
        $this->company->update([
            'qr_enabled' => true,
            'qr_template_fields' => [
                ['type' => 'tag', 'tag_id' => $soloTag->id, 'default_value' => ''],
            ],
        ]);

        $this->actingAs($this->adminUser)
            ->deleteJson(route('settings.tags.destroy', $soloTag))
            ->assertOk();

        $this->assertSame([], $this->company->fresh()->qr_template_fields);

        $this->actingAs($this->adminUser->fresh())
            ->getJson(route('dashboard.qr.show'))
            ->assertOk()
            ->assertJsonPath('is_configured', false)
            ->assertJsonPath('resolved_payload', '');

        // Verify Company Settings renders orphan tag warning markup
        $settingsHtml = $this->actingAs($this->adminUser->fresh())
            ->get(route('settings.company'))
            ->assertOk()
            ->getContent();
        $this->assertStringContainsString('isOrphanTag(field)', $settingsHtml);
        $this->assertStringContainsString(__('company.qr_orphan_tag_warning'), $settingsHtml);
    }

    public function test_sqa04_leave_rollback_restores_custom_times_when_shift_deleted_and_handles_legacy_null_snapshot(): void
    {
        $syncService = app(LeaveRosterSyncService::class);
        $staffUser = $this->createUser('sqa.rollback', 'SQA Rollback Staff', 'user');
        $staffEmp = $this->createEmployee($staffUser, $this->foDept, 'GSA');

        $expectedStart = Carbon::parse($this->shiftMo->start_time, 'Asia/Jakarta')->format('H:i:s');
        $expectedEnd = Carbon::parse($this->shiftMo->end_time, 'Asia/Jakarta')->format('H:i:s');

        $schedule = WorkSchedule::withoutGlobalScopes()->create([
            'company_id' => $this->company->id,
            'employee_id' => $staffEmp->id,
            'shift_id' => $this->shiftMo->id,
            'schedule_date' => '2026-12-15',
            'custom_start_time' => null,
            'custom_end_time' => null,
            'status' => 'published',
        ]);

        $leave = LeaveRequest::withoutGlobalScopes()->create([
            'company_id' => $this->company->id,
            'employee_id' => $staffEmp->id,
            'leave_type_id' => $this->alType->id,
            'start_date' => '2026-12-15',
            'end_date' => '2026-12-15',
            'total_days' => 1,
            'reason' => 'Family errand',
            'status' => LeaveRequest::STATUS_APPROVED,
        ]);

        $syncService->syncApprovedLeave($leave->load('leaveType'), $staffEmp);
        $leave->refresh();

        $seg = $leave->roster_snapshot['2026-12-15']['schedules'][0] ?? null;
        $this->assertNotNull($seg);
        $this->assertSame($expectedStart, $seg['effective_start_time']);
        $this->assertSame($expectedEnd, $seg['effective_end_time']);

        // Permanently delete master shift before rollback
        $deletedShiftId = $this->shiftMo->id;
        WorkSchedule::withoutGlobalScopes()->where('shift_id', $deletedShiftId)->update(['shift_id' => null]);
        DB::table('shifts')->where('id', $deletedShiftId)->delete();

        $syncService->releaseApprovedLeave($leave, $staffEmp, '2026-12-15', '2026-12-15');

        $restored = WorkSchedule::withoutGlobalScopes()
            ->where('employee_id', $staffEmp->id)
            ->whereDate('schedule_date', '2026-12-15')
            ->first();

        $this->assertNotNull($restored);
        $this->assertNull($restored->shift_id);
        $this->assertSame($expectedStart, $restored->custom_start_time);
        $this->assertSame($expectedEnd, $restored->custom_end_time);
        $this->assertFalse($restored->isOff(), 'Restored working schedule must not become a fake Day Off.');

        // Legacy pre-v1.6.0 approved leave with roster_snapshot = null and legacy OFF shift row
        $legacyOffShift = Shift::withoutGlobalScopes()->create([
            'company_id' => $this->company->id,
            'code' => 'OFF',
            'name' => 'Legacy OFF',
            'start_time' => '00:00:00',
            'end_time' => '00:00:00',
            'color_hex' => '#9CA3AF',
        ]);
        $legacyLeave = LeaveRequest::withoutGlobalScopes()->create([
            'company_id' => $this->company->id,
            'employee_id' => $staffEmp->id,
            'leave_type_id' => $this->alType->id,
            'start_date' => '2026-12-20',
            'end_date' => '2026-12-20',
            'total_days' => 1,
            'reason' => 'Legacy leave',
            'status' => LeaveRequest::STATUS_APPROVED,
            'roster_snapshot' => null,
        ]);
        WorkSchedule::withoutGlobalScopes()->create([
            'company_id' => $this->company->id,
            'employee_id' => $staffEmp->id,
            'shift_id' => $legacyOffShift->id,
            'schedule_date' => '2026-12-20',
            'status' => 'published',
            'notes' => "LEAVE:AL:{$legacyLeave->id}|Annual Leave: Legacy leave",
        ]);

        $syncService->releaseApprovedLeave($legacyLeave, $staffEmp, '2026-12-20', '2026-12-20');

        $this->assertFalse(
            WorkSchedule::withoutGlobalScopes()
                ->where('employee_id', $staffEmp->id)
                ->whereDate('schedule_date', '2026-12-20')
                ->exists()
        );
    }

    public function test_sqa05_weekly_day_off_inside_five_day_leave_is_never_exported_as_leave(): void
    {
        $staffUser = $this->createUser('sqa.leaveoff', 'SQA Leave Off', 'user');
        $staffEmp = $this->createEmployee($staffUser, $this->foDept, 'GSA');

        $leave = LeaveRequest::withoutGlobalScopes()->create([
            'company_id' => $this->company->id,
            'employee_id' => $staffEmp->id,
            'leave_type_id' => $this->alType->id,
            'start_date' => '2026-12-10',
            'end_date' => '2026-12-14',
            'total_days' => 4,
            'reason' => 'Year end trip',
            'status' => LeaveRequest::STATUS_APPROVED,
        ]);

        // Weekly OFF on 2026-12-12 (non-LEAVE note) deliberately preserved inside 5-day range
        WorkSchedule::withoutGlobalScopes()->create([
            'company_id' => $this->company->id,
            'employee_id' => $staffEmp->id,
            'shift_id' => null,
            'schedule_date' => '2026-12-12',
            'status' => 'published',
            'notes' => null,
        ]);

        $service = app(AttendanceExportService::class);

        // include_leave=1, include_day_off=0 -> 4 leave rows, ZERO rows for 2026-12-12
        $leaveOnly = $service->buildExportDataset($this->adminUser, [
            'date_from' => '2026-12-10',
            'date_to' => '2026-12-14',
            'search' => 'sqa.leaveoff',
        ], false, true);

        $this->assertCount(4, $leaveOnly['rows']);
        $this->assertSame(
            ['2026-12-10', '2026-12-11', '2026-12-13', '2026-12-14'],
            array_column($leaveOnly['rows'], 'date')
        );

        // include_leave=1, include_day_off=1 -> 4 leave rows + 1 Day Off row with empty notes
        $both = $service->buildExportDataset($this->adminUser, [
            'date_from' => '2026-12-10',
            'date_to' => '2026-12-14',
            'search' => 'sqa.leaveoff',
        ], true, true);

        $this->assertCount(5, $both['rows']);
        $day12 = collect($both['rows'])->firstWhere('date', '2026-12-12');
        $this->assertNotNull($day12);
        $this->assertSame('day_off', $day12['row_type']);
        $this->assertSame(__('roster.day_off_label'), $day12['status_label']);
        $this->assertSame('', $day12['notes']);
    }

    public function test_sqa06_export_modal_handles_non_json_and_session_expired_errors(): void
    {
        $html = $this->actingAs($this->adminUser)
            ->get(route('attendance.index'))
            ->assertOk()
            ->getContent();

        $this->assertStringContainsString('response.status === 401 || response.status === 419', $html);
        $this->assertStringContainsString("contentType.includes('application/json')", $html);
        $this->assertStringContainsString('const data = await response.json();', $html);
        $this->assertStringContainsString('catch (_)', $html);
        $this->assertStringContainsString('this.exportModal.loading = false;', $html);
    }

    public function test_sqa07_csv_formula_sanitization_neutralizes_leading_whitespace_triggers(): void
    {
        $this->assertSame("'" . ' =HYPERLINK("http://evil")', AttendanceExportService::sanitizeCsvCell(' =HYPERLINK("http://evil")'));
        $this->assertSame("'" . '  +1+1', AttendanceExportService::sanitizeCsvCell('  +1+1'));
        $this->assertSame("'" . "\t@SUM(A1:A2)", AttendanceExportService::sanitizeCsvCell("\t@SUM(A1:A2)"));
        $this->assertSame("'" . "\n=1+1", AttendanceExportService::sanitizeCsvCell("\n=1+1"));
        $this->assertSame("'" . ' -1+1', AttendanceExportService::sanitizeCsvCell(' -1+1'));

        // Normal values remain completely intact
        $this->assertSame('2026-12-28', AttendanceExportService::sanitizeCsvCell('2026-12-28'));
        $this->assertSame('08:00', AttendanceExportService::sanitizeCsvCell('08:00'));
        $this->assertSame('12345', AttendanceExportService::sanitizeCsvCell('12345'));
        $this->assertSame('9/10', AttendanceExportService::sanitizeCsvCell('9/10'));
        $this->assertSame('A:B', AttendanceExportService::sanitizeCsvCell('A:B'));
        $this->assertSame('-', AttendanceExportService::sanitizeCsvCell('-'));
        $this->assertSame('', AttendanceExportService::sanitizeCsvCell(''));
        $this->assertSame('Cuti Tahunan — Liburan', AttendanceExportService::sanitizeCsvCell('Cuti Tahunan — Liburan'));
    }

    public function test_sqa08_and_sqa09_null_employee_resolver_filename_sanitization_qr_error_guards_and_key(): void
    {
        $superUserNoEmp = User::create([
            'company_id' => $this->company->id,
            'name' => 'No Emp Super',
            'username' => '../bad / user@#name 2026',
            'email' => 'noemp@oatcake.test',
            'password' => Hash::make('password123'),
            'role' => 'super_user',
            'is_active' => true,
        ]);

        $tag = Tag::withoutGlobalScopes()->create([
            'company_id' => $this->company->id,
            'code' => 'VIP',
            'name' => 'VIP',
            'badge_color' => '#3B82F6',
        ]);

        $this->company->update([
            'qr_enabled' => true,
            'qr_allow_user_custom' => false,
            'qr_template_fields' => [
                ['type' => 'static_string', 'value' => '['],
                ['type' => 'name', 'default_value' => 'DEF_NAME'],
                ['type' => 'static_string', 'value' => '|'],
                ['type' => 'department_code', 'default_value' => 'NODEPT'],
                ['type' => 'static_string', 'value' => '|'],
                ['type' => 'email', 'default_value' => 'DEF_EMAIL'],
                ['type' => 'static_string', 'value' => '|'],
                ['type' => 'username', 'default_value' => 'DEF_USER'],
                ['type' => 'static_string', 'value' => '|'],
                ['type' => 'phone_number', 'default_value' => 'NOPHONE'],
                ['type' => 'static_string', 'value' => '|'],
                ['type' => 'join_date', 'default_value' => 'NODATE'],
                ['type' => 'static_string', 'value' => '|'],
                ['type' => 'tag', 'tag_id' => $tag->id, 'default_value' => 'NOTAG'],
                ['type' => 'static_string', 'value' => ']'],
            ],
        ]);

        $resolver = app(UserQrPayloadResolver::class);
        $state = $resolver->resolveForUser($superUserNoEmp, $this->company->fresh());

        $this->assertTrue($state['is_configured']);
        $this->assertSame(
            '[No Emp Super|NODEPT|noemp@oatcake.test|../bad / user@#name 2026|NOPHONE|NODATE|NOTAG]',
            $state['resolved_payload']
        );
        $this->assertMatchesRegularExpression('/^qr-[a-z0-9-]+\.png$/', $state['download_filename']);
        $this->assertStringNotContainsString('..', $state['download_filename']);
        $this->assertStringNotContainsString('/', $state['download_filename']);
        $this->assertStringNotContainsString(' ', $state['download_filename']);

        // Verify error guards & persistent :key in JS and Blade templates
        $qrJs = file_get_contents(resource_path('js/qr.js'));
        $this->assertStringContainsString('previewError', $qrJs);
        $this->assertStringContainsString('this.i18n.previewFailed', $qrJs);
        $this->assertStringContainsString('this.i18n.renderFailed', $qrJs);

        $settingsHtml = $this->actingAs($this->adminUser)
            ->get(route('settings.company'))
            ->assertOk()
            ->getContent();
        $this->assertStringContainsString(':key="field._uid"', $settingsHtml);
        $this->assertStringContainsString('hasConfiguredPreview && previewError', $settingsHtml);

        // Dashboard omits QR button cleanly when qr_enabled = false while keeping header layout intact
        $this->company->update(['qr_enabled' => false]);
        $normalUser = $this->createUser('sqa.dashuser', 'SQA Dash User', 'user');
        foreach ([$normalUser, $this->adminUser->fresh()] as $actor) {
            $dashHtml = $this->actingAs($actor)
                ->get(route('dashboard'))
                ->assertOk()
                ->getContent();
            $this->assertStringNotContainsString('id="btn-open-dashboard-qr"', $dashHtml);
            $this->assertStringContainsString('flex flex-wrap items-center gap-2', $dashHtml);
        }
    }

    public function test_sqa10_company_restore_handles_null_and_nested_split_shift_roster_snapshots(): void
    {
        Storage::fake('local');

        $staffUser = $this->createUser('sqa.restore', 'SQA Restore Staff', 'user');
        $staffEmp = $this->createEmployee($staffUser, $this->foDept, 'GSA');

        $dutyTag = Tag::withoutGlobalScopes()->create([
            'company_id' => $this->company->id,
            'code' => 'MOD_RESTORE',
            'name' => 'MOD Restore',
            'badge_color' => '#F59E0B',
        ]);

        // Leave A: null roster_snapshot (legacy)
        LeaveRequest::withoutGlobalScopes()->create([
            'company_id' => $this->company->id,
            'employee_id' => $staffEmp->id,
            'leave_type_id' => $this->alType->id,
            'start_date' => '2026-12-01',
            'end_date' => '2026-12-01',
            'total_days' => 1,
            'reason' => 'Null Snapshot Leave',
            'status' => LeaveRequest::STATUS_APPROVED,
            'roster_snapshot' => null,
        ]);

        $oldShiftMoId = $this->shiftMo->id;
        $oldShiftAfId = $this->shiftAf->id;
        $oldDutyTagId = $dutyTag->id;
        $oldCreatorId = $this->adminUser->id;

        // Leave B: nested split-shift roster_snapshot with 2 distinct shifts, duty_tag_id, and created_by
        LeaveRequest::withoutGlobalScopes()->create([
            'company_id' => $this->company->id,
            'employee_id' => $staffEmp->id,
            'leave_type_id' => $this->dpType->id,
            'start_date' => '2026-12-08',
            'end_date' => '2026-12-08',
            'total_days' => 1,
            'reason' => 'Split Snapshot Leave',
            'status' => LeaveRequest::STATUS_APPROVED,
            'roster_snapshot' => [
                '2026-12-08' => [
                    'action' => 'overwritten',
                    'schedules' => [
                        [
                            'shift_id' => $oldShiftMoId,
                            'schedule_date' => '2026-12-08',
                            'custom_start_time' => null,
                            'custom_end_time' => null,
                            'effective_start_time' => '07:00:00',
                            'effective_end_time' => '15:00:00',
                            'duty_tag_id' => $oldDutyTagId,
                            'status' => 'published',
                            'notes' => 'Morning segment',
                            'created_by' => $oldCreatorId,
                        ],
                        [
                            'shift_id' => $oldShiftAfId,
                            'schedule_date' => '2026-12-08',
                            'custom_start_time' => null,
                            'custom_end_time' => null,
                            'effective_start_time' => '15:00:00',
                            'effective_end_time' => '23:00:00',
                            'duty_tag_id' => null,
                            'status' => 'published',
                            'notes' => 'Afternoon segment',
                            'created_by' => null,
                        ],
                    ],
                ],
            ],
        ]);

        $backupService = app(CompanyBackupService::class);
        $backupResult = $backupService->createBackup($this->company->fresh());
        $archivePath = $backupService->resolveBackupFilePath($this->company->fresh(), $backupResult['filename']);
        $this->assertNotNull($archivePath);

        $restoreService = app(CompanyRestoreService::class);
        $restoreService->restore($archivePath, $this->adminUser, $this->company->fresh());

        $restoredNullLeave = LeaveRequest::withoutGlobalScopes()
            ->where('company_id', $this->company->id)
            ->where('reason', 'Null Snapshot Leave')
            ->firstOrFail();
        $this->assertNull($restoredNullLeave->roster_snapshot);

        $restoredSplitLeave = LeaveRequest::withoutGlobalScopes()
            ->where('company_id', $this->company->id)
            ->where('reason', 'Split Snapshot Leave')
            ->firstOrFail();

        $newShiftMo = Shift::withoutGlobalScopes()->where('company_id', $this->company->id)->where('code', 'MO')->firstOrFail();
        $newShiftAf = Shift::withoutGlobalScopes()->where('company_id', $this->company->id)->where('code', 'AF')->firstOrFail();
        $newDutyTag = Tag::withoutGlobalScopes()->where('company_id', $this->company->id)->where('code', 'MOD_RESTORE')->firstOrFail();
        $newCreator = User::where('username', 'sqa.admin')->firstOrFail();

        $segments = $restoredSplitLeave->roster_snapshot['2026-12-08']['schedules'] ?? [];
        $this->assertCount(2, $segments);

        $this->assertNotSame($oldShiftMoId, $newShiftMo->id);
        $this->assertNotSame($oldShiftAfId, $newShiftAf->id);
        $this->assertNotSame($oldDutyTagId, $newDutyTag->id);

        $this->assertSame($newShiftMo->id, (int) $segments[0]['shift_id']);
        $this->assertSame($newDutyTag->id, (int) $segments[0]['duty_tag_id']);
        $this->assertSame($newCreator->id, (int) $segments[0]['created_by']);

        $this->assertSame($newShiftAf->id, (int) $segments[1]['shift_id']);
        $this->assertNull($segments[1]['duty_tag_id']);
        $this->assertNull($segments[1]['created_by']);
    }

    private function createUser(string $username, string $name, string $role): User
    {
        return User::create([
            'company_id' => $this->company->id,
            'name' => $name,
            'username' => $username,
            'email' => "{$username}@oatcake.test",
            'password' => Hash::make('password123'),
            'role' => $role,
            'is_active' => true,
        ]);
    }

    private function createEmployee(User $user, Department $dept, string $position): Employee
    {
        return Employee::withoutGlobalScopes()->create([
            'company_id' => $this->company->id,
            'user_id' => $user->id,
            'department_id' => $dept->id,
            'position' => $position,
            'join_date' => '2025-01-01',
            'status' => 'active',
        ]);
    }
}
