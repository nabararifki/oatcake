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
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Gate;
use InvalidArgumentException;
use Tests\TestCase;

class LeaveManualGrantAuthorizationTest extends TestCase
{
    use RefreshDatabase;

    protected Company $company;
    protected Company $otherCompany;
    protected Department $foDept;
    protected Department $hkDept;
    protected Department $otherDept;
    protected User $superUser;
    protected User $adminHrUser;
    protected User $foAdminStaffUser;
    protected User $foPeerAdminStaffUser;
    protected User $foManagerUser;
    protected User $foPeerManagerUser;
    protected User $foStaffUser;
    protected Employee $superUserEmp;
    protected Employee $adminHrEmp;
    protected Employee $foAdminStaffEmp;
    protected Employee $foPeerAdminStaffEmp;
    protected Employee $foManagerEmp;
    protected Employee $foPeerManagerEmp;
    protected Employee $foStaffEmp;
    protected Employee $hkStaffEmp;
    protected Employee $otherCompanyEmp;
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
        $this->hkDept = Department::withoutGlobalScopes()
            ->where('company_id', $this->company->id)
            ->where('code', 'HK')
            ->firstOrFail();

        $this->superUser = $this->createUserWithEmployee('super_user', $this->foDept, 'gm');
        $this->adminHrUser = $this->createUserWithEmployee('admin_hr', $this->foDept, 'hr');
        $this->foAdminStaffUser = $this->createUserWithEmployee('admin_staff', $this->foDept, 'fo_spv');
        $this->foPeerAdminStaffUser = $this->createUserWithEmployee('admin_staff', $this->foDept, 'fo_peer_spv');
        $this->foManagerUser = $this->createUserWithEmployee('manager', $this->foDept, 'fo_mgr');
        $this->foPeerManagerUser = $this->createUserWithEmployee('manager', $this->foDept, 'fo_peer_mgr');
        $this->foStaffUser = $this->createUserWithEmployee('user', $this->foDept, 'fo_staff');

        $this->superUserEmp = $this->superUser->employee;
        $this->adminHrEmp = $this->adminHrUser->employee;
        $this->foAdminStaffEmp = $this->foAdminStaffUser->employee;
        $this->foPeerAdminStaffEmp = $this->foPeerAdminStaffUser->employee;
        $this->foManagerEmp = $this->foManagerUser->employee;
        $this->foPeerManagerEmp = $this->foPeerManagerUser->employee;
        $this->foStaffEmp = $this->foStaffUser->employee;

        $hkStaffUser = $this->createUserWithEmployee('user', $this->hkDept, 'hk_staff');
        $this->hkStaffEmp = $hkStaffUser->employee;

        $this->otherCompany = Company::create([
            'code' => 'IBIS-YIA-AUTH',
            'name' => 'Ibis Test Auth',
            'latitude' => '-7.9048250',
            'longitude' => '110.0572110',
            'geofence_radius_meters' => 100,
            'is_active' => true,
        ]);
        $this->otherDept = Department::withoutGlobalScopes()->create([
            'company_id' => $this->otherCompany->id,
            'code' => 'FO',
            'name' => 'Front Office Ibis',
            'is_operational' => true,
            'min_staff_per_shift' => 1,
        ]);
        $otherUser = $this->createUserWithEmployee('user', $this->otherDept, 'other_staff', $this->otherCompany);
        $this->otherCompanyEmp = $otherUser->employee;

        $this->ledgerService = app(LeaveLedgerService::class);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function createUserWithEmployee(string $role, Department $dept, string $tag, ?Company $company = null): User
    {
        $targetCompany = $company ?? $this->company;

        $user = User::factory()->create([
            'company_id' => $targetCompany->id,
            'name' => "User {$tag}",
            'username' => "user.{$tag}.{$targetCompany->id}",
            'email' => "user.{$tag}.{$targetCompany->id}@oatcake.test",
            'role' => $role,
            'is_active' => true,
        ]);

        Employee::withoutGlobalScopes()->create([
            'company_id' => $targetCompany->id,
            'user_id' => $user->id,
            'department_id' => $dept->id,
            'position' => ucfirst($tag),
            'join_date' => '2024-01-10',
            'status' => 'active',
        ]);

        return $user->load('employee');
    }

