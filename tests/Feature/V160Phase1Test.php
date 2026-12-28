<?php

namespace Tests\Feature;

use App\Models\AttendanceReminderLog;
use App\Models\Company;
use App\Models\Department;
use App\Models\Employee;
use App\Models\LeaveLedgerEntry;
use App\Models\LeaveRequest;
use App\Models\LeaveType;
use App\Models\PushSubscription;
use App\Models\Shift;
use App\Models\User;
use App\Models\UserNotificationPreference;
use App\Models\WorkSchedule;
use App\Services\AttendanceReminderService;
use App\Services\LeaveApprovalService;
use App\Services\LeaveLedgerService;
use App\Services\LeaveRequestService;
use Carbon\Carbon;
use Database\Seeders\CompanySeeder;
use Database\Seeders\LeaveTypeSeeder;
use Database\Seeders\NovotelOrganizationSeeder;
use Database\Seeders\NovotelShiftSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

class V160Phase1Test extends TestCase
{
    use RefreshDatabase;

    protected Company $company;
    protected Department $foDept;
    protected User $adminUser;
    protected User $managerUser;
    protected Employee $managerEmp;
    protected User $staffUser;
    protected Employee $staffEmp;
    protected Shift $moShift;
    protected Shift $afShift;
    protected LeaveLedgerService $ledgerService;
    protected LeaveRequestService $leaveRequestService;
    protected LeaveApprovalService $approvalService;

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

        $this->moShift = Shift::withoutGlobalScopes()
            ->where('company_id', $this->company->id)
            ->where('code', 'MO')
            ->firstOrFail();

        $this->afShift = Shift::withoutGlobalScopes()
            ->where('company_id', $this->company->id)
            ->where('code', 'AF')
            ->firstOrFail();

        $this->adminUser = User::factory()->create([
            'company_id' => $this->company->id,
            'name' => 'Admin HR V160',
            'username' => 'admin.v160',
            'email' => 'admin.v160@novotelyia.com',
            'role' => 'admin_hr',
            'is_active' => true,
        ]);

        $this->managerUser = User::factory()->create([
            'company_id' => $this->company->id,
            'name' => 'Manager FO V160',
            'username' => 'mgr.v160',
            'email' => 'mgr.v160@novotelyia.com',
            'role' => 'manager',
            'is_active' => true,
        ]);

        $this->managerEmp = Employee::withoutGlobalScopes()->create([
            'company_id' => $this->company->id,
            'user_id' => $this->managerUser->id,
            'department_id' => $this->foDept->id,
            'position' => 'Front Office Manager',
            'join_date' => '2022-01-10',
            'status' => 'active',
        ]);

        $this->staffUser = User::factory()->create([
            'company_id' => $this->company->id,
            'name' => 'Staff FO V160',
            'username' => 'staff.v160',
            'email' => 'staff.v160@novotelyia.com',
            'role' => 'user',
            'is_active' => true,
        ]);

        $this->staffEmp = Employee::withoutGlobalScopes()->create([
            'company_id' => $this->company->id,
            'user_id' => $this->staffUser->id,
            'department_id' => $this->foDept->id,
            'manager_id' => $this->managerEmp->id,
            'position' => 'Guest Service Agent',
            'join_date' => '2024-02-01',
            'status' => 'active',
        ]);

