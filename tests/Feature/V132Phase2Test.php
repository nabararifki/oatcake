<?php

namespace Tests\Feature;

use App\Models\AuditLog;
use App\Models\Company;
use App\Models\Department;
use App\Models\Employee;
use App\Models\LeaveLedgerEntry;
use App\Models\LeaveRequest;
use App\Models\LeaveRequestApproval;
use App\Models\LeaveType;
use App\Models\Shift;
use App\Models\Tag;
use App\Models\User;
use App\Models\WorkSchedule;
use App\Services\LeaveApprovalService;
use App\Services\LeaveLedgerService;
use App\Services\LeaveRequestService;
use Carbon\Carbon;
use Database\Seeders\CompanySeeder;
use Database\Seeders\LeaveTypeSeeder;
use Database\Seeders\NovotelOrganizationSeeder;
use Database\Seeders\NovotelShiftSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

class V132Phase2Test extends TestCase
{
    use RefreshDatabase;

    protected Company $companyA;
    protected Company $companyB;
    protected Department $foDeptA;
    protected Department $execDeptA;
    protected Department $deptB;
    protected User $superAdmin;
    protected User $superUserA;
    protected User $superUserB;
    protected User $hrUserA;
    protected User $managerUserA;
    protected Employee $managerEmpA;
    protected User $supervisorUserA;
    protected Employee $supervisorEmpA;
    protected User $staffUserA;
    protected Employee $staffEmpA;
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

        $this->companyA = Company::where('code', 'NOVOTEL-YIA')->firstOrFail();
        $this->companyB = Company::create([
            'code' => 'IBIS-YIA',
            'name' => 'Ibis Yogyakarta International Airport',
            'latitude' => -7.9050000,
            'longitude' => 110.0580000,
            'geofence_radius' => 150,
            'geofence_radius_meters' => 150,
            'timezone' => 'Asia/Jakarta',
            'is_active' => true,
        ]);

        $this->foDeptA = Department::withoutGlobalScopes()
            ->where('company_id', $this->companyA->id)
            ->where('code', 'FO')
            ->firstOrFail();

        $this->execDeptA = Department::withoutGlobalScopes()->create([
            'company_id' => $this->companyA->id,
            'code' => 'EXEC',
            'name' => 'Executive Office',
            'is_operational' => false,
            'min_staff_per_shift' => 1,
            'is_executive_oversight' => true,
        ]);

        $this->deptB = Department::withoutGlobalScopes()->create([
            'company_id' => $this->companyB->id,
            'code' => 'FO',
            'name' => 'Front Office B',
            'is_operational' => true,
            'min_staff_per_shift' => 1,
            'is_executive_oversight' => false,
        ]);

        $this->superAdmin = User::factory()->create([
            'company_id' => null,
            'name' => 'Root Super Admin',
            'username' => 'root_super_admin',
            'email' => 'root@oatcake.test',
            'password' => Hash::make('Password123!'),
            'role' => 'super_admin',
            'is_active' => true,
        ]);

        $this->superUserA = User::factory()->create([
            'company_id' => $this->companyA->id,
            'name' => 'Owner Super User A',
            'username' => 'owner_a',
            'email' => 'owner.a@novotelyia.com',
            'role' => 'super_user',
            'is_active' => true,
        ]);

        $this->superUserB = User::factory()->create([
            'company_id' => $this->companyB->id,
            'name' => 'Owner Super User B',
            'username' => 'owner_b',
            'email' => 'owner.b@ibisyia.com',
            'role' => 'super_user',
            'is_active' => true,
        ]);

        $this->hrUserA = User::factory()->create([
            'company_id' => $this->companyA->id,
            'name' => 'Dewi HRD',
            'username' => 'dewi_hr_p2',
            'email' => 'dewi.hr.p2@novotelyia.com',
            'role' => 'admin_hr',
            'signature_path' => 'branding/signatures/hr/hr_sig.png',
            'is_active' => true,
        ]);
        Employee::withoutGlobalScopes()->create([
            'company_id' => $this->companyA->id,
            'user_id' => $this->hrUserA->id,
            'department_id' => $this->execDeptA->id,
            'position' => 'HR Manager',
            'join_date' => '2022-01-01',
            'status' => 'active',
        ]);

