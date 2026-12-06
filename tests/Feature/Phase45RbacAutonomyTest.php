<?php

namespace Tests\Feature;

use App\Models\Company;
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
use Tests\TestCase;

class Phase45RbacAutonomyTest extends TestCase
{
    use RefreshDatabase;

    protected Company $company;
    protected Company $otherCompany;
    protected Department $foDept;
    protected Department $hkDept;
    protected Department $otherDept;
    protected User $superUser;
    protected User $adminHrUser;
    protected User $foManagerUser;
    protected User $foAdminStaffUser;
    protected User $foPeerAdminStaffUser;
    protected User $foStaffUser;
    protected Employee $superUserEmp;
    protected Employee $adminHrEmp;
    protected Employee $foManagerEmp;
    protected Employee $foAdminStaffEmp;
    protected Employee $foPeerAdminStaffEmp;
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

        $this->superUser = $this->createUserWithEmployee('super_user', $this->foDept, 'su_fo', 'Super User FO');
        $this->adminHrUser = $this->createUserWithEmployee('admin_hr', $this->foDept, 'hr_fo', 'Admin HR FO');
        $this->foManagerUser = $this->createUserWithEmployee('manager', $this->foDept, 'mgr_fo', 'Manager FO');
        $this->foAdminStaffUser = $this->createUserWithEmployee('admin_staff', $this->foDept, 'spv_fo', 'Supervisor FO');
        $this->foPeerAdminStaffUser = $this->createUserWithEmployee('admin_staff', $this->foDept, 'peer_spv_fo', 'Peer Supervisor FO');
        $this->foStaffUser = $this->createUserWithEmployee('user', $this->foDept, 'stf_fo', 'Regular Staff FO');

        $this->superUserEmp = $this->superUser->employee;
        $this->adminHrEmp = $this->adminHrUser->employee;
        $this->foManagerEmp = $this->foManagerUser->employee;
        $this->foAdminStaffEmp = $this->foAdminStaffUser->employee;
        $this->foPeerAdminStaffEmp = $this->foPeerAdminStaffUser->employee;
        $this->foStaffEmp = $this->foStaffUser->employee;

        $hkUser = $this->createUserWithEmployee('user', $this->hkDept, 'stf_hk', 'Regular Staff HK');
        $this->hkStaffEmp = $hkUser->employee;

