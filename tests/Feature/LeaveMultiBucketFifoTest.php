<?php

namespace Tests\Feature;

use App\Models\Company;
use App\Models\CompanyLeaveTypeSetting;
use App\Models\Department;
use App\Models\Employee;
use App\Models\LeaveLedgerAllocation;
use App\Models\LeaveLedgerEntry;
use App\Models\LeaveRequest;
use App\Models\LeaveType;
use App\Models\User;
use App\Services\LeaveLedgerService;
use Carbon\Carbon;
use Database\Seeders\CompanySeeder;
use Database\Seeders\LeaveTypeSeeder;
use Database\Seeders\NovotelOrganizationSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class LeaveMultiBucketFifoTest extends TestCase
{
    use RefreshDatabase;

    protected Company $company;
    protected Department $foDept;
    protected Employee $employee;
    protected LeaveLedgerService $ledgerService;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed([
            CompanySeeder::class,
            NovotelOrganizationSeeder::class,
            LeaveTypeSeeder::class,
        ]);

        $this->company = Company::where('code', 'NOVOTEL-YIA')->firstOrFail();
        $this->foDept = Department::withoutGlobalScopes()
            ->where('company_id', $this->company->id)
            ->where('code', 'FO')
            ->firstOrFail();

        $staffUser = User::factory()->create([
            'company_id' => $this->company->id,
            'name' => 'Fajar Pratama',
            'username' => 'fajar.fo',
            'email' => 'fajar.fo@novotelyia.com',
            'role' => 'user',
            'is_active' => true,
        ]);

        $this->employee = Employee::withoutGlobalScopes()->create([
            'company_id' => $this->company->id,
            'user_id' => $staffUser->id,
            'department_id' => $this->foDept->id,
            'position' => 'Front Desk Agent',
            'join_date' => '2024-01-10',
            'status' => 'active',
        ]);

        $this->ledgerService = app(LeaveLedgerService::class);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    public function test_phase1_schema_columns_tables_and_model_relations_exist(): void
    {
        $this->assertTrue(Schema::hasTable('leave_ledger_allocations'));
        $this->assertTrue(Schema::hasColumns('leave_ledger_allocations', [
            'id',
            'debit_entry_id',
            'source_entry_id',
            'allocated_amount',
            'created_at',
            'updated_at',
        ]));
        $this->assertTrue(Schema::hasColumn('leave_types', 'validity_days'));
        $this->assertTrue(Schema::hasColumn('company_leave_type_settings', 'validity_days'));

        $dpType = LeaveType::findByCode('DP', $this->company->id);
        $this->assertNotNull($dpType);
        $dpType->update(['validity_days' => 60]);
        $this->assertSame(60, $dpType->fresh()->validity_days);

        $setting = CompanyLeaveTypeSetting::create([
            'company_id' => $this->company->id,
            'leave_type_id' => $dpType->id,
            'validity_days' => 45,
        ]);
        $this->assertSame(45, $setting->fresh()->validity_days);
    }

    public function test_get_balance_uses_active_bucket_sum_and_eliminates_phantom_balance(): void
    {
        Carbon::setTestNow(Carbon::create(2026, 6, 1, 9, 0, 0, 'Asia/Jakarta'));

        // Active bucket (+2, expires 2026-07-01)
        $this->ledgerService->recordCredit($this->employee, 'DP', 2, [
            'expires_at' => '2026-07-01',
            'notes' => 'Active DP',
        ]);

        // Bucket expiring on 2026-06-10 (+3)
        $expiringSoon = $this->ledgerService->recordCredit($this->employee, 'DP', 3, [
            'expires_at' => '2026-06-10',
            'notes' => 'Expiring soon DP',
        ]);

        // Recording an already-expired credit must NOT inflate balance_after or getBalance()
        $alreadyExpired = $this->ledgerService->recordCredit($this->employee, 'DP', 4, [
            'expires_at' => '2026-05-01',
            'notes' => 'Backdated expired DP',
        ]);

        $this->assertSame(0, $alreadyExpired->remaining_amount);
        $this->assertSame(5, $alreadyExpired->balance_after);
        $this->assertSame(5, $this->ledgerService->getBalance($this->employee, 'DP'));

        // Advance time past 2026-06-10 WITHOUT running leave:prune-expired
        Carbon::setTestNow(Carbon::create(2026, 6, 11, 0, 5, 0, 'Asia/Jakarta'));

        // getBalance() immediately excludes expired bucket even before cron runs
        $this->assertSame(3, $expiringSoon->fresh()->remaining_amount);
        $this->assertSame(2, $this->ledgerService->getBalance($this->employee, 'DP'));
    }

    public function test_record_debit_persists_multi_bucket_allocations_and_refund_restores_exact_source_buckets(): void
    {
        Carbon::setTestNow(Carbon::create(2026, 6, 1, 9, 0, 0, 'Asia/Jakarta'));
        $dpType = LeaveType::findByCode('DP', $this->company->id);

        $bucketA = $this->ledgerService->recordCredit($this->employee, $dpType, 2, [
            'expires_at' => '2026-06-15',
            'notes' => 'Bucket A (expires June 15)',
        ]);

        $bucketB = $this->ledgerService->recordCredit($this->employee, $dpType, 3, [
            'expires_at' => '2026-08-30',
            'notes' => 'Bucket B (expires Aug 30)',
        ]);

        // Debit 4 days -> consumes 2 from Bucket A + 2 from Bucket B
        $debitEntry = $this->ledgerService->recordDebit($this->employee, $dpType, 4, [
            'reference_type' => 'leave_request',
            'reference_id' => 9001,
            'notes' => 'Multi-bucket debit',
        ]);

        $this->assertSame(0, $bucketA->fresh()->remaining_amount);
        $this->assertSame(1, $bucketB->fresh()->remaining_amount);
        $this->assertSame(1, $this->ledgerService->getBalance($this->employee, $dpType));

        $allocations = $debitEntry->allocations()->orderBy('id')->get();
        $this->assertCount(2, $allocations);

        $this->assertSame($bucketA->id, $allocations[0]->source_entry_id);
        $this->assertSame(2, $allocations[0]->allocated_amount);
        $this->assertSame($debitEntry->id, $allocations[0]->debitEntry->id);
        $this->assertSame($bucketA->id, $allocations[0]->sourceEntry->id);

        $this->assertSame($bucketB->id, $allocations[1]->source_entry_id);
        $this->assertSame(2, $allocations[1]->allocated_amount);

        $this->assertSame(1, $bucketA->sourceAllocations()->count());
        $this->assertSame(1, $bucketB->sourceAllocations()->count());

        $leaveRequest = LeaveRequest::withoutGlobalScopes()->create([
            'company_id' => $this->company->id,
            'employee_id' => $this->employee->id,
            'leave_type_id' => $dpType->id,
            'start_date' => '2026-06-05',
            'end_date' => '2026-06-08',
            'total_days' => 4,
            'reason' => 'Cuti DP multi-bucket',
            'status' => LeaveRequest::STATUS_APPROVED,
            'ledger_entry_id' => $debitEntry->id,
        ]);

        // Refund restores exact remaining_amount back into Bucket A (2) and Bucket B (3)
        $refundEntry = $this->ledgerService->recordCancellationRefund($this->employee, $dpType, 4, $leaveRequest);

        $this->assertSame(LeaveLedgerEntry::TYPE_REFUND, $refundEntry->transaction_type);
        $this->assertSame(4, $refundEntry->amount);
        $this->assertSame(0, $refundEntry->remaining_amount);
        $this->assertSame(5, $refundEntry->balance_after);
        $this->assertSame('2026-06-15', $refundEntry->expires_at?->toDateString());

        $this->assertSame(2, $bucketA->fresh()->remaining_amount);
        $this->assertSame(3, $bucketB->fresh()->remaining_amount);
        $this->assertSame(5, $this->ledgerService->getBalance($this->employee, $dpType));
        $this->assertSame(2, LeaveLedgerAllocation::where('debit_entry_id', $debitEntry->id)->count());
    }

    public function test_mixed_expiry_refund_restores_only_unexpired_quota_into_active_balance(): void
    {
        Carbon::setTestNow(Carbon::create(2026, 6, 1, 9, 0, 0, 'Asia/Jakarta'));
        $dpType = LeaveType::findByCode('DP', $this->company->id);

        // Bucket A expires 2026-06-10 (1 day), Bucket B expires 2026-08-30 (2 days)
        $bucketA = $this->ledgerService->recordCredit($this->employee, $dpType, 1, [
            'expires_at' => '2026-06-10',
        ]);
        $bucketB = $this->ledgerService->recordCredit($this->employee, $dpType, 2, [
            'expires_at' => '2026-08-30',
        ]);

        $debitEntry = $this->ledgerService->recordDebit($this->employee, $dpType, 3);
        $this->assertSame(0, $this->ledgerService->getBalance($this->employee, $dpType));

        $leaveRequest = LeaveRequest::withoutGlobalScopes()->create([
            'company_id' => $this->company->id,
            'employee_id' => $this->employee->id,
            'leave_type_id' => $dpType->id,
            'start_date' => '2026-06-20',
            'end_date' => '2026-06-22',
            'total_days' => 3,
            'reason' => 'Mixed expiry test',
            'status' => LeaveRequest::STATUS_APPROVED,
            'ledger_entry_id' => $debitEntry->id,
        ]);

        // Cancel on 2026-06-15: Bucket A is already expired, Bucket B is still active
        Carbon::setTestNow(Carbon::create(2026, 6, 15, 10, 0, 0, 'Asia/Jakarta'));
        $refundEntry = $this->ledgerService->recordCancellationRefund($this->employee, $dpType, 3, $leaveRequest);

        $this->assertSame(1, $bucketA->fresh()->remaining_amount);
        $this->assertSame(2, $bucketB->fresh()->remaining_amount);

        // Active balance only counts Bucket B (2 days), zero phantom balance from Bucket A
        $this->assertSame(2, $this->ledgerService->getBalance($this->employee, $dpType));
        $this->assertSame(2, $refundEntry->balance_after);
        $this->assertSame(0, $refundEntry->remaining_amount);
    }
}