    public function test_policy_and_endpoint_authorize_admin_hr_and_super_user_across_departments_with_tenant_isolation(): void
    {
        Carbon::setTestNow(Carbon::create(2026, 7, 1, 9, 0, 0, 'Asia/Jakarta'));

        $dpType = LeaveType::findByCode('DP', $this->company->id);
        $eoType = LeaveType::findByCode('EO', $this->company->id);

        $this->assertTrue(Gate::forUser($this->adminHrUser)->allows('adjust', [LeaveLedgerEntry::class, $this->hkStaffEmp]));
        $this->assertTrue(Gate::forUser($this->superUser)->allows('adjust', [LeaveLedgerEntry::class, $this->hkStaffEmp]));
        $this->assertFalse(Gate::forUser($this->adminHrUser)->allows('adjust', [LeaveLedgerEntry::class, $this->otherCompanyEmp]));
        $this->assertFalse(Gate::forUser($this->superUser)->allows('adjust', [LeaveLedgerEntry::class, $this->otherCompanyEmp]));

        $this->actingAs($this->adminHrUser)
            ->postJson(route('leave.ledger.adjust'), [
                'employee_id' => $this->hkStaffEmp->id,
                'leave_type_id' => $dpType->id,
                'amount' => 1,
                'notes' => 'HR grant DP compensation',
            ])
            ->assertOk()
            ->assertJsonPath('data.expires_at', '2026-08-30');

        $this->actingAs($this->superUser)
            ->postJson(route('leave.ledger.adjust'), [
                'employee_id' => $this->hkStaffEmp->id,
                'leave_type_id' => $eoType->id,
                'amount' => 2,
                'notes' => 'GM grant Extra Off',
            ])
            ->assertOk()
            ->assertJsonPath('data.expires_at', '2026-10-01');

        $this->actingAs($this->adminHrUser)
            ->postJson(route('leave.ledger.adjust'), [
                'employee_id' => $this->otherCompanyEmp->id,
                'leave_type_id' => $dpType->id,
                'amount' => 1,
                'notes' => 'Cross-tenant attempt',
            ])
            ->assertForbidden();
    }