        $this->otherCompany = Company::create([
            'code' => 'IBIS-P45',
            'name' => 'Ibis P45',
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
        $otherUser = $this->createUserWithEmployee('user', $this->otherDept, 'stf_other', 'Foreign Staff', $this->otherCompany);
        $this->otherCompanyEmp = $otherUser->employee;

        $this->ledgerService = app(LeaveLedgerService::class);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function createUserWithEmployee(
        string $role,
        Department $dept,
        string $tag,
        string $displayName,
        ?Company $company = null
    ): User {
        $targetCompany = $company ?? $this->company;

        $user = User::factory()->create([
            'company_id' => $targetCompany->id,
            'name' => $displayName,
            'username' => "u.{$tag}.{$targetCompany->id}",
            'email' => "u.{$tag}.{$targetCompany->id}@oatcake.test",
            'role' => $role,
            'is_active' => true,
        ]);

        Employee::withoutGlobalScopes()->create([
            'company_id' => $targetCompany->id,
            'user_id' => $user->id,
            'department_id' => $dept->id,
            'position' => $displayName,
            'join_date' => '2024-01-15',
            'status' => 'active',
        ]);

        return $user->load('employee');
    }

    public function test_al_ledger_adjustment_is_strictly_restricted_to_hr_and_above_in_backend_and_ui(): void
    {
        Carbon::setTestNow(Carbon::create(2026, 7, 1, 9, 0, 0, 'Asia/Jakarta'));

        $alType = LeaveType::findByCode('AL', $this->company->id);
        $dpType = LeaveType::findByCode('DP', $this->company->id);
        $eoType = LeaveType::findByCode('EO', $this->company->id);

        // Policy checks for AL
        $this->assertFalse(Gate::forUser($this->foAdminStaffUser)->allows('adjust', [LeaveLedgerEntry::class, $this->foStaffEmp, $alType]));
        $this->assertFalse(Gate::forUser($this->foManagerUser)->allows('adjust', [LeaveLedgerEntry::class, $this->foStaffEmp, $alType]));
        $this->assertTrue(Gate::forUser($this->adminHrUser)->allows('adjust', [LeaveLedgerEntry::class, $this->foStaffEmp, $alType]));
        $this->assertTrue(Gate::forUser($this->superUser)->allows('adjust', [LeaveLedgerEntry::class, $this->foStaffEmp, $alType]));

        // Policy checks for DP / EO remain allowed for admin_staff and manager in same department
        $this->assertTrue(Gate::forUser($this->foAdminStaffUser)->allows('adjust', [LeaveLedgerEntry::class, $this->foStaffEmp, $dpType]));
        $this->assertTrue(Gate::forUser($this->foManagerUser)->allows('adjust', [LeaveLedgerEntry::class, $this->foStaffEmp, $eoType]));

        // admin_staff and manager receive 403 when trying to adjust AL (by leave_type_id or leave_type_code)
        $this->actingAs($this->foAdminStaffUser)
            ->postJson(route('leave.ledger.adjust'), [
                'employee_id' => $this->foStaffEmp->id,
                'leave_type_id' => $alType->id,
                'amount' => 1,
                'notes' => 'Supervisor attempting AL grant',
            ])
            ->assertForbidden();

        $this->actingAs($this->foManagerUser)
            ->postJson(route('leave.ledger.adjust'), [
                'employee_id' => $this->foStaffEmp->id,
                'leave_type_id' => $alType->id,
                'amount' => 1,
                'notes' => 'Manager attempting AL grant by ID',
            ])
            ->assertForbidden();

        $this->actingAs($this->foManagerUser)
            ->postJson(route('leave.ledger.adjust'), [
                'employee_id' => $this->foStaffEmp->id,
                'leave_type_code' => 'AL',
                'amount' => 1,
                'notes' => 'Manager attempting AL grant by code',
            ])
            ->assertForbidden();

        $this->assertSame(0, $this->ledgerService->getBalance($this->foStaffEmp, 'AL'));

        // admin_staff and manager CAN still adjust DP and EO
        $this->actingAs($this->foAdminStaffUser)
            ->postJson(route('leave.ledger.adjust'), [
                'employee_id' => $this->foStaffEmp->id,
                'leave_type_id' => $dpType->id,
                'amount' => 1,
                'notes' => 'Supervisor valid DP grant',
            ])
            ->assertOk();

        $this->actingAs($this->foManagerUser)
            ->postJson(route('leave.ledger.adjust'), [
                'employee_id' => $this->foStaffEmp->id,
                'leave_type_id' => $eoType->id,
                'amount' => 1,
                'notes' => 'Manager valid EO grant',
            ])
            ->assertOk();

        // admin_hr & super_user CAN adjust AL
        $this->actingAs($this->adminHrUser)
            ->postJson(route('leave.ledger.adjust'), [
                'employee_id' => $this->foStaffEmp->id,
                'leave_type_id' => $alType->id,
                'amount' => 2,
                'notes' => 'HR valid AL adjustment',
            ])
            ->assertOk();

        $this->actingAs($this->superUser)
            ->postJson(route('leave.ledger.adjust'), [
                'employee_id' => $this->foStaffEmp->id,
                'leave_type_id' => $alType->id,
                'amount' => 1,
                'notes' => 'Super User valid AL adjustment',
            ])
            ->assertOk();

        $this->assertSame(3, $this->ledgerService->getBalance($this->foStaffEmp, 'AL'));

        // UI dropdown inside leave.ledger.adjust form excludes AL for admin_staff and manager, includes DP & EO
        foreach ([$this->foAdminStaffUser, $this->foManagerUser] as $deptActor) {
            $html = $this->actingAs($deptActor)->get(route('leave.index'))->assertOk()->getContent();
            $this->assertMatchesRegularExpression('/action="[^"]*\/leave\/ledger\/adjust"[\s\S]*?<\/form>/', $html);
            preg_match('/action="[^"]*\/leave\/ledger\/adjust"[\s\S]*?<\/form>/', $html, $formMatch);
            $adjustFormHtml = $formMatch[0] ?? '';

            $this->assertStringNotContainsString('value="' . $alType->id . '"', $adjustFormHtml);
            $this->assertStringContainsString('value="' . $dpType->id . '"', $adjustFormHtml);
            $this->assertStringContainsString('value="' . $eoType->id . '"', $adjustFormHtml);
        }

        // UI dropdown for admin_hr includes AL, DP, and EO
        $hrHtml = $this->actingAs($this->adminHrUser)->get(route('leave.index'))->assertOk()->getContent();
        preg_match('/action="[^"]*\/leave\/ledger\/adjust"[\s\S]*?<\/form>/', $hrHtml, $hrFormMatch);
        $hrAdjustFormHtml = $hrFormMatch[0] ?? '';
        $this->assertStringContainsString('value="' . $alType->id . '"', $hrAdjustFormHtml);
        $this->assertStringContainsString('value="' . $dpType->id . '"', $hrAdjustFormHtml);
        $this->assertStringContainsString('value="' . $eoType->id . '"', $hrAdjustFormHtml);
    }

    public function test_admin_staff_and_manager_staff_management_visibility_directory_filtering_and_crud_hierarchy(): void
    {
        // 1. Sidebar & Mobile Drawer visibility via EmployeePolicy::viewAny
        $this->assertTrue(Gate::forUser($this->foAdminStaffUser)->allows('viewAny', Employee::class));
        $this->assertTrue(Gate::forUser($this->foManagerUser)->allows('viewAny', Employee::class));
        $this->assertFalse(Gate::forUser($this->foStaffUser)->allows('viewAny', Employee::class));

        $spvDashHtml = $this->actingAs($this->foAdminStaffUser)->get(route('dashboard'))->assertOk()->getContent();
        $this->assertStringContainsString(route('staff.index'), $spvDashHtml);

        $userDashHtml = $this->actingAs($this->foStaffUser)->get(route('dashboard'))->assertOk()->getContent();
        $this->assertStringNotContainsString(route('staff.index'), $userDashHtml);

        // 2. EmployeePolicy::view honors department + rank <= actorRank
        $this->assertTrue(Gate::forUser($this->foAdminStaffUser)->allows('view', $this->foStaffEmp));
        $this->assertTrue(Gate::forUser($this->foAdminStaffUser)->allows('view', $this->foPeerAdminStaffEmp));
        $this->assertFalse(Gate::forUser($this->foAdminStaffUser)->allows('view', $this->foManagerEmp));
        $this->assertFalse(Gate::forUser($this->foAdminStaffUser)->allows('view', $this->adminHrEmp));
        $this->assertFalse(Gate::forUser($this->foAdminStaffUser)->allows('view', $this->hkStaffEmp));
        $this->assertFalse(Gate::forUser($this->foAdminStaffUser)->allows('view', $this->otherCompanyEmp));

        // 3. GET /staff as admin_staff (FO) shows user & peer admin_staff in FO; excludes manager, admin_hr, super_user, HK, foreign
        $spvStaffHtml = $this->actingAs($this->foAdminStaffUser)->get(route('staff.index'))->assertOk()->getContent();
        $this->assertStringContainsString('Regular Staff FO', $spvStaffHtml);
        $this->assertStringContainsString('Peer Supervisor FO', $spvStaffHtml);
        $this->assertStringNotContainsString('Manager FO', $spvStaffHtml);
        $this->assertStringNotContainsString('Admin HR FO', $spvStaffHtml);
        $this->assertStringNotContainsString('Super User FO', $spvStaffHtml);
        $this->assertStringNotContainsString('Regular Staff HK', $spvStaffHtml);
        $this->assertStringNotContainsString('Foreign Staff', $spvStaffHtml);

        // 4. GET /staff as manager (FO) shows user, admin_staff, manager in FO; excludes admin_hr, super_user, HK, foreign
        $mgrStaffHtml = $this->actingAs($this->foManagerUser)->get(route('staff.index'))->assertOk()->getContent();
        $this->assertStringContainsString('Regular Staff FO', $mgrStaffHtml);
        $this->assertStringContainsString('Supervisor FO', $mgrStaffHtml);
        $this->assertStringContainsString('Manager FO', $mgrStaffHtml);
        $this->assertStringNotContainsString('Admin HR FO', $mgrStaffHtml);
        $this->assertStringNotContainsString('Super User FO', $mgrStaffHtml);
        $this->assertStringNotContainsString('Regular Staff HK', $mgrStaffHtml);

        // 5. admin_staff CRUD within own department for lower rank ('user'), blocked for higher rank / other dept
        $this->actingAs($this->foAdminStaffUser)->get(route('staff.create'))->assertOk();

        $this->actingAs($this->foAdminStaffUser)
            ->post(route('staff.store'), [
                'name' => 'New FO Staff By Spv',
                'username' => 'new_fo_spv_staff',
                'email' => 'new.fo.spv.staff@oatcake.test',
                'department_id' => $this->foDept->id,
                'position' => 'Bellboy',
                'join_date' => '2026-07-01',
                'role' => 'user',
            ])
            ->assertRedirect(route('staff.index'));

        $createdStaff = Employee::withoutGlobalScopes()
            ->where('position', 'Bellboy')
            ->firstOrFail();

        // admin_staff cannot provision 'manager' or into HK department
        $this->actingAs($this->foAdminStaffUser)
            ->post(route('staff.store'), [
                'name' => 'Escalated Manager',
                'username' => 'esc_mgr_test',
                'email' => 'esc.mgr.test@oatcake.test',
                'department_id' => $this->foDept->id,
                'position' => 'Manager',
                'join_date' => '2026-07-01',
                'role' => 'manager',
            ])
            ->assertSessionHasErrors(['role']);

        $this->actingAs($this->foAdminStaffUser)
            ->post(route('staff.store'), [
                'name' => 'Cross Dept Staff',
                'username' => 'cross_dept_hk',
                'email' => 'cross.dept.hk@oatcake.test',
                'department_id' => $this->hkDept->id,
                'position' => 'Housekeeper',
                'join_date' => '2026-07-01',
                'role' => 'user',
            ])
            ->assertSessionHasErrors(['department_id']);

        // Edit / Update / Delete lower-rank FO staff succeeds
        $this->actingAs($this->foAdminStaffUser)->get(route('staff.edit', $createdStaff))->assertOk();

        $this->actingAs($this->foAdminStaffUser)
            ->put(route('staff.update', $createdStaff), [
                'name' => 'Updated FO Staff',
                'username' => 'new_fo_spv_staff',
                'email' => 'new.fo.spv.staff@oatcake.test',
                'department_id' => $this->foDept->id,
                'position' => 'Senior Bellboy',
                'status' => 'active',
                'role' => 'user',
            ])
            ->assertRedirect(route('staff.index'));

        $this->assertSame('Senior Bellboy', $createdStaff->fresh()->position);

        // Mutating equal/higher rank or other department returns 403
        $this->actingAs($this->foAdminStaffUser)->get(route('staff.edit', $this->foManagerEmp))->assertForbidden();
        $this->actingAs($this->foAdminStaffUser)->get(route('staff.edit', $this->adminHrEmp))->assertForbidden();
        $this->actingAs($this->foAdminStaffUser)->get(route('staff.edit', $this->hkStaffEmp))->assertForbidden();
        $this->actingAs($this->foAdminStaffUser)->delete(route('staff.destroy', $this->foManagerEmp))->assertForbidden();
        $this->actingAs($this->foAdminStaffUser)->delete(route('staff.destroy', $this->hkStaffEmp))->assertForbidden();

        // Deleting subordinate FO staff succeeds
        $this->actingAs($this->foAdminStaffUser)
            ->deleteJson(route('staff.destroy', $createdStaff))
            ->assertOk();

        $this->assertDatabaseMissing('employees', ['id' => $createdStaff->id]);
    }
}