        $this->managerUserA = User::factory()->create([
            'company_id' => $this->companyA->id,
            'name' => 'Hendra FO Manager',
            'username' => 'hendra_mgr_p2',
            'email' => 'hendra.mgr.p2@novotelyia.com',
            'role' => 'manager',
            'signature_path' => 'branding/signatures/manager/mgr_sig.png',
            'is_active' => true,
        ]);
        $this->managerEmpA = Employee::withoutGlobalScopes()->create([
            'company_id' => $this->companyA->id,
            'user_id' => $this->managerUserA->id,
            'department_id' => $this->foDeptA->id,
            'manager_id' => null,
            'position' => 'Front Office Manager',
            'join_date' => '2022-05-01',
            'status' => 'active',
        ]);
        $hodTag = Tag::withoutGlobalScopes()
            ->where('company_id', $this->companyA->id)
            ->where('code', 'HOD')
            ->firstOrFail();
        $this->managerEmpA->tags()->syncWithoutDetaching([$hodTag->id]);

        $this->supervisorUserA = User::factory()->create([
            'company_id' => $this->companyA->id,
            'name' => 'Raka FO Supervisor',
            'username' => 'raka_spv_p2',
            'email' => 'raka.spv.p2@novotelyia.com',
            'role' => 'admin_staff',
            'is_active' => true,
        ]);
        $this->supervisorEmpA = Employee::withoutGlobalScopes()->create([
            'company_id' => $this->companyA->id,
            'user_id' => $this->supervisorUserA->id,
            'department_id' => $this->foDeptA->id,
            'manager_id' => $this->managerEmpA->id,
            'position' => 'Duty Supervisor',
            'join_date' => '2023-03-01',
            'status' => 'active',
        ]);

        $this->staffUserA = User::factory()->create([
            'company_id' => $this->companyA->id,
            'name' => 'Citra Guest Agent',
            'username' => 'citra_staff_p2',
            'email' => 'citra.staff.p2@novotelyia.com',
            'role' => 'user',
            'signature_path' => 'branding/signatures/staff/staff_sig.png',
            'is_active' => true,
        ]);
        $this->staffEmpA = Employee::withoutGlobalScopes()->create([
            'company_id' => $this->companyA->id,
            'user_id' => $this->staffUserA->id,
            'department_id' => $this->foDeptA->id,
            'manager_id' => $this->managerEmpA->id,
            'position' => 'Guest Service Agent',
            'join_date' => '2024-01-10',
            'status' => 'active',
        ]);