    public function test_role_hierarchy_matrix_for_admin_staff_manager_and_user(): void
    {
        Carbon::setTestNow(Carbon::create(2026, 7, 1, 9, 0, 0, 'Asia/Jakarta'));

        $dpType = LeaveType::findByCode('DP', $this->company->id);
        $eoType = LeaveType::findByCode('EO', $this->company->id);

        // admin_staff (rank 2): allowed for user (1) & peer admin_staff (2) in FO; blocked for manager (3), admin_hr (4), super_user (5), HK, foreign
        $this->assertTrue(Gate::forUser($this->foAdminStaffUser)->allows('adjust', [LeaveLedgerEntry::class, $this->foStaffEmp]));
        $this->assertTrue(Gate::forUser($this->foAdminStaffUser)->allows('adjust', [LeaveLedgerEntry::class, $this->foPeerAdminStaffEmp]));
        $this->assertFalse(Gate::forUser($this->foAdminStaffUser)->allows('adjust', [LeaveLedgerEntry::class, $this->foManagerEmp]));
        $this->assertFalse(Gate::forUser($this->foAdminStaffUser)->allows('adjust', [LeaveLedgerEntry::class, $this->adminHrEmp]));
        $this->assertFalse(Gate::forUser($this->foAdminStaffUser)->allows('adjust', [LeaveLedgerEntry::class, $this->superUserEmp]));
        $this->assertFalse(Gate::forUser($this->foAdminStaffUser)->allows('adjust', [LeaveLedgerEntry::class, $this->hkStaffEmp]));
        $this->assertFalse(Gate::forUser($this->foAdminStaffUser)->allows('adjust', [LeaveLedgerEntry::class, $this->otherCompanyEmp]));

        // manager (rank 3): allowed for user (1), admin_staff (2), peer manager (3) in FO; blocked for admin_hr (4), super_user (5), HK, foreign
        $this->assertTrue(Gate::forUser($this->foManagerUser)->allows('adjust', [LeaveLedgerEntry::class, $this->foStaffEmp]));
        $this->assertTrue(Gate::forUser($this->foManagerUser)->allows('adjust', [LeaveLedgerEntry::class, $this->foAdminStaffEmp]));
        $this->assertTrue(Gate::forUser($this->foManagerUser)->allows('adjust', [LeaveLedgerEntry::class, $this->foPeerManagerEmp]));
        $this->assertFalse(Gate::forUser($this->foManagerUser)->allows('adjust', [LeaveLedgerEntry::class, $this->adminHrEmp]));
        $this->assertFalse(Gate::forUser($this->foManagerUser)->allows('adjust', [LeaveLedgerEntry::class, $this->superUserEmp]));
        $this->assertFalse(Gate::forUser($this->foManagerUser)->allows('adjust', [LeaveLedgerEntry::class, $this->hkStaffEmp]));
        $this->assertFalse(Gate::forUser($this->foManagerUser)->allows('adjust', [LeaveLedgerEntry::class, $this->otherCompanyEmp]));

        // user (rank 1): strictly forbidden
        $this->assertFalse(Gate::forUser($this->foStaffUser)->allows('adjust', [LeaveLedgerEntry::class, $this->foStaffEmp]));

        // HTTP verification: admin_staff grants DP to staff & peer admin_staff, blocked on manager
        $this->actingAs($this->foAdminStaffUser)
            ->postJson(route('leave.ledger.adjust'), [
                'employee_id' => $this->foStaffEmp->id,
                'leave_type_id' => $dpType->id,
                'amount' => 1,
                'notes' => 'FO supervisor grants DP to staff',
            ])
            ->assertOk()
            ->assertJsonPath('data.expires_at', '2026-08-30');

        $this->actingAs($this->foAdminStaffUser)
            ->postJson(route('leave.ledger.adjust'), [
                'employee_id' => $this->foPeerAdminStaffEmp->id,
                'leave_type_id' => $eoType->id,
                'amount' => 1,
                'notes' => 'FO supervisor grants EO to peer supervisor',
            ])
            ->assertOk();

        $this->actingAs($this->foAdminStaffUser)
            ->postJson(route('leave.ledger.adjust'), [
                'employee_id' => $this->foManagerEmp->id,
                'leave_type_id' => $dpType->id,
                'amount' => 1,
                'notes' => 'Subordinate role attempting manager grant',
            ])
            ->assertForbidden();

        // HTTP verification: manager grants EO to FO admin_staff & peer manager, blocked on admin_hr & HK
        $this->actingAs($this->foManagerUser)
            ->postJson(route('leave.ledger.adjust'), [
                'employee_id' => $this->foAdminStaffEmp->id,
                'leave_type_id' => $eoType->id,
                'amount' => 1,
                'notes' => 'FO manager grants EO to supervisor',
            ])
            ->assertOk();

        $this->actingAs($this->foManagerUser)
            ->postJson(route('leave.ledger.adjust'), [
                'employee_id' => $this->adminHrEmp->id,
                'leave_type_id' => $dpType->id,
                'amount' => 1,
                'notes' => 'Manager attempting higher-rank HR grant',
            ])
            ->assertForbidden();

        $this->actingAs($this->foManagerUser)
            ->postJson(route('leave.ledger.adjust'), [
                'employee_id' => $this->hkStaffEmp->id,
                'leave_type_id' => $dpType->id,
                'amount' => 1,
                'notes' => 'Manager attempting cross-dept grant',
            ])
            ->assertForbidden();

        $this->actingAs($this->foStaffUser)
            ->postJson(route('leave.ledger.adjust'), [
                'employee_id' => $this->foStaffEmp->id,
                'leave_type_id' => $dpType->id,
                'amount' => 1,
                'notes' => 'Self adjustment should be blocked',
            ])
            ->assertForbidden();
    }

