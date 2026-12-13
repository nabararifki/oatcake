<?php

namespace Tests\Feature;

use App\Models\Company;
use App\Models\Department;
use App\Models\Employee;
use App\Models\LeaveRequest;
use App\Models\LeaveType;
use App\Models\Tag;
use App\Models\User;
use App\Services\LeaveApprovalService;
use App\Services\LeaveLedgerService;
use App\Services\LeaveRequestService;
use Carbon\Carbon;
use Database\Seeders\CompanySeeder;
use Database\Seeders\DefaultTagSeeder;
use Database\Seeders\LeaveTypeSeeder;
use Database\Seeders\NovotelOrganizationSeeder;
use Database\Seeders\NovotelShiftSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class V140Phase1Test extends TestCase
{
    use RefreshDatabase;

    protected Company $companyA;
    protected Company $companyB;
    protected Department $foDeptA;
    protected Department $hkDeptA;
    protected Department $deptB;
    protected User $superAdmin;
    protected User $superUserA;
    protected User $hrUserA;
    protected User $foManagerUserA;
    protected Employee $foManagerEmpA;
    protected User $foAdminStaffUserA;
    protected Employee $foAdminStaffEmpA;
    protected User $foStaffUserA;
    protected Employee $foStaffEmpA;
    protected User $hkManagerUserA;
    protected Employee $hkManagerEmpA;
    protected User $hkStaffUserA;
    protected Employee $hkStaffEmpA;
    protected User $staffUserB;
    protected Employee $staffEmpB;
    protected Tag $viewAllLeavesTagA;
    protected Tag $hodTagA;
    protected Tag $modEligibleTagA;
    protected Tag $viewAllSchedulesTagA;
    protected Tag $viewAllAttendancesTagA;
    protected Tag $casTagA;
    protected Tag $dwTagA;
    protected Tag $ojtTagA;
    protected Tag $regularFirstAiderA;
    protected Tag $regularFireWardenA;
    protected LeaveLedgerService $ledgerService;
    protected LeaveRequestService $leaveRequestService;
    protected LeaveApprovalService $approvalService;

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('local');

        $this->seed([
            CompanySeeder::class,
            NovotelOrganizationSeeder::class,
            NovotelShiftSeeder::class,
            LeaveTypeSeeder::class,
        ]);

        $this->companyA = Company::where('code', 'NOVOTEL-YIA')->firstOrFail();
        DefaultTagSeeder::seedForCompany($this->companyA);

        $this->companyB = Company::create([
            'code' => 'MERCURE-SBY',
            'name' => 'Mercure Surabaya',
            'latitude' => -7.2856000,
            'longitude' => 112.7421000,
            'geofence_radius' => 150,
            'geofence_radius_meters' => 150,
            'timezone' => 'Asia/Jakarta',
            'is_active' => true,
        ]);

        $this->foDeptA = Department::withoutGlobalScopes()
            ->where('company_id', $this->companyA->id)
            ->where('code', 'FO')
            ->firstOrFail();

        $this->hkDeptA = Department::withoutGlobalScopes()
            ->where('company_id', $this->companyA->id)
            ->where('code', 'HK')
            ->firstOrFail();

        $this->deptB = Department::withoutGlobalScopes()->create([
            'company_id' => $this->companyB->id,
            'code' => 'FO',
            'name' => 'Front Office B',
            'is_operational' => true,
            'min_staff_per_shift' => 1,
            'is_executive_oversight' => false,
        ]);

        $this->viewAllLeavesTagA = Tag::withoutGlobalScopes()
            ->where('company_id', $this->companyA->id)
            ->where('system_code', Tag::SYSTEM_CODE_VIEW_ALL_LEAVES)
            ->firstOrFail();

        $this->hodTagA = Tag::withoutGlobalScopes()
            ->where('company_id', $this->companyA->id)
            ->where('system_code', 'HOD')
            ->firstOrFail();

        $this->modEligibleTagA = Tag::withoutGlobalScopes()
            ->where('company_id', $this->companyA->id)
            ->where('system_code', 'MOD_ELIGIBLE')
            ->firstOrFail();

        $this->viewAllSchedulesTagA = Tag::withoutGlobalScopes()
            ->where('company_id', $this->companyA->id)
            ->where('system_code', 'VIEW_ALL_SCHEDULES')
            ->firstOrFail();

        $this->viewAllAttendancesTagA = Tag::withoutGlobalScopes()
            ->where('company_id', $this->companyA->id)
            ->where('system_code', 'VIEW_ALL_ATTENDANCES')
            ->firstOrFail();

        $this->casTagA = Tag::withoutGlobalScopes()
            ->where('company_id', $this->companyA->id)
            ->where('system_code', 'CAS')
            ->firstOrFail();

        $this->dwTagA = Tag::withoutGlobalScopes()
            ->where('company_id', $this->companyA->id)
            ->where('system_code', 'DW')
            ->firstOrFail();

        $this->ojtTagA = Tag::withoutGlobalScopes()
            ->where('company_id', $this->companyA->id)
            ->where('system_code', 'OJT')
            ->firstOrFail();

        $this->regularFirstAiderA = Tag::withoutGlobalScopes()->firstOrCreate(
            [
                'company_id' => $this->companyA->id,
                'code' => 'FIRST_AIDER',
            ],
            [
                'name' => 'First Aider Team',
                'badge_color' => '#10B981',
            ]
        );

        $this->regularFireWardenA = Tag::withoutGlobalScopes()->firstOrCreate(
            [
                'company_id' => $this->companyA->id,
                'code' => 'FIRE_WARDEN',
            ],
            [
                'name' => 'Fire Warden Team',
                'badge_color' => '#EF4444',
            ]
        );

        $this->superAdmin = User::factory()->create([
            'company_id' => null,
            'name' => 'Root Super Admin',
            'username' => 'v140_root_sa',
            'email' => 'v140.root@oatcake.test',
            'password' => Hash::make('Password123!'),
            'role' => 'super_admin',
            'is_active' => true,
        ]);

        $this->superUserA = User::factory()->create([
            'company_id' => $this->companyA->id,
            'name' => 'Owner Super User A',
            'username' => 'v140_owner_a',
            'email' => 'v140.owner@novotelyia.com',
            'role' => 'super_user',
            'is_active' => true,
        ]);

        $this->hrUserA = User::factory()->create([
            'company_id' => $this->companyA->id,
            'name' => 'Dewi HRD',
            'username' => 'v140_dewi_hr',
            'email' => 'v140.dewi.hr@novotelyia.com',
            'role' => 'admin_hr',
            'is_active' => true,
        ]);
        Employee::withoutGlobalScopes()->create([
            'company_id' => $this->companyA->id,
            'user_id' => $this->hrUserA->id,
            'department_id' => $this->foDeptA->id,
            'position' => 'HR Manager',
            'join_date' => '2022-01-01',
            'status' => 'active',
        ]);

        $this->foManagerUserA = User::factory()->create([
            'company_id' => $this->companyA->id,
            'name' => 'Hendra FO Manager',
            'username' => 'v140_hendra_mgr',
            'email' => 'v140.hendra@novotelyia.com',
            'role' => 'manager',
            'is_active' => true,
        ]);
        $this->foManagerEmpA = Employee::withoutGlobalScopes()->create([
            'company_id' => $this->companyA->id,
            'user_id' => $this->foManagerUserA->id,
            'department_id' => $this->foDeptA->id,
            'manager_id' => null,
            'position' => 'Front Office Manager',
            'join_date' => '2022-05-01',
            'status' => 'active',
        ]);

        $this->foAdminStaffUserA = User::factory()->create([
            'company_id' => $this->companyA->id,
            'name' => 'Raka FO Supervisor',
            'username' => 'v140_raka_spv',
            'email' => 'v140.raka@novotelyia.com',
            'role' => 'admin_staff',
            'is_active' => true,
        ]);
        $this->foAdminStaffEmpA = Employee::withoutGlobalScopes()->create([
            'company_id' => $this->companyA->id,
            'user_id' => $this->foAdminStaffUserA->id,
            'department_id' => $this->foDeptA->id,
            'manager_id' => $this->foManagerEmpA->id,
            'position' => 'Duty Supervisor',
            'join_date' => '2023-03-01',
            'status' => 'active',
        ]);

        $this->foStaffUserA = User::factory()->create([
            'company_id' => $this->companyA->id,
            'name' => 'Citra FO Agent',
            'username' => 'v140_citra_fo',
            'email' => 'v140.citra@novotelyia.com',
            'role' => 'user',
            'is_active' => true,
        ]);
        $this->foStaffEmpA = Employee::withoutGlobalScopes()->create([
            'company_id' => $this->companyA->id,
            'user_id' => $this->foStaffUserA->id,
            'department_id' => $this->foDeptA->id,
            'manager_id' => $this->foManagerEmpA->id,
            'position' => 'Guest Service Agent',
            'join_date' => '2024-01-10',
            'status' => 'active',
        ]);

        $this->hkManagerUserA = User::factory()->create([
            'company_id' => $this->companyA->id,
            'name' => 'Bambang HK Manager',
            'username' => 'v140_bambang_hk',
            'email' => 'v140.bambang@novotelyia.com',
            'role' => 'manager',
            'is_active' => true,
        ]);
        $this->hkManagerEmpA = Employee::withoutGlobalScopes()->create([
            'company_id' => $this->companyA->id,
            'user_id' => $this->hkManagerUserA->id,
            'department_id' => $this->hkDeptA->id,
            'manager_id' => null,
            'position' => 'Executive Housekeeper',
            'join_date' => '2022-06-01',
            'status' => 'active',
        ]);

        $this->hkStaffUserA = User::factory()->create([
            'company_id' => $this->companyA->id,
            'name' => 'Sari HK Attendant',
            'username' => 'v140_sari_hk',
            'email' => 'v140.sari@novotelyia.com',
            'role' => 'user',
            'is_active' => true,
        ]);
        $this->hkStaffEmpA = Employee::withoutGlobalScopes()->create([
            'company_id' => $this->companyA->id,
            'user_id' => $this->hkStaffUserA->id,
            'department_id' => $this->hkDeptA->id,
            'manager_id' => $this->hkManagerEmpA->id,
            'position' => 'Room Attendant',
            'join_date' => '2024-02-15',
            'status' => 'active',
        ]);

        $this->staffUserB = User::factory()->create([
            'company_id' => $this->companyB->id,
            'name' => 'Tenant B Agent',
            'username' => 'v140_tenant_b',
            'email' => 'v140.tenantb@mercure.test',
            'role' => 'user',
            'is_active' => true,
        ]);
        $this->staffEmpB = Employee::withoutGlobalScopes()->create([
            'company_id' => $this->companyB->id,
            'user_id' => $this->staffUserB->id,
            'department_id' => $this->deptB->id,
            'position' => 'Guest Service Agent B',
            'join_date' => '2024-03-01',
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

    public function test_view_all_leaves_system_tag_is_provisioned_idempotently_and_isolated_per_tenant(): void
    {
        // Newly created company B automatically received VIEW_ALL_LEAVES via DefaultTagSeeder
        $tagB = Tag::withoutGlobalScopes()
            ->where('company_id', $this->companyB->id)
            ->where('system_code', Tag::SYSTEM_CODE_VIEW_ALL_LEAVES)
            ->first();

        $this->assertNotNull($tagB);
        $this->assertTrue($tagB->isSystemTag());
        $this->assertSame('VIEW_ALL_LEAVES', $tagB->code);

        // Migration up() is idempotent across existing companies (re-creates when missing without duplicating)
        Tag::withoutGlobalScopes()->where('id', $this->viewAllLeavesTagA->id)->delete();
        $this->assertDatabaseMissing('tags', [
            'company_id' => $this->companyA->id,
            'system_code' => Tag::SYSTEM_CODE_VIEW_ALL_LEAVES,
        ]);

        $migration = require database_path('migrations/2026_12_13_000003_seed_view_all_leaves_system_tag.php');
        $migration->up();
        $migration->up();

        $reseededCountA = Tag::withoutGlobalScopes()
            ->where('company_id', $this->companyA->id)
            ->where('system_code', Tag::SYSTEM_CODE_VIEW_ALL_LEAVES)
            ->count();
        $this->assertSame(1, $reseededCountA);

        $this->viewAllLeavesTagA = Tag::withoutGlobalScopes()
            ->where('company_id', $this->companyA->id)
            ->where('system_code', Tag::SYSTEM_CODE_VIEW_ALL_LEAVES)
            ->firstOrFail();

        // Cross-tenant isolation: Company A holder cannot access Company B leave or ledger
        Carbon::setTestNow(Carbon::create(2026, 7, 1, 9, 0, 0, 'Asia/Jakarta'));
        $this->foStaffEmpA->tags()->sync([$this->viewAllLeavesTagA->id]);

        $alB = LeaveType::findByCode('AL', $this->companyB->id);
        $this->ledgerService->recordAccrual($this->staffEmpB, $alB, 12, ['accrual_year' => 2026]);
        $reqB = $this->leaveRequestService->submitRequest($this->staffEmpB, [
            'leave_type_id' => $alB->id,
            'start_date' => '2026-07-10',
            'end_date' => '2026-07-11',
            'reason' => 'Cuti rahasia Tenant B.',
        ], null, $this->staffUserB);

        $this->actingAs($this->foStaffUserA)
            ->get(route('leave.index'))
            ->assertOk()
            ->assertDontSee('Tenant B Agent')
            ->assertDontSee('Cuti rahasia Tenant B.');

        $this->actingAs($this->foStaffUserA)->get(route('leave.print', $reqB))->assertForbidden();
        $this->actingAs($this->foStaffUserA)->getJson(route('leave.smartAnalysis', $reqB))->assertForbidden();
        $this->actingAs($this->foStaffUserA)->getJson(route('leave.ledger.history', $this->staffEmpB))->assertForbidden();
    }

    public function test_user_with_view_all_leaves_has_strict_read_only_access_to_all_leaves_and_ledgers(): void
    {
        Carbon::setTestNow(Carbon::create(2026, 7, 1, 9, 0, 0, 'Asia/Jakarta'));

        $alA = LeaveType::findByCode('AL', $this->companyA->id);
        $dpA = LeaveType::findByCode('DP', $this->companyA->id);
        $this->ledgerService->recordAccrual($this->hkStaffEmpA, $alA, 12, ['accrual_year' => 2026]);
        $this->ledgerService->recordCredit($this->hkStaffEmpA, $dpA, 3, ['notes' => 'DP lembur HK']);

        $attachment = UploadedFile::fake()->image('surat_hk.jpg', 640, 480);
        $hkReqPendingMgr = $this->leaveRequestService->submitRequest($this->hkStaffEmpA, [
            'leave_type_id' => $alA->id,
            'start_date' => '2026-07-15',
            'end_date' => '2026-07-16',
            'reason' => 'Acara keluarga Sari HK.',
        ], $attachment, $this->hkStaffUserA);

        $hkReqApproved = $this->leaveRequestService->submitRequest($this->hkStaffEmpA, [
            'leave_type_id' => $dpA->id,
            'start_date' => '2026-07-20',
            'end_date' => '2026-07-20',
            'reason' => 'Cuti DP Sari HK.',
        ], null, $this->hkStaffUserA);
        $hkReqApproved = $this->approvalService->approveTier1($hkReqApproved, $this->hkManagerUserA);
        $hkReqApproved = $this->approvalService->approveTier2($hkReqApproved, $this->hrUserA);

        // Before tag: foStaffUserA cannot see hkStaff's requests or ledger
        $this->actingAs($this->foStaffUserA)
            ->get(route('leave.index'))
            ->assertOk()
            ->assertDontSee('Acara keluarga Sari HK.');
        $this->actingAs($this->foStaffUserA)->get(route('leave.print', $hkReqApproved))->assertForbidden();
        $this->actingAs($this->foStaffUserA)->getJson(route('leave.ledger.history', $this->hkStaffEmpA))->assertForbidden();

        // Assign VIEW_ALL_LEAVES to regular user foStaffUserA
        $this->foStaffEmpA->tags()->sync([$this->viewAllLeavesTagA->id]);
        $this->foStaffUserA->refresh();

        // Can view all requests across departments + filter by HK department + open ledger console
        $leavePageHtml = $this->actingAs($this->foStaffUserA)
            ->get(route('leave.index', ['department_id' => $this->hkDeptA->id]))
            ->assertOk()
            ->getContent();

        $this->assertStringContainsString('Sari HK Attendant', $leavePageHtml);
        $this->assertStringContainsString('Acara keluarga Sari HK.', $leavePageHtml);
        $this->assertStringContainsString(route('leave.print', $hkReqApproved), $leavePageHtml);
        $this->assertStringContainsString($this->hkStaffEmpA->uuid, $leavePageHtml);
        $this->assertStringContainsString('leave-ledger-modal', $leavePageHtml);

        // Must NOT expose any write action buttons or ledger adjustment form
        $this->assertStringNotContainsString(route('leave.approveTier1', $hkReqPendingMgr), $leavePageHtml);
        $this->assertStringNotContainsString(route('leave.reject', $hkReqPendingMgr), $leavePageHtml);
        $this->assertStringNotContainsString(route('leave.rollbackApproval', $hkReqApproved), $leavePageHtml);
        $this->assertStringNotContainsString(route('leave.ledger.adjust'), $leavePageHtml);

        // Read endpoints succeed
        $this->actingAs($this->foStaffUserA)->get(route('leave.attachment', $hkReqPendingMgr))->assertOk();
        $this->actingAs($this->foStaffUserA)->get(route('leave.print', $hkReqApproved))->assertOk();
        $this->actingAs($this->foStaffUserA)->getJson(route('leave.smartAnalysis', $hkReqPendingMgr))->assertOk();
        $this->actingAs($this->foStaffUserA)
            ->getJson(route('leave.ledger.history', $this->hkStaffEmpA))
            ->assertOk()
            ->assertJsonPath('can_adjust', false)
            ->assertJsonPath('balances.AL.available_balance', 10);

        // All write / approval / mutation endpoints MUST return 403 Forbidden
        $this->actingAs($this->foStaffUserA)->postJson(route('leave.approveTier1', $hkReqPendingMgr))->assertForbidden();
        $this->actingAs($this->foStaffUserA)->postJson(route('leave.reject', $hkReqPendingMgr), ['reason' => 'Percobaan tolak tidak sah.'])->assertForbidden();
        $this->actingAs($this->foStaffUserA)->postJson(route('leave.rollbackApproval', $hkReqApproved), ['reason' => 'Percobaan rollback tidak sah.'])->assertForbidden();
        $this->actingAs($this->foStaffUserA)->putJson(route('leave.update', $hkReqPendingMgr), [
            'leave_type_id' => $alA->id,
            'start_date' => '2026-07-15',
            'end_date' => '2026-07-16',
            'reason' => 'Ubah milik orang lain.',
        ])->assertForbidden();
        $this->actingAs($this->foStaffUserA)->postJson(route('leave.cancel', $hkReqPendingMgr))->assertForbidden();
        $this->actingAs($this->foStaffUserA)->postJson(route('leave.ledger.adjust'), [
            'employee_id' => $this->hkStaffEmpA->id,
            'leave_type_id' => $dpA->id,
            'amount' => 2,
            'notes' => 'Percobaan adjust oleh user.',
        ])->assertForbidden();
    }

    public function test_supervisor_or_manager_with_view_all_leaves_separates_read_only_vs_adjust_per_target_employee(): void
    {
        Carbon::setTestNow(Carbon::create(2026, 7, 1, 9, 0, 0, 'Asia/Jakarta'));

        $dpA = LeaveType::findByCode('DP', $this->companyA->id);
        $this->ledgerService->recordCredit($this->foStaffEmpA, $dpA, 2, ['notes' => 'DP awal FO']);
        $this->ledgerService->recordCredit($this->hkStaffEmpA, $dpA, 4, ['notes' => 'DP awal HK']);

        $hkReq = $this->leaveRequestService->submitRequest($this->hkStaffEmpA, [
            'leave_type_id' => $dpA->id,
            'start_date' => '2026-07-18',
            'end_date' => '2026-07-18',
            'reason' => 'Cuti DP Sari HK lintas dept.',
        ], null, $this->hkStaffUserA);

        // Assign VIEW_ALL_LEAVES to foAdminStaffUserA (FO Supervisor, admin_staff)
        $this->foAdminStaffEmpA->tags()->sync([$this->viewAllLeavesTagA->id]);
        $this->foAdminStaffUserA->refresh();

        // Can read HK leave request, print, and smart analysis, but CANNOT approve/reject HK request
        $this->actingAs($this->foAdminStaffUserA)->get(route('leave.print', $hkReq))->assertOk();
        $this->actingAs($this->foAdminStaffUserA)->getJson(route('leave.smartAnalysis', $hkReq))->assertOk();
        $this->actingAs($this->foAdminStaffUserA)->postJson(route('leave.approveTier1', $hkReq))->assertForbidden();
        $this->actingAs($this->foAdminStaffUserA)->postJson(route('leave.reject', $hkReq), ['reason' => 'Tolak lintas dept ilegal.'])->assertForbidden();

        // Ledger history dynamically returns can_adjust=true for lower-rank FO staff,
        // and can_adjust=false for cross-department HK staff and higher-rank FO manager
        $this->actingAs($this->foAdminStaffUserA)
            ->getJson(route('leave.ledger.history', $this->foStaffEmpA))
            ->assertOk()
            ->assertJsonPath('can_adjust', true);

        $this->actingAs($this->foAdminStaffUserA)
            ->getJson(route('leave.ledger.history', $this->hkStaffEmpA))
            ->assertOk()
            ->assertJsonPath('can_adjust', false);

        $this->actingAs($this->foAdminStaffUserA)
            ->getJson(route('leave.ledger.history', $this->foManagerEmpA))
            ->assertOk()
            ->assertJsonPath('can_adjust', false);

        // Backend adjust: allowed for FO regular staff DP, forbidden (403) for HK staff and FO manager
        $this->actingAs($this->foAdminStaffUserA)
            ->postJson(route('leave.ledger.adjust'), [
                'employee_id' => $this->foStaffEmpA->id,
                'leave_type_id' => $dpA->id,
                'amount' => 1,
                'notes' => 'Tambahan DP lembur FO yang sah.',
            ])
            ->assertOk();

        $this->actingAs($this->foAdminStaffUserA)
            ->postJson(route('leave.ledger.adjust'), [
                'employee_id' => $this->hkStaffEmpA->id,
                'leave_type_id' => $dpA->id,
                'amount' => 1,
                'notes' => 'Percobaan adjust lintas departemen.',
            ])
            ->assertForbidden();

        $this->actingAs($this->foAdminStaffUserA)
            ->postJson(route('leave.ledger.adjust'), [
                'employee_id' => $this->foManagerEmpA->id,
                'leave_type_id' => $dpA->id,
                'amount' => 1,
                'notes' => 'Percobaan adjust atasan sendiri.',
            ])
            ->assertForbidden();

        // UI /leave embeds per-employee can_adjust flags & dynamic Alpine x-show guard
        $leaveHtml = $this->actingAs($this->foAdminStaffUserA)
            ->get(route('leave.index'))
            ->assertOk()
            ->getContent();

        $this->assertStringContainsString('Cuti DP Sari HK lintas dept.', $leaveHtml);
        $this->assertStringContainsString('x-show="canAdjustSelectedLedgerEmployee"', $leaveHtml);
        $this->assertStringContainsString(__('leave.ledger_readonly_notice'), $leaveHtml);
        $this->assertStringNotContainsString(route('leave.approveTier1', $hkReq), $leaveHtml);
    }

    public function test_system_tags_are_hidden_from_manager_and_admin_staff_on_create_and_edit_staff_but_visible_to_admin_hr_plus(): void
    {
        // Manager & Admin Staff MUST see operational tags (CAS/DW/OJT) + regular tags,
        // and MUST NOT see the 5 privileged system tags (HOD, MOD_ELIGIBLE, VIEW_ALL_*) on Create or Edit Staff.
        foreach ([$this->foManagerUserA, $this->foAdminStaffUserA] as $restrictedActor) {
            $createHtml = $this->actingAs($restrictedActor)
                ->get(route('staff.create'))
                ->assertOk()
                ->getContent();

            $this->assertStringContainsString('value="'.$this->regularFirstAiderA->id.'"', $createHtml);
            $this->assertStringContainsString('FIRST_AIDER', $createHtml);
            $this->assertStringContainsString('value="'.$this->casTagA->id.'"', $createHtml);
            $this->assertStringContainsString('value="'.$this->dwTagA->id.'"', $createHtml);
            $this->assertStringContainsString('value="'.$this->ojtTagA->id.'"', $createHtml);

            $this->assertStringNotContainsString('value="'.$this->viewAllLeavesTagA->id.'"', $createHtml);
            $this->assertStringNotContainsString('value="'.$this->hodTagA->id.'"', $createHtml);
            $this->assertStringNotContainsString('value="'.$this->modEligibleTagA->id.'"', $createHtml);
            $this->assertStringNotContainsString('value="'.$this->viewAllSchedulesTagA->id.'"', $createHtml);
            $this->assertStringNotContainsString('value="'.$this->viewAllAttendancesTagA->id.'"', $createHtml);
            $this->assertStringNotContainsString('VIEW_ALL_LEAVES', $createHtml);
            $this->assertStringNotContainsString('VIEW_ALL_ATTENDANCES', $createHtml);
            $this->assertStringNotContainsString('VIEW_ALL_SCHEDULES', $createHtml);

            $editHtml = $this->actingAs($restrictedActor)
                ->get(route('staff.edit', $this->foStaffEmpA))
                ->assertOk()
                ->getContent();

            $this->assertStringContainsString('value="'.$this->regularFirstAiderA->id.'"', $editHtml);
            $this->assertStringContainsString('FIRST_AIDER', $editHtml);
            $this->assertStringContainsString('value="'.$this->casTagA->id.'"', $editHtml);
            $this->assertStringContainsString('value="'.$this->dwTagA->id.'"', $editHtml);
            $this->assertStringContainsString('value="'.$this->ojtTagA->id.'"', $editHtml);

            $this->assertStringNotContainsString('value="'.$this->viewAllLeavesTagA->id.'"', $editHtml);
            $this->assertStringNotContainsString('value="'.$this->hodTagA->id.'"', $editHtml);
            $this->assertStringNotContainsString('value="'.$this->modEligibleTagA->id.'"', $editHtml);
            $this->assertStringNotContainsString('value="'.$this->viewAllSchedulesTagA->id.'"', $editHtml);
            $this->assertStringNotContainsString('value="'.$this->viewAllAttendancesTagA->id.'"', $editHtml);
            $this->assertStringNotContainsString('VIEW_ALL_LEAVES', $editHtml);
        }

        // Admin HR, Super User, and Super Admin MUST see all system tags including VIEW_ALL_LEAVES
        foreach ([$this->hrUserA, $this->superUserA] as $privilegedActor) {
            $createHtml = $this->actingAs($privilegedActor)
                ->get(route('staff.create'))
                ->assertOk()
                ->getContent();

            $this->assertStringContainsString('value="'.$this->viewAllLeavesTagA->id.'"', $createHtml);
            $this->assertStringContainsString('value="'.$this->hodTagA->id.'"', $createHtml);
            $this->assertStringContainsString('VIEW_ALL_LEAVES', $createHtml);

            $editHtml = $this->actingAs($privilegedActor)
                ->get(route('staff.edit', $this->foStaffEmpA))
                ->assertOk()
                ->getContent();

            $this->assertStringContainsString('value="'.$this->viewAllLeavesTagA->id.'"', $editHtml);
            $this->assertStringContainsString('VIEW_ALL_LEAVES', $editHtml);
        }

        $saCreateHtml = $this->actingAs($this->superAdmin)
            ->withSession(['active_company_id' => $this->companyA->id])
            ->get(route('staff.create'))
            ->assertOk()
            ->getContent();
        $this->assertStringContainsString('VIEW_ALL_LEAVES', $saCreateHtml);
    }

    public function test_manager_and_admin_staff_preserve_existing_system_tags_when_editing_staff(): void
    {
        // HR assigns HOD + VIEW_ALL_LEAVES (system tags) + FIRST_AIDER (regular tag) to foStaffEmpA
        $this->foStaffEmpA->tags()->sync([
            $this->hodTagA->id,
            $this->viewAllLeavesTagA->id,
            $this->regularFirstAiderA->id,
        ]);

        // Manager edits foStaffEmpA, replacing FIRST_AIDER with FIRE_WARDEN (omitting hidden system tags)
        $this->actingAs($this->foManagerUserA)
            ->put(route('staff.update', $this->foStaffEmpA), [
                'name' => 'Citra FO Agent Senior',
                'username' => $this->foStaffUserA->username,
                'email' => $this->foStaffUserA->email,
                'department_id' => $this->foDeptA->id,
                'position' => 'Senior Guest Agent',
                'status' => 'active',
                'role' => 'user',
                'manager_id' => $this->foManagerEmpA->id,
                'tags' => [$this->regularFireWardenA->id],
            ])
            ->assertRedirect(route('staff.index'));

        $attachedIds = $this->foStaffEmpA->fresh()->tags()->withoutGlobalScopes()->pluck('tags.id')->all();

        $this->assertContains($this->hodTagA->id, $attachedIds);
        $this->assertContains($this->viewAllLeavesTagA->id, $attachedIds);
        $this->assertContains($this->regularFireWardenA->id, $attachedIds);
        $this->assertNotContains($this->regularFirstAiderA->id, $attachedIds);

        // Admin Staff edits foStaffEmpA with empty regular tags array -> regular tags cleared, system tags STILL preserved!
        $this->actingAs($this->foAdminStaffUserA)
            ->put(route('staff.update', $this->foStaffEmpA), [
                'name' => 'Citra FO Agent Lead',
                'username' => $this->foStaffUserA->username,
                'email' => $this->foStaffUserA->email,
                'department_id' => $this->foDeptA->id,
                'position' => 'Lead Guest Agent',
                'status' => 'active',
                'role' => 'user',
                'manager_id' => $this->foManagerEmpA->id,
                'tags' => [],
            ])
            ->assertRedirect(route('staff.index'));

        $afterSpvIds = $this->foStaffEmpA->fresh()->tags()->withoutGlobalScopes()->pluck('tags.id')->all();
        $this->assertContains($this->hodTagA->id, $afterSpvIds);
        $this->assertContains($this->viewAllLeavesTagA->id, $afterSpvIds);
        $this->assertNotContains($this->regularFireWardenA->id, $afterSpvIds);
    }

    public function test_manager_and_admin_staff_cannot_tamper_system_tags_via_create_or_update_payload_while_admin_hr_can(): void
    {
        // 1. Tamper on Create Staff by manager & admin_staff
        foreach ([$this->foManagerUserA, $this->foAdminStaffUserA] as $idx => $actor) {
            $username = 'tamper_create_'.$idx;
            $this->actingAs($actor)
                ->from(route('staff.create'))
                ->post(route('staff.store'), [
                    'name' => 'Tamper Candidate '.$idx,
                    'username' => $username,
                    'email' => "tamper.create.{$idx}@novotelyia.com",
                    'department_id' => $this->foDeptA->id,
                    'position' => 'Agent',
                    'join_date' => '2026-07-01',
                    'role' => 'user',
                    'tags' => [$this->viewAllLeavesTagA->id],
                ])
                ->assertSessionHasErrors(['tags.0']);

            $this->assertDatabaseMissing('users', ['username' => $username]);
        }

        // 2. Tamper on Edit Staff by manager & admin_staff (JSON + Form)
        foreach ([$this->foManagerUserA, $this->foAdminStaffUserA] as $actor) {
            $this->actingAs($actor)
                ->putJson(route('staff.update', $this->foStaffEmpA), [
                    'name' => 'Citra Tampered',
                    'username' => $this->foStaffUserA->username,
                    'email' => $this->foStaffUserA->email,
                    'department_id' => $this->foDeptA->id,
                    'position' => 'Guest Service Agent',
                    'status' => 'active',
                    'role' => 'user',
                    'tags' => [$this->hodTagA->id],
                ])
                ->assertStatus(422)
                ->assertJsonValidationErrors(['tags.0']);

            $this->assertDatabaseMissing('employee_tags', [
                'employee_id' => $this->foStaffEmpA->id,
                'tag_id' => $this->hodTagA->id,
            ]);
        }

        // 3. Admin HR CAN assign and remove VIEW_ALL_LEAVES cleanly on Create & Edit
        $this->actingAs($this->hrUserA)
            ->post(route('staff.store'), [
                'name' => 'HR Provisioned Viewer',
                'username' => 'hr_view_leaves_staff',
                'email' => 'hr.view.leaves@novotelyia.com',
                'department_id' => $this->foDeptA->id,
                'position' => 'Payroll Auditor',
                'join_date' => '2026-07-01',
                'role' => 'user',
                'tags' => [$this->viewAllLeavesTagA->id, $this->regularFirstAiderA->id],
            ])
            ->assertRedirect(route('staff.index'));

        $createdUser = User::where('username', 'hr_view_leaves_staff')->firstOrFail();
        $createdEmp = Employee::withoutGlobalScopes()->where('user_id', $createdUser->id)->firstOrFail();

        $this->assertDatabaseHas('employee_tags', [
            'employee_id' => $createdEmp->id,
            'tag_id' => $this->viewAllLeavesTagA->id,
        ]);

        $this->actingAs($this->hrUserA)
            ->put(route('staff.update', $createdEmp), [
                'name' => 'HR Provisioned Viewer',
                'username' => 'hr_view_leaves_staff',
                'email' => 'hr.view.leaves@novotelyia.com',
                'department_id' => $this->foDeptA->id,
                'position' => 'Payroll Auditor',
                'status' => 'active',
                'role' => 'user',
                'tags' => [$this->regularFirstAiderA->id],
            ])
            ->assertRedirect(route('staff.index'));

        $this->assertDatabaseMissing('employee_tags', [
            'employee_id' => $createdEmp->id,
            'tag_id' => $this->viewAllLeavesTagA->id,
        ]);
    }

    public function test_manager_and_admin_staff_can_assign_and_remove_cas_dw_ojt_while_preserving_restricted_system_tags(): void
    {
        // Operational tags (CAS, DW, OJT) remain protected as default system tags against deletion in Company Settings,
        // while not classified as admin_hr-restricted privileged tags.
        foreach ([$this->casTagA, $this->dwTagA, $this->ojtTagA] as $opTag) {
            $this->assertTrue($opTag->isSystemTag());
            $this->assertFalse($opTag->isRestrictedSystemTag());
            $this->actingAs($this->hrUserA)
                ->delete(route('settings.tags.destroy', $opTag))
                ->assertSessionHasErrors();
            $this->assertDatabaseHas('tags', ['id' => $opTag->id]);
        }
        $this->assertTrue($this->hodTagA->isRestrictedSystemTag());

        // 1. Manager CAN create staff with CAS, DW, OJT assigned
        $this->actingAs($this->foManagerUserA)
            ->post(route('staff.store'), [
                'name' => 'Manager Casual Staff',
                'username' => 'mgr_cas_dw_ojt',
                'email' => 'mgr.cas@novotelyia.com',
                'department_id' => $this->foDeptA->id,
                'position' => 'Casual Waiter',
                'join_date' => '2026-07-01',
                'role' => 'user',
                'tags' => [$this->casTagA->id, $this->dwTagA->id, $this->ojtTagA->id, $this->regularFirstAiderA->id],
            ])
            ->assertRedirect(route('staff.index'));

        $newEmp = Employee::withoutGlobalScopes()
            ->whereHas('user', fn ($q) => $q->where('username', 'mgr_cas_dw_ojt'))
            ->firstOrFail();

        $createdTagIds = $newEmp->tags()->withoutGlobalScopes()->pluck('tags.id')->all();
        $this->assertContains($this->casTagA->id, $createdTagIds);
        $this->assertContains($this->dwTagA->id, $createdTagIds);
        $this->assertContains($this->ojtTagA->id, $createdTagIds);
        $this->assertContains($this->regularFirstAiderA->id, $createdTagIds);

        // 2. Attach restricted system tag (HOD + VIEW_ALL_LEAVES) via HR, then let Admin Staff edit:
        //    keep OJT, ADD regularFireWardenA, and REMOVE CAS & DW.
        //    Verify CAS & DW are detached (NOT preserved!), while HOD + VIEW_ALL_LEAVES remain preserved.
        $newEmp->tags()->sync([
            $this->hodTagA->id,
            $this->viewAllLeavesTagA->id,
            $this->casTagA->id,
            $this->dwTagA->id,
            $this->ojtTagA->id,
        ]);

        $this->actingAs($this->foAdminStaffUserA)
            ->put(route('staff.update', $newEmp), [
                'name' => 'Supervisor Updated Casual',
                'username' => 'mgr_cas_dw_ojt',
                'email' => 'mgr.cas@novotelyia.com',
                'department_id' => $this->foDeptA->id,
                'position' => 'OJT Trainee',
                'status' => 'active',
                'role' => 'user',
                'manager_id' => $this->foManagerEmpA->id,
                'tags' => [$this->ojtTagA->id, $this->regularFireWardenA->id],
            ])
            ->assertRedirect(route('staff.index'));

        $afterSpvTagIds = $newEmp->fresh()->tags()->withoutGlobalScopes()->pluck('tags.id')->all();
        $this->assertContains($this->hodTagA->id, $afterSpvTagIds);
        $this->assertContains($this->viewAllLeavesTagA->id, $afterSpvTagIds);
        $this->assertContains($this->ojtTagA->id, $afterSpvTagIds);
        $this->assertContains($this->regularFireWardenA->id, $afterSpvTagIds);
        $this->assertNotContains($this->casTagA->id, $afterSpvTagIds);
        $this->assertNotContains($this->dwTagA->id, $afterSpvTagIds);

        // 3. Manager removes OJT as well (empty tags array) -> OJT detached, restricted tags still preserved
        $this->actingAs($this->foManagerUserA)
            ->put(route('staff.update', $newEmp), [
                'name' => 'Manager Cleared OJT',
                'username' => 'mgr_cas_dw_ojt',
                'email' => 'mgr.cas@novotelyia.com',
                'department_id' => $this->foDeptA->id,
                'position' => 'Full Staff',
                'status' => 'active',
                'role' => 'user',
                'manager_id' => $this->foManagerEmpA->id,
                'tags' => [],
            ])
            ->assertRedirect(route('staff.index'));

        $finalTagIds = $newEmp->fresh()->tags()->withoutGlobalScopes()->pluck('tags.id')->all();
        $this->assertContains($this->hodTagA->id, $finalTagIds);
        $this->assertContains($this->viewAllLeavesTagA->id, $finalTagIds);
        $this->assertNotContains($this->ojtTagA->id, $finalTagIds);
        $this->assertNotContains($this->casTagA->id, $finalTagIds);
        $this->assertNotContains($this->dwTagA->id, $finalTagIds);
    }
}