        $this->ledgerService = app(LeaveLedgerService::class);
        $this->leaveRequestService = app(LeaveRequestService::class);
        $this->approvalService = app(LeaveApprovalService::class);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    public function test_rollback_approved_to_pending_hr_for_future_running_and_past_leave_restores_multi_bucket_fifo_cleans_roster_logs_audit_and_supports_reapproval(): void
    {
        Carbon::setTestNow(Carbon::create(2026, 6, 1, 9, 0, 0, 'Asia/Jakarta'));

        $dpType = LeaveType::findByCode('DP', $this->companyA->id);
        $morningShift = Shift::withoutGlobalScopes()
            ->where('company_id', $this->companyA->id)
            ->where('code', '!=', 'OFF')
            ->firstOrFail();

        // Multi-bucket credits: Bucket A (2 days, exp 2026-07-15) + Bucket B (5 days, exp 2026-08-30)
        $bucketA = $this->ledgerService->recordCredit($this->staffEmpA, $dpType, 2, [
            'expires_at' => '2026-07-15',
            'notes' => 'DP Bucket A',
        ]);
        $bucketB = $this->ledgerService->recordCredit($this->staffEmpA, $dpType, 5, [
            'expires_at' => '2026-08-30',
            'notes' => 'DP Bucket B',
        ]);

        // Pre-populate published work schedules for future (Jun 20-22), running (Jun 10-11), and past (Jun 3-4)
        foreach (['2026-06-03', '2026-06-04', '2026-06-10', '2026-06-11', '2026-06-20', '2026-06-21', '2026-06-22'] as $date) {
            WorkSchedule::withoutGlobalScopes()->create([
                'company_id' => $this->companyA->id,
                'employee_id' => $this->staffEmpA->id,
                'shift_id' => $morningShift->id,
                'schedule_date' => $date,
                'status' => 'published',
            ]);
        }

        // 1. Future leave (3 days: consumes 2 from Bucket A + 1 from Bucket B)
        $futureReq = $this->leaveRequestService->submitRequest($this->staffEmpA, [
            'leave_type_id' => $dpType->id,
            'start_date' => '2026-06-20',
            'end_date' => '2026-06-22',
            'reason' => 'Cuti DP masa depan 3 hari.',
        ], null, $this->staffUserA);
        $futureReq = $this->approvalService->approveTier1($futureReq, $this->managerUserA, 'OK Tier 1');
        $futureReq = $this->approvalService->approveTier2($futureReq, $this->hrUserA, 'OK Tier 2');

        $this->assertSame(0, $bucketA->fresh()->remaining_amount);
        $this->assertSame(4, $bucketB->fresh()->remaining_amount);
        $this->assertSame(4, $this->ledgerService->getBalance($this->staffEmpA, $dpType));

        // Rollback future leave (approved -> pending_hr)
        $this->actingAs($this->superUserA)
            ->postJson(route('leave.rollbackApproval', $futureReq), [
                'reason' => 'Revisi jadwal operasional mendadak oleh manajemen.',
            ])
            ->assertOk()
            ->assertJsonPath('data.previous_status', LeaveRequest::STATUS_APPROVED)
            ->assertJsonPath('data.status', LeaveRequest::STATUS_PENDING_HR)
            ->assertJsonPath('data.ledger_entry_id', null)
            ->assertJsonPath('data.hr_approved_by', null);

        $futureReq->refresh();
        $this->assertSame(LeaveRequest::STATUS_PENDING_HR, $futureReq->status);
        $this->assertNull($futureReq->hr_approved_by);
        $this->assertNull($futureReq->hr_approved_at);
        $this->assertSame($this->managerUserA->id, $futureReq->manager_approved_by);
        $this->assertNull($futureReq->ledger_entry_id);

        // Multi-bucket exact restoration without hard-deleting historical debit or approval rows
        $this->assertSame(2, $bucketA->fresh()->remaining_amount);
        $this->assertSame(5, $bucketB->fresh()->remaining_amount);
        $this->assertSame(7, $this->ledgerService->getBalance($this->staffEmpA, $dpType));
        $this->assertSame(1, LeaveLedgerEntry::withoutGlobalScopes()->where('reference_type', 'leave_approval_rollback')->where('reference_id', $futureReq->id)->count());
        $this->assertDatabaseHas('leave_request_approvals', [
            'leave_request_id' => $futureReq->id,
            'tier' => LeaveRequestApproval::TIER_HR,
            'action' => LeaveRequestApproval::ACTION_APPROVED,
        ]);
        $this->assertDatabaseHas('leave_request_approvals', [
            'leave_request_id' => $futureReq->id,
            'tier' => LeaveRequestApproval::TIER_HR,
            'action' => LeaveRequestApproval::ACTION_REVOKED,
            'approver_id' => $this->superUserA->id,
        ]);
        $this->assertDatabaseHas('audit_logs', [
            'company_id' => $this->companyA->id,
            'auditable_type' => 'leave_request',
            'auditable_id' => $futureReq->id,
            'event_type' => 'approval_revoked',
        ]);

        // Roster LEAVE: locks for futureReq removed
        $this->assertFalse(
            WorkSchedule::withoutGlobalScopes()
                ->where('employee_id', $this->staffEmpA->id)
                ->where('notes', 'like', "LEAVE:%:{$futureReq->id}|%")
                ->exists()
        );

        // 2. Running leave & Past leave emergency override + re-approval & rejection compatibility
        $runningReq = $this->leaveRequestService->submitRequest($this->staffEmpA, [
            'leave_type_id' => $dpType->id,
            'start_date' => '2026-06-10',
            'end_date' => '2026-06-11',
            'reason' => 'Cuti DP yang akan sedang berjalan.',
        ], null, $this->staffUserA);
        $runningReq = $this->approvalService->approveTier1($runningReq, $this->managerUserA);
        $runningReq = $this->approvalService->approveTier2($runningReq, $this->hrUserA);

        $pastReq = $this->leaveRequestService->submitRequest($this->staffEmpA, [
            'leave_type_id' => $dpType->id,
            'start_date' => '2026-06-03',
            'end_date' => '2026-06-04',
            'reason' => 'Cuti DP yang akan sudah lewat.',
        ], null, $this->staffUserA);
        $pastReq = $this->approvalService->approveTier1($pastReq, $this->managerUserA);
        $pastReq = $this->approvalService->approveTier2($pastReq, $this->hrUserA);

        $this->assertSame(3, $this->ledgerService->getBalance($this->staffEmpA, $dpType));

        // Advance time to 2026-06-10 (runningReq is currently running; pastReq is already in the past)
        Carbon::setTestNow(Carbon::create(2026, 6, 10, 14, 0, 0, 'Asia/Jakarta'));

        $this->actingAs($this->superUserA)
            ->postJson(route('leave.rollbackApproval', $runningReq), ['reason' => 'Darurat operasional cuti berjalan.'])
            ->assertOk()
            ->assertJsonPath('data.status', LeaveRequest::STATUS_PENDING_HR);

        $this->actingAs($this->superUserA)
            ->postJson(route('leave.rollbackApproval', $pastReq), ['reason' => 'Koreksi data cuti lampau.'])
            ->assertOk()
            ->assertJsonPath('data.status', LeaveRequest::STATUS_PENDING_HR);

        $this->assertSame(7, $this->ledgerService->getBalance($this->staffEmpA, $dpType));

        // Re-approve past leave & reject running leave without validation error
        $this->actingAs($this->hrUserA)
            ->postJson(route('leave.approveTier2', $pastReq), ['notes' => 'Disahkan ulang setelah audit.'])
            ->assertOk()
            ->assertJsonPath('data.status', LeaveRequest::STATUS_APPROVED);

        $this->assertSame(5, $this->ledgerService->getBalance($this->staffEmpA, $dpType));
        $this->assertSame(
            2,
            WorkSchedule::withoutGlobalScopes()
                ->where('employee_id', $this->staffEmpA->id)
                ->where('notes', 'like', "LEAVE:%:{$pastReq->id}|%")
                ->count()
        );

        $this->actingAs($this->hrUserA)
            ->postJson(route('leave.reject', $runningReq), ['reason' => 'Ditolak ulang pasca rollback darurat.'])
            ->assertOk()
            ->assertJsonPath('data.status', LeaveRequest::STATUS_REJECTED);
    }