    public function test_leave_ui_scopes_searchable_select_by_department_and_role_hierarchy_with_alpine_auto_expiry(): void
    {
        // 1. admin_staff (FO) sees user & peer admin_staff in FO, excludes manager/admin_hr/super_user/HK/other-company
        $spvHtml = $this->actingAs($this->foAdminStaffUser)->get(route('leave.index'))->assertOk()->getContent();
        $this->assertStringContainsString(route('leave.ledger.adjust'), $spvHtml);
        $this->assertStringContainsString('syncAdjustExpiresAt', $spvHtml);
        $this->assertStringContainsString('data-validity-days="60"', $spvHtml);
        $this->assertStringContainsString('User fo_staff', $spvHtml);
        $this->assertStringContainsString('User fo_peer_spv', $spvHtml);
        $this->assertStringNotContainsString('User fo_mgr', $spvHtml);
        $this->assertStringNotContainsString('User hr', $spvHtml);
        $this->assertStringNotContainsString('User gm', $spvHtml);
        $this->assertStringNotContainsString('User hk_staff', $spvHtml);
        $this->assertStringNotContainsString('User other_staff', $spvHtml);

        // 2. manager (FO) sees manual form + user, admin_staff, peer manager in FO; excludes admin_hr, super_user, HK, foreign
        $mgrHtml = $this->actingAs($this->foManagerUser)->get(route('leave.index'))->assertOk()->getContent();
        $this->assertStringContainsString(route('leave.ledger.adjust'), $mgrHtml);
        $this->assertStringContainsString('User fo_staff', $mgrHtml);
        $this->assertStringContainsString('User fo_spv', $mgrHtml);
        $this->assertStringContainsString('User fo_peer_mgr', $mgrHtml);
        $this->assertStringNotContainsString('User hr', $mgrHtml);
        $this->assertStringNotContainsString('User gm', $mgrHtml);
        $this->assertStringNotContainsString('User hk_staff', $mgrHtml);
        $this->assertStringNotContainsString('User other_staff', $mgrHtml);

        // 3. Regular staff does NOT see the manual adjustment form
        $staffHtml = $this->actingAs($this->foStaffUser)->get(route('leave.index'))->assertOk()->getContent();
        $this->assertStringNotContainsString(route('leave.ledger.adjust'), $staffHtml);
    }