        $this->ledgerService = app(LeaveLedgerService::class);
        $this->leaveRequestService = app(LeaveRequestService::class);
        $this->approvalService = app(LeaveApprovalService::class);
    }

    public function test_manual_off_labels_cleaned_while_leave_dp_badge_remains_accurate(): void
    {
        Carbon::setTestNow(Carbon::create(2026, 12, 10, 9, 0, 0, 'Asia/Jakarta'));

        $dpType = LeaveType::findByCode('DP', $this->company->id);
        $this->assertNotNull($dpType);
        $this->assertSame('DP', $dpType->code);
        $this->assertSame('Day Off Payment (DP)', $dpType->name);

        // Dictionary assertions (id & en)
        foreach (['id', 'en'] as $locale) {
            app()->setLocale($locale);
            $rosterDict = require lang_path("{$locale}/roster.php");
            $this->assertArrayNotHasKey('day_off_dp', $rosterDict);
            $this->assertArrayHasKey('day_off_label', $rosterDict);
            $this->assertStringNotContainsStringIgnoringCase('dp', $rosterDict['day_off_label']);
            $this->assertStringNotContainsStringIgnoringCase('libur dp', $rosterDict['day_off_tooltip']);
            $this->assertStringNotContainsStringIgnoringCase('day of payment', $rosterDict['day_off_tooltip']);
            $this->assertStringNotContainsStringIgnoringCase('dp', $rosterDict['day_off_tooltip']);
        }

        $manualOff = WorkSchedule::withoutGlobalScopes()->create([
            'company_id' => $this->company->id,
            'employee_id' => $this->staffEmp->id,
            'shift_id' => null,
            'schedule_date' => Carbon::today('Asia/Jakarta')->addDays(1)->toDateString(),
            'status' => 'published',
            'notes' => null,
        ]);

        // WorkSchedule::toMatrixPayload() clean label in ID & EN
        app()->setLocale('id');
        $payloadId = $manualOff->toMatrixPayload();
        $this->assertSame('OFF', $payloadId['shift_code']);
        $this->assertSame('Hari Libur', $payloadId['shift_name']);
        $this->assertStringNotContainsStringIgnoringCase('DP', $payloadId['shift_name']);

        app()->setLocale('en');
        $payloadEn = $manualOff->toMatrixPayload();
        $this->assertSame('OFF', $payloadEn['shift_code']);
        $this->assertSame('Day Off', $payloadEn['shift_name']);
        $this->assertStringNotContainsStringIgnoringCase('DP', $payloadEn['shift_name']);

        // Approved DP leave schedule MUST preserve OFF • DP metadata
        $dpDate = Carbon::today('Asia/Jakarta')->addDays(2)->toDateString();
        $this->ledgerService->recordCredit($this->staffEmp, $dpType, 2, [
            'notes' => 'Holiday compensation credit',
        ]);
        $dpLeave = $this->leaveRequestService->submitRequest($this->staffEmp, [
            'leave_type_id' => $dpType->id,
            'start_date' => $dpDate,
            'end_date' => $dpDate,
            'reason' => 'Menggunakan hak DP',
        ]);
        $dpLeave = $this->approvalService->approveTier1($dpLeave, $this->managerUser);
        $this->approvalService->approveTier2($dpLeave, $this->adminUser);

        $lockedDpSchedule = WorkSchedule::withoutGlobalScopes()
            ->where('employee_id', $this->staffEmp->id)
            ->whereDate('schedule_date', $dpDate)
            ->firstOrFail();

        $dpPayload = $lockedDpSchedule->toMatrixPayload();
        $this->assertTrue($dpPayload['is_leave_locked']);
        $this->assertSame('DP', $dpPayload['leave_code']);
        $this->assertSame('OFF • DP', $dpPayload['leave_label']);
        $this->assertStringContainsString('Day Off Payment (DP)', (string) $dpPayload['leave_remarks']);

        // PWA offline snapshot returns clean label for manual OFF & preserves leave label for LEAVE:DP
        app()->setLocale('id');
        $snapshotResp = $this->actingAs($this->staffUser)
            ->getJson('/pwa/offline-snapshot')
            ->assertOk();

        $upcoming = collect($snapshotResp->json('upcoming_schedules'));
        $snapManual = $upcoming->firstWhere('date', $manualOff->schedule_date->toDateString());
        $snapDp = $upcoming->firstWhere('date', $dpDate);
        $this->assertNotNull($snapManual);
        $this->assertSame('Hari Libur', $snapManual['shift_name']);
        $this->assertNotNull($snapDp);
        $this->assertSame('OFF • DP', $snapDp['leave_label']);

        // Roster Blade HTML & matrix payload checks in both locales
        foreach (['id', 'en'] as $locale) {
            $this->adminUser->update(['locale' => $locale]);
            app()->setLocale($locale);
            $rosterResp = $this->actingAs($this->adminUser)
                ->get(route('roster.index', [
                    'month' => Carbon::today('Asia/Jakarta')->month,
                    'year' => Carbon::today('Asia/Jakarta')->year,
                ]))
                ->assertOk();

            $html = $rosterResp->getContent();
            $this->assertStringNotContainsStringIgnoringCase('libur dp', $html);
            $this->assertStringNotContainsStringIgnoringCase('day off (dp)', $html);
            $this->assertStringNotContainsStringIgnoringCase('day of payment', $html);
            $this->assertStringNotContainsString("sched.is_off ? 'DP'", $html);

            $matrix = $rosterResp->viewData('schedulesMatrix');
            $dpEntry = $matrix[$this->staffEmp->id][$dpDate][0] ?? null;
            $this->assertNotNull($dpEntry);
            $this->assertTrue($dpEntry['is_leave_locked']);
            $this->assertSame('DP', $dpEntry['leave_code']);
            $this->assertSame('OFF • DP', $dpEntry['leave_label']);
            $this->assertStringContainsString('Day Off Payment (DP)', (string) $dpEntry['leave_remarks']);

            $manualDateStr = $manualOff->schedule_date->toDateString();
            $manualEntry = $matrix[$this->staffEmp->id][$manualDateStr][0] ?? null;
            $this->assertNotNull($manualEntry);
            $this->assertTrue($manualEntry['is_off']);
            $this->assertFalse($manualEntry['is_leave_locked']);
            $this->assertSame('OFF', $manualEntry['shift_code']);
            $this->assertSame($locale === 'id' ? 'Hari Libur' : 'Day Off', $manualEntry['shift_name']);
        }
    }

    public function test_day_off_payment_terminology_replaced_across_dictionaries_and_views(): void
    {
        $this->assertSame('Day Off Payment (DP)', LeaveType::STANDARD_TYPES['DP']['name']);
        $this->assertSame('DP', LeaveType::STANDARD_TYPES['DP']['code']);

        // Verify zero "day of payment" in any lang/id or lang/en file
        foreach (['id', 'en'] as $locale) {
            foreach (File::files(lang_path($locale)) as $file) {
                $content = file_get_contents($file->getPathname());
                $this->assertDoesNotMatchRegularExpression(
                    '/day\s+of\s+payment/i',
                    (string) $content,
                    "Found legacy 'Day of Payment' in lang/{$locale}/{$file->getFilename()}"
                );
            }
        }

        $dpType = LeaveType::findByCode('DP', $this->company->id);
        $credit = $this->ledgerService->recordCredit($this->staffEmp, $dpType, 3, [
            'notes' => 'Legacy DP balance test',
        ]);
        $this->assertSame(3, $this->ledgerService->getBalance($this->staffEmp, 'DP'));
        $this->assertSame($dpType->id, $credit->leave_type_id);

        $dpReq = $this->leaveRequestService->submitRequest($this->staffEmp, [
            'leave_type_id' => $dpType->id,
            'start_date' => '2026-12-29',
            'end_date' => '2026-12-29',
            'reason' => 'Uji istilah Day Off Payment',
        ]);

        // Leave index page
        $leaveHtml = $this->actingAs($this->adminUser)
            ->get(route('leave.index'))
            ->assertOk()
            ->getContent();
        $this->assertStringNotContainsStringIgnoringCase('Day of Payment', $leaveHtml);
        $this->assertStringContainsString('Day Off Payment (DP)', $leaveHtml);

        // Leave print receipt
        $printHtml = $this->actingAs($this->adminUser)
            ->get(route('leave.print', $dpReq))
            ->assertOk()
            ->getContent();
        $this->assertStringNotContainsStringIgnoringCase('Day of Payment', $printHtml);
        $this->assertStringContainsString('Day Off Payment (DP)', $printHtml);

        // Dashboard
        $dashHtml = $this->actingAs($this->staffUser)
            ->get(route('dashboard'))
            ->assertOk()
            ->getContent();
        $this->assertStringNotContainsStringIgnoringCase('Day of Payment', $dashHtml);
        $this->assertStringContainsString('Day Off Payment', $dashHtml);

        // Company settings
        $settingsHtml = $this->actingAs($this->adminUser)
            ->get(route('settings.company'))
            ->assertOk()
            ->getContent();
        $this->assertStringNotContainsStringIgnoringCase('Day of Payment', $settingsHtml);
        $this->assertStringContainsString('Day Off Payment', $settingsHtml);
    }

    public function test_leave_approval_uses_builtin_off_and_never_creates_shift_rows(): void
    {
        // NovotelShiftSeeder intentionally does NOT seed an OFF shift
        $this->assertSame(
            0,
            Shift::withoutGlobalScopes()->where('company_id', $this->company->id)->where('code', 'OFF')->count()
        );
        $shiftCountBefore = Shift::withoutGlobalScopes()
            ->where('company_id', $this->company->id)
            ->count();

        $alType = LeaveType::findByCode('AL', $this->company->id);
        $this->ledgerService->recordAccrual($this->staffEmp, $alType, 12, ['accrual_year' => 2026]);

        $leaveReq = $this->leaveRequestService->submitRequest($this->staffEmp, [
            'leave_type_id' => $alType->id,
            'start_date' => '2026-12-20',
            'end_date' => '2026-12-21',
            'reason' => 'Cuti tahunan tanpa membuat shift OFF baru',
        ]);

        $leaveReq = $this->approvalService->approveTier1($leaveReq, $this->managerUser, 'Approved Tier 1');
        $leaveReq = $this->approvalService->approveTier2($leaveReq, $this->adminUser, 'Approved Tier 2');

        $this->assertSame(LeaveRequest::STATUS_APPROVED, $leaveReq->status);
        $this->assertSame(
            $shiftCountBefore,
            Shift::withoutGlobalScopes()->where('company_id', $this->company->id)->count()
        );
        $this->assertSame(
            0,
            Shift::withoutGlobalScopes()->where('company_id', $this->company->id)->where('code', 'OFF')->count()
        );

        foreach (['2026-12-20', '2026-12-21'] as $dateStr) {
            $ws = WorkSchedule::withoutGlobalScopes()
                ->where('company_id', $this->company->id)
                ->where('employee_id', $this->staffEmp->id)
                ->whereDate('schedule_date', $dateStr)
                ->firstOrFail();

            $this->assertNull($ws->shift_id);
            $this->assertTrue($ws->isOff());
            $this->assertTrue($ws->isLockedLeave());
            $this->assertSame('published', $ws->status);
            $this->assertStringStartsWith("LEAVE:AL:{$leaveReq->id}|", (string) $ws->notes);
        }
    }

    public function test_rollback_and_cancellation_restore_overwritten_schedules_and_delete_temp_off_rows(): void
    {
        Carbon::setTestNow(Carbon::create(2026, 12, 1, 9, 0, 0, 'Asia/Jakarta'));

        $alType = LeaveType::findByCode('AL', $this->company->id);
        $this->ledgerService->recordAccrual($this->staffEmp, $alType, 12, ['accrual_year' => 2026]);
        $shiftCountBefore = Shift::withoutGlobalScopes()->where('company_id', $this->company->id)->count();

        // Day 1: Single published MO shift
        WorkSchedule::withoutGlobalScopes()->create([
            'company_id' => $this->company->id,
            'employee_id' => $this->staffEmp->id,
            'shift_id' => $this->moShift->id,
            'schedule_date' => '2026-12-10',
            'custom_start_time' => '07:00:00',
            'custom_end_time' => '15:00:00',
            'status' => 'published',
            'notes' => 'Original MO',
        ]);

        // Day 2: Split published shifts (MO + AF)
        WorkSchedule::withoutGlobalScopes()->create([
            'company_id' => $this->company->id,
            'employee_id' => $this->staffEmp->id,
            'shift_id' => $this->moShift->id,
            'schedule_date' => '2026-12-11',
            'custom_start_time' => '07:00:00',
            'custom_end_time' => '11:00:00',
            'status' => 'published',
            'notes' => 'Split A',
        ]);
        WorkSchedule::withoutGlobalScopes()->create([
            'company_id' => $this->company->id,
            'employee_id' => $this->staffEmp->id,
            'shift_id' => $this->afShift->id,
            'schedule_date' => '2026-12-11',
            'custom_start_time' => '15:00:00',
            'custom_end_time' => '19:00:00',
            'status' => 'published',
            'notes' => 'Split B',
        ]);

        // Day 3: Empty (no schedule row)
        // Day 4: Manual published OFF (shift_id = null, notes = null)
        WorkSchedule::withoutGlobalScopes()->create([
            'company_id' => $this->company->id,
            'employee_id' => $this->staffEmp->id,
            'shift_id' => null,
            'schedule_date' => '2026-12-13',
            'status' => 'published',
            'notes' => null,
        ]);

        $leaveReq = $this->leaveRequestService->submitRequest($this->staffEmp, [
            'leave_type_id' => $alType->id,
            'start_date' => '2026-12-10',
            'end_date' => '2026-12-13',
            'reason' => 'Uji rollback & restore snapshot',
        ]);

        // Day 4 is regular published OFF, so effective days = 3
        $this->assertSame(3, (int) $leaveReq->total_days);

        $leaveReq = $this->approvalService->approveTier1($leaveReq, $this->managerUser);
        $leaveReq = $this->approvalService->approveTier2($leaveReq, $this->adminUser);

        $this->assertNotNull($leaveReq->roster_snapshot);
        $this->assertSame('overwritten', $leaveReq->roster_snapshot['2026-12-10']['action']);
        $this->assertSame('overwritten', $leaveReq->roster_snapshot['2026-12-11']['action']);
        $this->assertCount(2, $leaveReq->roster_snapshot['2026-12-11']['schedules']);
        $this->assertSame('created', $leaveReq->roster_snapshot['2026-12-12']['action']);
        $this->assertArrayNotHasKey('2026-12-13', $leaveReq->roster_snapshot);

        // Day 1-3 are locked built-in OFF; Day 4 manual OFF stays untouched
        foreach (['2026-12-10', '2026-12-11', '2026-12-12'] as $d) {
            $ws = WorkSchedule::withoutGlobalScopes()
                ->where('employee_id', $this->staffEmp->id)
                ->whereDate('schedule_date', $d)
                ->firstOrFail();
            $this->assertNull($ws->shift_id);
            $this->assertTrue($ws->isLockedLeave());
        }
        $day4 = WorkSchedule::withoutGlobalScopes()
            ->where('employee_id', $this->staffEmp->id)
            ->whereDate('schedule_date', '2026-12-13')
            ->firstOrFail();
        $this->assertNull($day4->shift_id);
        $this->assertNull($day4->notes);
        $this->assertFalse($day4->isLockedLeave());

        // Rollback approval (approved -> pending_hr)
        $rolledBack = $this->approvalService->rollbackApproval($leaveReq, $this->adminUser, 'Revisi operasional cuti');
        $this->assertSame(LeaveRequest::STATUS_PENDING_HR, $rolledBack->status);
        $this->assertNull($rolledBack->roster_snapshot);
        $this->assertSame($shiftCountBefore, Shift::withoutGlobalScopes()->where('company_id', $this->company->id)->count());

        // Day 1 restored to Original MO
        $restoredDay1 = WorkSchedule::withoutGlobalScopes()
            ->where('employee_id', $this->staffEmp->id)
            ->whereDate('schedule_date', '2026-12-10')
            ->get();
        $this->assertCount(1, $restoredDay1);
        $this->assertSame($this->moShift->id, $restoredDay1[0]->shift_id);
        $this->assertSame('Original MO', $restoredDay1[0]->notes);
        $this->assertSame('published', $restoredDay1[0]->status);

        // Day 2 restored to both split segments (MO + AF)
        $restoredDay2 = WorkSchedule::withoutGlobalScopes()
            ->where('employee_id', $this->staffEmp->id)
            ->whereDate('schedule_date', '2026-12-11')
            ->orderBy('custom_start_time')
            ->get();
        $this->assertCount(2, $restoredDay2);
        $this->assertSame($this->moShift->id, $restoredDay2[0]->shift_id);
        $this->assertSame('Split A', $restoredDay2[0]->notes);
        $this->assertSame($this->afShift->id, $restoredDay2[1]->shift_id);
        $this->assertSame('Split B', $restoredDay2[1]->notes);

        // Day 3 temporary OFF row completely removed (no orphan OFF!)
        $this->assertSame(
            0,
            WorkSchedule::withoutGlobalScopes()
                ->where('employee_id', $this->staffEmp->id)
                ->whereDate('schedule_date', '2026-12-12')
                ->count()
        );

        // Day 4 manual OFF remains intact
        $day4After = WorkSchedule::withoutGlobalScopes()
            ->where('employee_id', $this->staffEmp->id)
            ->whereDate('schedule_date', '2026-12-13')
            ->firstOrFail();
        $this->assertNull($day4After->shift_id);
        $this->assertNull($day4After->notes);

        // Reject the rolled-back pending_hr request so we can test cancelRequest() on the same schedule fixtures
        $this->approvalService->reject($rolledBack, $this->adminUser, 'Ditolak untuk uji skenario batal');

        // Also verify cancelRequest() restores overwritten shift & deletes empty temp OFF
        $leaveReq2 = $this->leaveRequestService->submitRequest($this->staffEmp, [
            'leave_type_id' => $alType->id,
            'start_date' => '2026-12-10',
            'end_date' => '2026-12-12',
            'reason' => 'Uji batal cuti disetujui',
        ]);
        $leaveReq2 = $this->approvalService->approveTier1($leaveReq2, $this->managerUser);
        $leaveReq2 = $this->approvalService->approveTier2($leaveReq2, $this->adminUser);

        $cancelled = $this->leaveRequestService->cancelRequest($leaveReq2, 'Staf membatalkan cuti', $this->staffUser);
        $this->assertSame(LeaveRequest::STATUS_CANCELLED, $cancelled->status);
        $this->assertNull($cancelled->roster_snapshot);
        $this->assertSame($shiftCountBefore, Shift::withoutGlobalScopes()->where('company_id', $this->company->id)->count());

        $cancelDay1 = WorkSchedule::withoutGlobalScopes()
            ->where('employee_id', $this->staffEmp->id)
            ->whereDate('schedule_date', '2026-12-10')
            ->firstOrFail();
        $this->assertSame($this->moShift->id, $cancelDay1->shift_id);
        $this->assertSame('Original MO', $cancelDay1->notes);

        $this->assertSame(
            0,
            WorkSchedule::withoutGlobalScopes()
                ->where('employee_id', $this->staffEmp->id)
                ->whereDate('schedule_date', '2026-12-12')
                ->count()
        );
    }

    public function test_approved_leave_schedule_compatible_with_dashboard_and_attendance_reminders(): void
    {
        Queue::fake();

        $now = Carbon::create(2026, 12, 28, 7, 0, 0, 'Asia/Jakarta');
        Carbon::setTestNow($now);

        $alType = LeaveType::findByCode('AL', $this->company->id);
        $this->ledgerService->recordAccrual($this->staffEmp, $alType, 12, ['accrual_year' => 2026]);

        // Give staff a published MO shift today (07:00-15:00) and push subscription + reminder preference
        WorkSchedule::withoutGlobalScopes()->create([
            'company_id' => $this->company->id,
            'employee_id' => $this->staffEmp->id,
            'shift_id' => $this->moShift->id,
            'schedule_date' => $now->toDateString(),
            'status' => 'published',
        ]);

        UserNotificationPreference::query()->create([
            'user_id' => $this->staffUser->id,
            'clock_in_reminder_enabled' => true,
            'clock_in_reminder_offset_minutes' => 0,
            'clock_out_reminder_enabled' => true,
            'clock_out_reminder_offset_minutes' => 0,
        ]);

        PushSubscription::withoutGlobalScopes()->create([
            'company_id' => $this->company->id,
            'user_id' => $this->staffUser->id,
            'endpoint' => 'https://fcm.googleapis.com/fcm/send/v160-test-endpoint',
            'endpoint_hash' => hash('sha256', 'https://fcm.googleapis.com/fcm/send/v160-test-endpoint'),
            'public_key' => 'test-public-key',
            'auth_token' => 'test-auth-token',
            'content_encoding' => 'aes128gcm',
        ]);

        // Approve leave covering today
        $leaveReq = $this->leaveRequestService->submitRequest($this->staffEmp, [
            'leave_type_id' => $alType->id,
            'start_date' => $now->toDateString(),
            'end_date' => $now->toDateString(),
            'reason' => 'Cuti hari ini',
        ]);
        $leaveReq = $this->approvalService->approveTier1($leaveReq, $this->managerUser);
        $this->approvalService->approveTier2($leaveReq, $this->adminUser);

        $ws = WorkSchedule::withoutGlobalScopes()
            ->where('employee_id', $this->staffEmp->id)
            ->whereDate('schedule_date', $now->toDateString())
            ->firstOrFail();

        $this->assertNull($ws->shift_id);
        $this->assertTrue($ws->isOff());

        // Excluded from Dashboard Today's Schedules JSON payload
        $dashResp = $this->actingAs($this->adminUser)
            ->getJson(route('dashboard'))
            ->assertOk();

        $scheduledEmpIds = collect($dashResp->json('schedules'))->pluck('employee_id')->all();
        $this->assertNotContains($this->staffEmp->id, $scheduledEmpIds);

        // Excluded from AttendanceReminderService / attendance:send-reminders
        $stats = app(AttendanceReminderService::class)->dispatchForCompany($this->company, $now);
        $this->assertSame(0, $stats['clock_in_sent']);
        $this->assertSame(0, $stats['clock_out_sent']);
        $this->assertSame(0, AttendanceReminderLog::query()->where('work_schedule_id', $ws->id)->count());

        $this->artisan('attendance:send-reminders')->assertExitCode(0);
        $this->assertSame(0, AttendanceReminderLog::query()->where('work_schedule_id', $ws->id)->count());
    }
}