    public function test_rollback_with_expired_source_buckets_prevents_phantom_balance_and_keeps_prune_expired_consistent(): void
    {
        Carbon::setTestNow(Carbon::create(2026, 6, 1, 9, 0, 0, 'Asia/Jakarta'));
        $dpType = LeaveType::findByCode('DP', $this->companyA->id);

        // Mixed buckets: Bucket A expires 2026-06-10 (2 days), Bucket B expires 2026-08-30 (2 days)
        $bucketA = $this->ledgerService->recordCredit($this->staffEmpA, $dpType, 2, [
            'expires_at' => '2026-06-10',
            'notes' => 'Short expiry DP',
        ]);
        $bucketB = $this->ledgerService->recordCredit($this->staffEmpA, $dpType, 2, [
            'expires_at' => '2026-08-30',
            'notes' => 'Long expiry DP',
        ]);

        $mixedReq = $this->leaveRequestService->submitRequest($this->staffEmpA, [
            'leave_type_id' => $dpType->id,
            'start_date' => '2026-06-05',
            'end_date' => '2026-06-07',
            'reason' => 'Cuti 3 hari lintas bucket.',
        ], null, $this->staffUserA);
        $mixedReq = $this->approvalService->approveTier1($mixedReq, $this->managerUserA);
        $mixedReq = $this->approvalService->approveTier2($mixedReq, $this->hrUserA);

        // Remaining: Bucket A = 0, Bucket B = 1, active balance = 1
        $this->assertSame(0, $bucketA->fresh()->remaining_amount);
        $this->assertSame(1, $bucketB->fresh()->remaining_amount);
        $this->assertSame(1, $this->ledgerService->getBalance($this->staffEmpA, $dpType));

        // Advance time past Bucket A's expires_at (2026-06-15) and rollback mixedReq
        Carbon::setTestNow(Carbon::create(2026, 6, 15, 10, 0, 0, 'Asia/Jakarta'));

        $this->actingAs($this->superUserA)
            ->postJson(route('leave.rollbackApproval', $mixedReq), [
                'reason' => 'Rollback cuti lampau dengan sebagian bucket kedaluwarsa.',
            ])
            ->assertOk()
            ->assertJsonPath('data.status', LeaveRequest::STATUS_PENDING_HR);

        // Expired Bucket A MUST remain remaining_amount = 0 (never revived!); Bucket B restored to 2
        $this->assertSame(0, $bucketA->fresh()->remaining_amount);
        $this->assertSame(2, $bucketB->fresh()->remaining_amount);
        $this->assertSame(2, $this->ledgerService->getBalance($this->staffEmpA, $dpType));

        $refundEntry = LeaveLedgerEntry::withoutGlobalScopes()
            ->where('reference_type', 'leave_approval_rollback')
            ->where('reference_id', $mixedReq->id)
            ->firstOrFail();

        $this->assertSame(1, $refundEntry->amount); // Only 1 active day restored
        $this->assertSame(2, $refundEntry->balance_after);
        $this->assertSame(0, $refundEntry->remaining_amount);

        // Running leave:prune-expired must keep balance consistent at 2 (no double subtraction!)
        $this->artisan('leave:prune-expired')->assertExitCode(0);
        $this->assertSame(2, $this->ledgerService->getBalance($this->staffEmpA, $dpType));

        // All-expired source bucket case on supervisor employee: 2-day request consuming bucketC (expires 2026-07-01)
        Carbon::setTestNow(Carbon::create(2026, 6, 1, 9, 0, 0, 'Asia/Jakarta'));
        $bucketC = $this->ledgerService->recordCredit($this->supervisorEmpA, $dpType, 2, [
            'expires_at' => '2026-07-01',
            'notes' => 'Supervisor DP Bucket',
        ]);

        $expiredOnlyReq = $this->leaveRequestService->submitRequest($this->supervisorEmpA, [
            'leave_type_id' => $dpType->id,
            'start_date' => '2026-06-20',
            'end_date' => '2026-06-21',
            'reason' => 'Cuti 2 hari dari Bucket C.',
        ], null, $this->supervisorUserA);
        $expiredOnlyReq = $this->approvalService->approveTier1($expiredOnlyReq, $this->managerUserA);
        $expiredOnlyReq = $this->approvalService->approveTier2($expiredOnlyReq, $this->hrUserA);

        $this->assertSame(0, $bucketC->fresh()->remaining_amount);

        Carbon::setTestNow(Carbon::create(2026, 9, 5, 9, 0, 0, 'Asia/Jakarta'));

        $this->actingAs($this->superUserA)
            ->postJson(route('leave.rollbackApproval', $expiredOnlyReq), [
                'reason' => 'Rollback saat seluruh bucket sumber sudah kedaluwarsa.',
            ])
            ->assertOk()
            ->assertJsonPath('data.status', LeaveRequest::STATUS_PENDING_HR);

        $this->assertSame(0, $bucketC->fresh()->remaining_amount);
        $this->assertSame(0, $this->ledgerService->getBalance($this->supervisorEmpA, $dpType));

        $expiredRefundEntry = LeaveLedgerEntry::withoutGlobalScopes()
            ->where('reference_type', 'leave_approval_rollback')
            ->where('reference_id', $expiredOnlyReq->id)
            ->firstOrFail();

        $this->assertSame(0, $expiredRefundEntry->amount);
        $this->assertSame(0, $expiredRefundEntry->balance_after);

        // Re-approving when all source buckets expired must be blocked due to 0 active balance
        $this->actingAs($this->hrUserA)
            ->postJson(route('leave.approveTier2', $expiredOnlyReq))
            ->assertStatus(422);
    }

