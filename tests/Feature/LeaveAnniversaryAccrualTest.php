<?php

namespace Tests\Feature;

use App\Models\Company;
use App\Models\CompanyLeaveTypeSetting;
use App\Models\Department;
use App\Models\Employee;
use App\Models\LeaveLedgerEntry;
use App\Models\LeaveType;
use App\Models\User;
use App\Services\LeaveLedgerService;
use Carbon\Carbon;
use Database\Seeders\CompanySeeder;
use Database\Seeders\LeaveTypeSeeder;
use Database\Seeders\NovotelOrganizationSeeder;
use Illuminate\Console\Scheduling\Schedule as ConsoleSchedule;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class LeaveAnniversaryAccrualTest extends TestCase
{
    use RefreshDatabase;

    protected Company $company;
    protected Department $foDept;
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

        $this->ledgerService = app(LeaveLedgerService::class);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function createStaffEmployee(string $joinDate, string $status = 'active', string $suffix = '1'): Employee
    {
        $user = User::factory()->create([
            'company_id' => $this->company->id,
            'name' => "Staff {$suffix}",
            'username' => "staff.anniv.{$suffix}",
            'email' => "staff.anniv.{$suffix}@novotelyia.com",
            'role' => 'user',
            'is_active' => true,
        ]);

        return Employee::withoutGlobalScopes()->create([
            'company_id' => $this->company->id,
            'user_id' => $user->id,
            'department_id' => $this->foDept->id,
            'position' => 'Staff',
            'join_date' => $joinDate,
            'status' => $status,
        ]);
    }

    public function test_al_18_month_validity_migration_updates_global_and_hardcoded_12_month_tenant_settings(): void
    {
        $alType = LeaveType::where('code', 'AL')->firstOrFail();
        $this->assertSame(18, (int) $alType->validity_months);

        // Simulate legacy 12-month global + tenant override, plus custom 24-month tenant override
        DB::table('leave_types')->where('id', $alType->id)->update(['validity_months' => 12]);

        $customCompany = Company::create([
            'code' => 'CUSTOM-CO',
            'name' => 'Custom Tenant',
            'latitude' => -7.9048250,
            'longitude' => 110.0572110,
            'geofence_radius_meters' => 100,
            'is_active' => true,
        ]);

        CompanyLeaveTypeSetting::create([
            'company_id' => $this->company->id,
            'leave_type_id' => $alType->id,
            'validity_months' => 12,
            'default_annual_quota' => 12,
        ]);

        CompanyLeaveTypeSetting::create([
            'company_id' => $customCompany->id,
            'leave_type_id' => $alType->id,
            'validity_months' => 24,
            'default_annual_quota' => 15,
        ]);

        $migration = require database_path('migrations/2026_12_07_000002_update_al_validity_to_18_months.php');
        $migration->up();

        $this->assertSame(18, (int) $alType->fresh()->validity_months);
        $this->assertSame(
            18,
            (int) CompanyLeaveTypeSetting::withoutGlobalScopes()
                ->where('company_id', $this->company->id)
                ->where('leave_type_id', $alType->id)
                ->value('validity_months')
        );
        $this->assertSame(
            24,
            (int) CompanyLeaveTypeSetting::withoutGlobalScopes()
                ->where('company_id', $customCompany->id)
                ->where('leave_type_id', $alType->id)
                ->value('validity_months')
        );
    }

    public function test_anniversary_cron_accrues_18_month_al_only_for_eligible_anniversary_employees_idempotently(): void
    {
        Carbon::setTestNow(Carbon::create(2026, 6, 15, 0, 15, 0, 'Asia/Jakarta'));

        $eligibleEmp = $this->createStaffEmployee('2024-06-15', 'active', 'eligible');
        $otherDateEmp = $this->createStaffEmployee('2024-06-16', 'active', 'otherdate');
        $dayZeroEmp = $this->createStaffEmployee('2026-06-15', 'active', 'dayzero');
        $resignedEmp = $this->createStaffEmployee('2023-06-15', 'resigned', 'resigned');

        $this->artisan('leave:accrue-anniversary')->assertExitCode(0);

        $this->assertSame(12, $this->ledgerService->getBalance($eligibleEmp, 'AL'));
        $this->assertSame(0, $this->ledgerService->getBalance($otherDateEmp, 'AL'));
        $this->assertSame(0, $this->ledgerService->getBalance($dayZeroEmp, 'AL'));
        $this->assertSame(0, $this->ledgerService->getBalance($resignedEmp, 'AL'));

        $entry = LeaveLedgerEntry::withoutGlobalScopes()
            ->where('employee_id', $eligibleEmp->id)
            ->where('transaction_type', LeaveLedgerEntry::TYPE_ACCRUAL)
            ->firstOrFail();

        $this->assertSame(2026, $entry->accrual_year);
        $this->assertSame('2027-12-15', $entry->expires_at?->toDateString());
        $this->assertSame('[SISTEM] Pemberian cuti tahunan (Anniversary/Ulang Tahun Pekerjaan).', $entry->notes);

        // Idempotency: running a second time on the same day must NOT double grant
        $this->artisan('leave:accrue-anniversary')->assertExitCode(0);

        $this->assertSame(12, $this->ledgerService->getBalance($eligibleEmp, 'AL'));
        $this->assertSame(
            1,
            LeaveLedgerEntry::withoutGlobalScopes()
                ->where('employee_id', $eligibleEmp->id)
                ->where('transaction_type', LeaveLedgerEntry::TYPE_ACCRUAL)
                ->where('accrual_year', 2026)
                ->count()
        );
    }

    public function test_leap_year_feb_29_hire_receives_anniversary_fallback_without_duplicate(): void
    {
        $leapHire = $this->createStaffEmployee('2024-02-29', 'active', 'leap');

        // 1. Non-leap year (2026): Feb 28 grants accrual with 18-month expiry (2027-08-28)
        Carbon::setTestNow(Carbon::create(2026, 2, 28, 0, 15, 0, 'Asia/Jakarta'));
        $this->artisan('leave:accrue-anniversary')->assertExitCode(0);

        $this->assertSame(12, $this->ledgerService->getBalance($leapHire, 'AL'));
        $entry2026 = LeaveLedgerEntry::withoutGlobalScopes()
            ->where('employee_id', $leapHire->id)
            ->where('accrual_year', 2026)
            ->firstOrFail();
        $this->assertSame('2027-08-28', $entry2026->expires_at?->toDateString());

        // Running again on Mar 1, 2026 must NOT double-grant in 2026
        Carbon::setTestNow(Carbon::create(2026, 3, 1, 0, 15, 0, 'Asia/Jakarta'));
        $this->artisan('leave:accrue-anniversary')->assertExitCode(0);
        $this->assertSame(12, $this->ledgerService->getBalance($leapHire, 'AL'));

        // 2. Non-leap year (2027) where Feb 28 did not run: Mar 1 fallback still grants 2027 accrual
        Carbon::setTestNow(Carbon::create(2027, 3, 1, 0, 15, 0, 'Asia/Jakarta'));
        $this->artisan('leave:accrue-anniversary')->assertExitCode(0);

        $entry2027 = LeaveLedgerEntry::withoutGlobalScopes()
            ->where('employee_id', $leapHire->id)
            ->where('accrual_year', 2027)
            ->first();
        $this->assertNotNull($entry2027);
        $this->assertSame('2028-09-01', $entry2027->expires_at?->toDateString());

        // 3. Leap year (2028): Feb 28 does NOT trigger early; exact Feb 29 triggers 2028 accrual
        Carbon::setTestNow(Carbon::create(2028, 2, 28, 0, 15, 0, 'Asia/Jakarta'));
        $this->artisan('leave:accrue-anniversary')->assertExitCode(0);
        $this->assertNull(
            LeaveLedgerEntry::withoutGlobalScopes()
                ->where('employee_id', $leapHire->id)
                ->where('accrual_year', 2028)
                ->first()
        );

        Carbon::setTestNow(Carbon::create(2028, 2, 29, 0, 15, 0, 'Asia/Jakarta'));
        $this->artisan('leave:accrue-anniversary')->assertExitCode(0);
        $entry2028 = LeaveLedgerEntry::withoutGlobalScopes()
            ->where('employee_id', $leapHire->id)
            ->where('accrual_year', 2028)
            ->first();
        $this->assertNotNull($entry2028);
        $this->assertSame('2029-08-29', $entry2028->expires_at?->toDateString());
    }

    public function test_anniversary_command_is_scheduled_daily_at_00_15_wib_without_overlapping(): void
    {
        $schedule = $this->app->make(ConsoleSchedule::class);
        $event = collect($schedule->events())->first(
            fn ($e) => str_contains((string) $e->command, 'leave:accrue-anniversary')
        );

        $this->assertNotNull($event);
        $this->assertSame('15 0 * * *', $event->expression);
        $this->assertSame('Asia/Jakarta', $event->timezone);
        $this->assertTrue($event->withoutOverlapping);
    }

    public function test_anniversary_accrual_is_not_blocked_by_legacy_annual_accrual_in_same_year(): void
    {
        Carbon::setTestNow(Carbon::create(2026, 6, 15, 0, 15, 0, 'Asia/Jakarta'));

        $employee = $this->createStaffEmployee('2024-06-15', 'active', 'legacy2026');

        $legacyEntry = $this->ledgerService->recordAccrual($employee, 'AL', 12, [
            'accrual_year' => 2026,
            'expires_at' => '2026-12-31',
        ]);

        $this->assertSame('annual_accrual', $legacyEntry->reference_type);
        $this->assertSame(12, $this->ledgerService->getBalance($employee, 'AL'));

        $this->artisan('leave:accrue-anniversary')->assertExitCode(0);

        $this->assertSame(24, $this->ledgerService->getBalance($employee, 'AL'));

        $anniversaryEntry = LeaveLedgerEntry::withoutGlobalScopes()
            ->where('employee_id', $employee->id)
            ->where('transaction_type', LeaveLedgerEntry::TYPE_ACCRUAL)
            ->where('accrual_year', 2026)
            ->where('reference_type', 'anniversary_accrual')
            ->first();

        $this->assertNotNull($anniversaryEntry);
        $this->assertSame(12, (int) $anniversaryEntry->amount);
        $this->assertSame('2027-12-15', $anniversaryEntry->expires_at?->toDateString());
        $this->assertSame(
            2,
            LeaveLedgerEntry::withoutGlobalScopes()
                ->where('employee_id', $employee->id)
                ->where('transaction_type', LeaveLedgerEntry::TYPE_ACCRUAL)
                ->where('accrual_year', 2026)
                ->count()
        );

        // Idempotency: running a second time must NOT grant a second anniversary accrual
        $this->artisan('leave:accrue-anniversary')->assertExitCode(0);

        $this->assertSame(24, $this->ledgerService->getBalance($employee, 'AL'));
        $this->assertSame(
            1,
            LeaveLedgerEntry::withoutGlobalScopes()
                ->where('employee_id', $employee->id)
                ->where('transaction_type', LeaveLedgerEntry::TYPE_ACCRUAL)
                ->where('accrual_year', 2026)
                ->where('reference_type', 'anniversary_accrual')
                ->count()
        );
        $this->assertSame(
            2,
            LeaveLedgerEntry::withoutGlobalScopes()
                ->where('employee_id', $employee->id)
                ->where('transaction_type', LeaveLedgerEntry::TYPE_ACCRUAL)
                ->where('accrual_year', 2026)
                ->count()
        );
    }
}