    public function test_dynamic_expiry_settings_ui_saves_days_and_months_with_null_fallback_safety(): void
    {
        Carbon::setTestNow(Carbon::create(2026, 7, 1, 9, 0, 0, 'Asia/Jakarta'));

        $dpType = LeaveType::findByCode('DP', $this->company->id);
        $alType = LeaveType::findByCode('AL', $this->company->id);

        // 1. Settings modal UI includes both validity_days and validity_months + priority helper hint
        $adminHtml = $this->actingAs($this->adminHrUser)->get(route('leave.index'))->assertOk()->getContent();
        $this->assertStringContainsString('name="validity_days"', $adminHtml);
        $this->assertStringContainsString('name="validity_months"', $adminHtml);
        $this->assertStringContainsString(__('leave.validity_priority_hint'), $adminHtml);

        // 2. Saving both validity_days=45 and validity_months=3 stores both and prioritizes Days (45d)
        $this->actingAs($this->adminHrUser)
            ->putJson(route('leave.types.updateSettings', $dpType), [
                'validity_days' => 45,
                'validity_months' => 3,
                'default_annual_quota' => '',
            ])
            ->assertOk()
            ->assertJsonPath('data.validity_days', 45)
            ->assertJsonPath('data.validity_months', 3);

        $dpType->refresh();
        $this->assertSame(45, $dpType->getEffectiveValidityDays($this->company->id));
        $this->assertSame('2026-08-15', $dpType->resolveDefaultExpiresAt($this->company->id));

        // 3. Submitting empty strings ("") stores null in company_leave_type_settings and falls back to global standard (60d DP, 18m AL)
        $this->actingAs($this->adminHrUser)
            ->putJson(route('leave.types.updateSettings', $dpType), [
                'validity_days' => '',
                'validity_months' => '',
                'default_annual_quota' => '',
            ])
            ->assertOk()
            ->assertJsonPath('data.validity_days', null)
            ->assertJsonPath('data.validity_months', null);

        $dpSetting = CompanyLeaveTypeSetting::withoutGlobalScopes()
            ->where('company_id', $this->company->id)
            ->where('leave_type_id', $dpType->id)
            ->firstOrFail();

        $this->assertNull($dpSetting->validity_days);
        $this->assertNull($dpSetting->validity_months);

        $dpType->refresh();
        $this->assertSame(60, $dpType->getEffectiveValidityDays($this->company->id));
        $this->assertSame('2026-08-30', $dpType->resolveDefaultExpiresAt($this->company->id));

        // Check AL fallback as well
        $this->actingAs($this->adminHrUser)
            ->putJson(route('leave.types.updateSettings', $alType), [
                'validity_days' => '',
                'validity_months' => '',
                'default_annual_quota' => 14,
            ])
            ->assertOk()
            ->assertJsonPath('data.validity_days', null)
            ->assertJsonPath('data.validity_months', null)
            ->assertJsonPath('data.default_annual_quota', 14);

        $alType->refresh();
        $this->assertNull($alType->getEffectiveValidityDays($this->company->id));
        $this->assertSame(18, $alType->getEffectiveValidityMonths($this->company->id));
        $this->assertSame('2028-01-01', $alType->resolveDefaultExpiresAt($this->company->id));
    }

    public function test_backend_safeguard_auto_calculates_expiry_when_blank_and_respects_custom_override(): void
    {
        Carbon::setTestNow(Carbon::create(2026, 7, 1, 10, 0, 0, 'Asia/Jakarta'));

        $dpType = LeaveType::findByCode('DP', $this->company->id);
        $eoType = LeaveType::findByCode('EO', $this->company->id);
        $alType = LeaveType::findByCode('AL', $this->company->id);

        $this->assertSame(60, $dpType->getEffectiveValidityDays($this->company->id));

        $dpEntry = $this->ledgerService->recordAdjustment($this->foStaffEmp, $dpType, 1, [
            'notes' => 'Auto 60d DP',
        ]);
        $this->assertSame('2026-08-30', $dpEntry->expires_at?->toDateString());

        $eoEntry = $this->ledgerService->recordAdjustment($this->foStaffEmp, $eoType, 1, [
            'expires_at' => '',
            'notes' => 'Auto 3m EO',
        ]);
        $this->assertSame('2026-10-01', $eoEntry->expires_at?->toDateString());

        $alEntry = $this->ledgerService->recordAdjustment($this->foStaffEmp, $alType, 2, [
            'notes' => 'Auto 18m AL',
        ]);
        $this->assertSame('2028-01-01', $alEntry->expires_at?->toDateString());

        $customDp = $this->ledgerService->recordAdjustment($this->foStaffEmp, $dpType, 1, [
            'expires_at' => '2026-09-15',
            'notes' => 'Custom DP expiry override',
        ]);
        $this->assertSame('2026-09-15', $customDp->expires_at?->toDateString());

        $this->actingAs($this->adminHrUser)
            ->postJson(route('leave.ledger.adjust'), [
                'employee_id' => $this->foStaffEmp->id,
                'leave_type_id' => $dpType->id,
                'amount' => 1,
                'expires_at' => 'not-a-valid-date',
                'notes' => 'Testing invalid date guard',
            ])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['expires_at']);

        $this->expectException(InvalidArgumentException::class);
        $this->ledgerService->recordAdjustment($this->foStaffEmp, $dpType, 1, [
            'expires_at' => 'not-a-valid-date',
            'notes' => 'Direct invalid date test',
        ]);
    }
}