    public function test_rollback_pending_hr_to_pending_manager_and_anti_deadlock_guard_for_null_manager(): void
    {
        Carbon::setTestNow(Carbon::create(2026, 6, 1, 9, 0, 0, 'Asia/Jakarta'));
        $alType = LeaveType::findByCode('AL', $this->companyA->id);

        $this->ledgerService->recordAccrual($this->staffEmpA, $alType, 12, ['accrual_year' => 2026]);
        $this->ledgerService->recordAccrual($this->managerEmpA, $alType, 12, ['accrual_year' => 2026]);

        // 1. Staff with manager_id -> Tier 1 approved -> pending_hr -> rollback -> pending_manager
        $staffReq = $this->leaveRequestService->submitRequest($this->staffEmpA, [
            'leave_type_id' => $alType->id,
            'start_date' => '2026-06-15',
            'end_date' => '2026-06-16',
            'reason' => 'Cuti staf untuk rollback Tier 1.',
        ], null, $this->staffUserA);
        $staffReq = $this->approvalService->approveTier1($staffReq, $this->managerUserA, 'OK FO');

        $ledgerCountBefore = LeaveLedgerEntry::withoutGlobalScopes()->count();

        $this->actingAs($this->superUserA)
            ->postJson(route('leave.rollbackApproval', $staffReq), [
                'reason' => 'Manajer salah menyetujui tanggal bentrok.',
            ])
            ->assertOk()
            ->assertJsonPath('data.previous_status', LeaveRequest::STATUS_PENDING_HR)
            ->assertJsonPath('data.status', LeaveRequest::STATUS_PENDING_MANAGER)
            ->assertJsonPath('data.manager_approved_by', null);

        $staffReq->refresh();
        $this->assertSame(LeaveRequest::STATUS_PENDING_MANAGER, $staffReq->status);
        $this->assertNull($staffReq->manager_approved_by);
        $this->assertNull($staffReq->manager_approved_at);
        $this->assertSame($ledgerCountBefore, LeaveLedgerEntry::withoutGlobalScopes()->count());
        $this->assertDatabaseHas('leave_request_approvals', [
            'leave_request_id' => $staffReq->id,
            'tier' => LeaveRequestApproval::TIER_MANAGER,
            'action' => LeaveRequestApproval::ACTION_REVOKED,
            'approver_id' => $this->superUserA->id,
        ]);

        // Rolling back pending_manager is invalid (422)
        $this->actingAs($this->superUserA)
            ->postJson(route('leave.rollbackApproval', $staffReq), [
                'reason' => 'Mencoba mundur lebih jauh dari pending_manager.',
            ])
            ->assertStatus(422);

        // 2. HOD/Manager with manager_id = null (directly pending_hr without Tier 1) -> MUST block rollback (422)
        $hodReq = $this->leaveRequestService->submitRequest($this->managerEmpA, [
            'leave_type_id' => $alType->id,
            'start_date' => '2026-06-25',
            'end_date' => '2026-06-26',
            'reason' => 'Cuti HOD tanpa atasan langsung.',
        ], null, $this->managerUserA);

        $this->assertSame(LeaveRequest::STATUS_PENDING_HR, $hodReq->status);
        $this->assertNull($hodReq->manager_approved_by);
        $this->assertFalse($hodReq->canBeRolledBack());

        $this->actingAs($this->superUserA)
            ->postJson(route('leave.rollbackApproval', $hodReq), [
                'reason' => 'Tidak boleh menjebak HOD di pending_manager.',
            ])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['status']);

        $this->assertSame(LeaveRequest::STATUS_PENDING_HR, $hodReq->fresh()->status);

        // Validation requires minimum 5-character reason
        $this->actingAs($this->superUserA)
            ->postJson(route('leave.rollbackApproval', $this->approvalService->approveTier1($staffReq->fresh(), $this->managerUserA)), [
                'reason' => 'abc',
            ])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['reason']);
    }

    public function test_rollback_enforces_strict_rbac_and_tenant_isolation(): void
    {
        Carbon::setTestNow(Carbon::create(2026, 6, 1, 9, 0, 0, 'Asia/Jakarta'));
        $alType = LeaveType::findByCode('AL', $this->companyA->id);
        $this->ledgerService->recordAccrual($this->staffEmpA, $alType, 12, ['accrual_year' => 2026]);

        $req = $this->leaveRequestService->submitRequest($this->staffEmpA, [
            'leave_type_id' => $alType->id,
            'start_date' => '2026-06-15',
            'end_date' => '2026-06-16',
            'reason' => 'Uji otorisasi rollback.',
        ], null, $this->staffUserA);
        $req = $this->approvalService->approveTier1($req, $this->managerUserA);
        $req = $this->approvalService->approveTier2($req, $this->hrUserA);

        // Forbidden roles (403): admin_hr, manager, admin_staff, user, and cross-tenant super_user
        foreach ([$this->hrUserA, $this->managerUserA, $this->supervisorUserA, $this->staffUserA, $this->superUserB] as $unauthorizedActor) {
            $this->actingAs($unauthorizedActor)
                ->postJson(route('leave.rollbackApproval', $req), [
                    'reason' => 'Percobaan rollback tidak sah.',
                ])
                ->assertForbidden();
        }

        $this->assertSame(LeaveRequest::STATUS_APPROVED, $req->fresh()->status);

        // super_admin succeeds across tenant
        $this->actingAs($this->superAdmin)
            ->postJson(route('leave.rollbackApproval', $req), [
                'reason' => 'Override darurat oleh Super Admin.',
            ])
            ->assertOk()
            ->assertJsonPath('data.status', LeaveRequest::STATUS_PENDING_HR);
    }

    public function test_print_receipt_signatures_and_ui_rollback_modal_synchronize_accurately(): void
    {
        Carbon::setTestNow(Carbon::create(2026, 6, 1, 9, 0, 0, 'Asia/Jakarta'));
        app()->setLocale('id');

        $alType = LeaveType::findByCode('AL', $this->companyA->id);
        $this->ledgerService->recordAccrual($this->staffEmpA, $alType, 12, ['accrual_year' => 2026]);
        $this->ledgerService->recordAccrual($this->managerEmpA, $alType, 12, ['accrual_year' => 2026]);

        $staffReq = $this->leaveRequestService->submitRequest($this->staffEmpA, [
            'leave_type_id' => $alType->id,
            'start_date' => '2026-06-15',
            'end_date' => '2026-06-16',
            'reason' => 'Uji sinkronisasi tanda tangan cetak bukti.',
        ], null, $this->staffUserA);
        $staffReq = $this->approvalService->approveTier1($staffReq, $this->managerUserA);
        $staffReq = $this->approvalService->approveTier2($staffReq, $this->hrUserA);

        // Request from HOD without manager_id (pending_hr without Tier 1) must NOT show rollback button
        $hodPendingHrReq = $this->leaveRequestService->submitRequest($this->managerEmpA, [
            'leave_type_id' => $alType->id,
            'start_date' => '2026-06-25',
            'end_date' => '2026-06-26',
            'reason' => 'HOD pending_hr tanpa Tier 1.',
        ], null, $this->managerUserA);

        // 1. Before rollback (approved): all 3 signatures present
        $printApproved = $this->actingAs($this->superUserA)
            ->get(route('leave.print', $staffReq))
            ->assertOk()
            ->getContent();
        $this->assertStringContainsString('Citra Guest Agent', $printApproved);
        $this->assertStringContainsString('Hendra FO Manager', $printApproved);
        $this->assertStringContainsString('Dewi HRD', $printApproved);
        $this->assertStringContainsString('branding/signatures/hr/hr_sig.png', $printApproved);

        // UI /leave shows Batalkan Persetujuan button & modal for super_user, hidden for admin_hr
        $leavePageSuperUser = $this->actingAs($this->superUserA)
            ->get(route('leave.index'))
            ->assertOk()
            ->getContent();
        $this->assertStringContainsString(__('leave.btn_rollback_approval'), $leavePageSuperUser);
        $this->assertStringContainsString('rollback-approval-modal', $leavePageSuperUser);
        $this->assertStringContainsString(route('leave.rollbackApproval', $staffReq), $leavePageSuperUser);
        $this->assertStringNotContainsString(route('leave.rollbackApproval', $hodPendingHrReq), $leavePageSuperUser);

        $leavePageHr = $this->actingAs($this->hrUserA)
            ->get(route('leave.index'))
            ->assertOk()
            ->getContent();
        $this->assertStringNotContainsString(route('leave.rollbackApproval', $staffReq), $leavePageHr);

        // 2. Rollback approved -> pending_hr: HRD signature removed from Print Receipt
        $this->actingAs($this->superUserA)
            ->postJson(route('leave.rollbackApproval', $staffReq), ['reason' => 'Cabut approval Tier 2 untuk revisi.'])
            ->assertOk();

        $printPendingHr = $this->actingAs($this->superUserA)
            ->get(route('leave.print', $staffReq))
            ->assertOk()
            ->getContent();
        $this->assertStringContainsString('Hendra FO Manager', $printPendingHr);
        $this->assertStringContainsString('branding/signatures/manager/mgr_sig.png', $printPendingHr);
        $this->assertStringNotContainsString('Dewi HRD', $printPendingHr);
        $this->assertStringNotContainsString('branding/signatures/hr/hr_sig.png', $printPendingHr);
        $this->assertStringContainsString(__('leave.print_sig_pending'), $printPendingHr);

        // 3. Rollback pending_hr -> pending_manager: Manager signature also removed from Print Receipt
        $this->actingAs($this->superUserA)
            ->postJson(route('leave.rollbackApproval', $staffReq), ['reason' => 'Cabut approval Tier 1 juga.'])
            ->assertOk();

        $printPendingMgr = $this->actingAs($this->superUserA)
            ->get(route('leave.print', $staffReq))
            ->assertOk()
            ->getContent();
        $this->assertStringContainsString('Citra Guest Agent', $printPendingMgr);
        $this->assertStringNotContainsString('Hendra FO Manager', $printPendingMgr);
        $this->assertStringNotContainsString('branding/signatures/manager/mgr_sig.png', $printPendingMgr);
        $this->assertStringNotContainsString('Dewi HRD', $printPendingMgr);
    }

    public function test_rollback_concurrency_guard_prevents_double_stage_rollback_and_duplicate_refund(): void
    {
        Carbon::setTestNow(Carbon::create(2026, 6, 1, 9, 0, 0, 'Asia/Jakarta'));
        $alType = LeaveType::findByCode('AL', $this->companyA->id);
        $this->ledgerService->recordAccrual($this->staffEmpA, $alType, 10, ['accrual_year' => 2026]);

        $req = $this->leaveRequestService->submitRequest($this->staffEmpA, [
            'leave_type_id' => $alType->id,
            'start_date' => '2026-06-15',
            'end_date' => '2026-06-16',
            'reason' => 'Uji concurrency guard rollback paralel.',
        ], null, $this->staffUserA);
        $req = $this->approvalService->approveTier1($req, $this->managerUserA);
        $req = $this->approvalService->approveTier2($req, $this->hrUserA);

        // Simulate two concurrent requests loading the same 'approved' snapshot
        $staleSnapshot = LeaveRequest::withoutGlobalScopes()->findOrFail($req->id);
        $this->assertSame(LeaveRequest::STATUS_APPROVED, $staleSnapshot->status);

        // First request succeeds: approved -> pending_hr
        $this->approvalService->rollbackApproval($req, $this->superUserA, 'Rollback pertama valid.');
        $this->assertSame(LeaveRequest::STATUS_PENDING_HR, $req->fresh()->status);
        $this->assertSame(10, $this->ledgerService->getBalance($this->staffEmpA, $alType));

        // Second parallel call using stale snapshot must throw ValidationException and NOT step back to pending_manager
        try {
            $this->approvalService->rollbackApproval($staleSnapshot, $this->superUserA, 'Rollback paralel duplikat.');
            $this->fail('Expected ValidationException on stale concurrent rollback.');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('status', $e->errors());
        }

        $this->assertSame(LeaveRequest::STATUS_PENDING_HR, $req->fresh()->status);
        $this->assertSame(
            1,
            LeaveLedgerEntry::withoutGlobalScopes()
                ->where('reference_type', 'leave_approval_rollback')
                ->where('reference_id', $req->id)
                ->count()
        );

        // HTTP endpoint also rejects mismatched expected_status with 422
        $this->actingAs($this->superUserA)
            ->postJson(route('leave.rollbackApproval', $req), [
                'reason' => 'Percobaan HTTP dengan expected_status usang.',
                'expected_status' => LeaveRequest::STATUS_APPROVED,
            ])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['status']);

        $this->assertSame(LeaveRequest::STATUS_PENDING_HR, $req->fresh()->status);
    }

    public function test_revoked_labels_and_badges_render_translated_in_id_and_en_across_audit_logs_and_leave_history(): void
    {
        Carbon::setTestNow(Carbon::create(2026, 6, 1, 9, 0, 0, 'Asia/Jakarta'));
        $alType = LeaveType::findByCode('AL', $this->companyA->id);
        $this->ledgerService->recordAccrual($this->staffEmpA, $alType, 10, ['accrual_year' => 2026]);

        $req = $this->leaveRequestService->submitRequest($this->staffEmpA, [
            'leave_type_id' => $alType->id,
            'start_date' => '2026-06-15',
            'end_date' => '2026-06-16',
            'reason' => 'Uji render label terjemahan revoked.',
        ], null, $this->staffUserA);
        $req = $this->approvalService->approveTier1($req, $this->managerUserA);
        $req = $this->approvalService->approveTier2($req, $this->hrUserA);
        $this->approvalService->rollbackApproval($req, $this->superUserA, 'Pembatalan untuk uji label i18n.');

        foreach (['id', 'en'] as $locale) {
            $this->superUserA->forceFill(['locale' => $locale])->save();
            app()->setLocale($locale);
            $expectedAuditLabel = __('audit.event_approval_revoked');
            $expectedLeaveLabel = __('leave.approval_action_revoked');

            $this->assertNotSame('audit.event_approval_revoked', $expectedAuditLabel);
            $this->assertNotSame('leave.approval_action_revoked', $expectedLeaveLabel);

            $auditHtml = $this->actingAs($this->superUserA)
                ->withSession(['locale' => $locale])
                ->get(route('audit-logs.index', ['event_type' => 'approval_revoked']))
                ->assertOk()
                ->getContent();

            $this->assertStringContainsString('o-badge-warning', $auditHtml);
            $this->assertStringContainsString($expectedAuditLabel, $auditHtml);
            $this->assertStringNotContainsString('audit.event_approval_revoked', $auditHtml);

            $leaveHtml = $this->actingAs($this->superUserA)
                ->withSession(['locale' => $locale])
                ->get(route('leave.index'))
                ->assertOk()
                ->getContent();

            $this->assertStringContainsString($expectedLeaveLabel, $leaveHtml);
            $this->assertStringNotContainsString('leave.approval_action_revoked', $leaveHtml);
        }
    }
}
