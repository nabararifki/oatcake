<?php

namespace Tests\Feature;

use App\Models\Attendance;
use App\Models\Company;
use App\Models\Department;
use App\Models\Employee;
use App\Models\LeaveRequest;
use App\Models\LeaveRequestApproval;
use App\Models\LeaveType;
use App\Models\Tag;
use App\Models\User;
use App\Services\LeaveLedgerService;
use App\Services\LeaveRequestService;
use Carbon\Carbon;
use Database\Seeders\CompanySeeder;
use Database\Seeders\LeaveTypeSeeder;
use Database\Seeders\NovotelOrganizationSeeder;
use Database\Seeders\NovotelShiftSeeder;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class V132Phase1Test extends TestCase
{
    use RefreshDatabase;

    protected Company $companyA;
    protected Company $companyB;
    protected Department $execDeptA;
    protected Department $foDeptA;
    protected Department $hkDeptA;
    protected Department $deptB;
    protected Tag $hodTagA;
    protected User $hrUserA;
    protected User $gmUserA;
    protected Employee $gmEmpA;
    protected User $foHodUserA;
    protected Employee $foHodEmpA;
    protected User $hkSupervisorUserA;
    protected Employee $hkSupervisorEmpA;
    protected User $hkUnrelatedStaffUserA;
    protected Employee $hkUnrelatedStaffEmpA;
    protected User $tenantBSubUser;
    protected Employee $tenantBSubEmp;
    protected LeaveLedgerService $ledgerService;
    protected LeaveRequestService $leaveRequestService;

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
        $this->companyB = Company::create([
            'code' => 'MERCURE-SBY',
            'name' => 'Mercure Surabaya',
            'latitude' => -7.2574720,
            'longitude' => 112.7520880,
            'geofence_radius' => 150,
            'geofence_radius_meters' => 150,
            'timezone' => 'Asia/Jakarta',
            'is_active' => true,
        ]);

        $this->execDeptA = Department::withoutGlobalScopes()->create([
            'company_id' => $this->companyA->id,
            'code' => 'EXEC',
            'name' => 'Executive Office',
            'is_operational' => false,
            'min_staff_per_shift' => 1,
            'is_executive_oversight' => true,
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
            'code' => 'FB',
            'name' => 'Food & Beverage',
            'is_operational' => true,
            'min_staff_per_shift' => 1,
            'is_executive_oversight' => false,
        ]);

        $this->hodTagA = Tag::withoutGlobalScopes()
            ->where('company_id', $this->companyA->id)
            ->where('code', 'HOD')
            ->firstOrFail();

        $this->hrUserA = User::factory()->create([
            'company_id' => $this->companyA->id,
            'name' => 'Dewi HRD',
            'username' => 'dewi_hrd',
            'email' => 'dewi.hrd@novotelyia.com',
            'role' => 'admin_hr',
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

        // GM (role: manager, manager_id = null, tagged HOD)
        $this->gmUserA = User::factory()->create([
            'company_id' => $this->companyA->id,
            'name' => 'Bima General Manager',
            'username' => 'bima_gm',
            'email' => 'bima.gm@novotelyia.com',
            'role' => 'manager',
            'is_active' => true,
        ]);
        $this->gmEmpA = Employee::withoutGlobalScopes()->create([
            'company_id' => $this->companyA->id,
            'user_id' => $this->gmUserA->id,
            'department_id' => $this->execDeptA->id,
            'manager_id' => null,
            'position' => 'General Manager',
            'join_date' => '2021-01-01',
            'status' => 'active',
        ]);
        $this->gmEmpA->tags()->syncWithoutDetaching([$this->hodTagA->id]);

        // FO HOD reporting directly to GM (different department: FO -> EXEC)
        $this->foHodUserA = User::factory()->create([
            'company_id' => $this->companyA->id,
            'name' => 'Hendra FO HOD',
            'username' => 'hendra_hod',
            'email' => 'hendra.hod@novotelyia.com',
            'role' => 'manager',
            'is_active' => true,
        ]);
        $this->foHodEmpA = Employee::withoutGlobalScopes()->create([
            'company_id' => $this->companyA->id,
            'user_id' => $this->foHodUserA->id,
            'department_id' => $this->foDeptA->id,
            'manager_id' => $this->gmEmpA->id,
            'position' => 'Front Office Manager',
            'join_date' => '2023-03-01',
            'status' => 'active',
        ]);
        $this->foHodEmpA->tags()->syncWithoutDetaching([$this->hodTagA->id]);

        // HK Supervisor (admin_staff) reporting directly to GM (cross-department: HK -> EXEC)
        $this->hkSupervisorUserA = User::factory()->create([
            'company_id' => $this->companyA->id,
            'name' => 'Raka HK Supervisor',
            'username' => 'raka_hk_spv',
            'email' => 'raka.spv@novotelyia.com',
            'role' => 'admin_staff',
            'is_active' => true,
        ]);
        $this->hkSupervisorEmpA = Employee::withoutGlobalScopes()->create([
            'company_id' => $this->companyA->id,
            'user_id' => $this->hkSupervisorUserA->id,
            'department_id' => $this->hkDeptA->id,
            'manager_id' => $this->gmEmpA->id,
            'position' => 'Housekeeping Supervisor',
            'join_date' => '2024-02-01',
            'status' => 'active',
        ]);

        // Unrelated HK staff (not under GM's manager_id, in HK dept)
        $this->hkUnrelatedStaffUserA = User::factory()->create([
            'company_id' => $this->companyA->id,
            'name' => 'Sari Unrelated HK',
            'username' => 'sari_hk',
            'email' => 'sari.hk@novotelyia.com',
            'role' => 'user',
            'is_active' => true,
        ]);
        $this->hkUnrelatedStaffEmpA = Employee::withoutGlobalScopes()->create([
            'company_id' => $this->companyA->id,
            'user_id' => $this->hkUnrelatedStaffUserA->id,
            'department_id' => $this->hkDeptA->id,
            'manager_id' => null,
            'position' => 'Room Attendant',
            'join_date' => '2024-06-01',
            'status' => 'active',
        ]);

        // Cross-tenant employee in Company B
        $this->tenantBSubUser = User::factory()->create([
            'company_id' => $this->companyB->id,
            'name' => 'Tono Tenant B',
            'username' => 'tono_b',
            'email' => 'tono@mercure.test',
            'role' => 'user',
            'is_active' => true,
        ]);
        $this->tenantBSubEmp = Employee::withoutGlobalScopes()->create([
            'company_id' => $this->companyB->id,
            'user_id' => $this->tenantBSubUser->id,
            'department_id' => $this->deptB->id,
            'manager_id' => $this->gmEmpA->id, // Even if manager_id were tampered across tenants, isolation must block!
            'position' => 'Waiter',
            'join_date' => '2024-06-01',
            'status' => 'active',
        ]);

        $this->ledgerService = app(LeaveLedgerService::class);
        $this->leaveRequestService = app(LeaveRequestService::class);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    public function test_hod_with_direct_manager_follows_tier1_superior_then_tier2_hrd_and_prints_consistently(): void
    {
        Carbon::setTestNow(Carbon::create(2026, 12, 1, 9, 0, 0, 'Asia/Jakarta'));
        app()->setLocale('id');

        $accrual = $this->ledgerService->recordAccrual($this->foHodEmpA, 'AL', 12, ['accrual_year' => 2026]);
        $alType = LeaveType::findByCode('AL', $this->companyA->id);

        // HOD submits leave -> starts in pending_manager & notifies direct manager (GM)
        $hodRequest = $this->leaveRequestService->submitRequest($this->foHodEmpA->fresh(), [
            'leave_type_id' => $alType->id,
            'start_date' => '2026-12-10',
            'end_date' => '2026-12-11',
            'reason' => 'Cuti tahunan HOD FO untuk urusan keluarga.',
        ], null, $this->foHodUserA);

        $this->assertSame(LeaveRequest::STATUS_PENDING_MANAGER, $hodRequest->status);
        $this->assertDatabaseHas('user_notifications', [
            'user_id' => $this->gmUserA->id,
            'category' => 'leave_submitted',
        ]);

        // HR cannot skip Tier 2 while still pending_manager
        $this->actingAs($this->hrUserA)
            ->postJson(route('leave.approveTier2', $hodRequest))
            ->assertStatus(422);

        // GM approves Tier 1 -> pending_hr & notifies HRD
        $this->actingAs($this->gmUserA)
            ->postJson(route('leave.approveTier1', $hodRequest), ['notes' => 'Disetujui atasan langsung (GM).'])
            ->assertOk()
            ->assertJsonPath('data.status', LeaveRequest::STATUS_PENDING_HR);

        $this->assertDatabaseHas('user_notifications', [
            'user_id' => $this->hrUserA->id,
            'category' => 'leave_tier1_approved',
        ]);

        // HRD approves Tier 2 -> approved + FIFO debit
        $this->actingAs($this->hrUserA)
            ->postJson(route('leave.approveTier2', $hodRequest), ['notes' => 'Disahkan HRD.'])
            ->assertOk()
            ->assertJsonPath('data.status', LeaveRequest::STATUS_APPROVED);

        $this->assertSame(10, (int) $accrual->fresh()->remaining_amount);

        // Print Receipt maps Tier 1 = GM (Disetujui Oleh) and Tier 2 = HRD (Diketahui Oleh)
        $printHtml = $this->actingAs($this->foHodUserA)
            ->get(route('leave.print', $hodRequest))
            ->assertOk()
            ->getContent();

        $this->assertStringContainsString('Hendra FO HOD', $printHtml);
        $this->assertStringContainsString('Bima General Manager', $printHtml);
        $this->assertStringContainsString('Dewi HRD', $printHtml);
        $this->assertStringContainsString(__('leave.print_sig_tier1'), $printHtml);
        $this->assertStringContainsString(__('leave.print_sig_tier2'), $printHtml);
    }

    public function test_hod_without_direct_manager_routes_directly_to_pending_hr_and_prints_two_signatures(): void
    {
        Carbon::setTestNow(Carbon::create(2026, 12, 1, 9, 0, 0, 'Asia/Jakarta'));
        app()->setLocale('id');

        $accrual = $this->ledgerService->recordAccrual($this->gmEmpA, 'AL', 12, ['accrual_year' => 2026]);
        $alType = LeaveType::findByCode('AL', $this->companyA->id);

        // GM (HOD with manager_id = null) submits leave -> directly pending_hr
        $gmRequest = $this->leaveRequestService->submitRequest($this->gmEmpA->fresh(), [
            'leave_type_id' => $alType->id,
            'start_date' => '2026-12-15',
            'end_date' => '2026-12-16',
            'reason' => 'Cuti tahunan GM puncak hierarki.',
        ], null, $this->gmUserA);

        $this->assertSame(LeaveRequest::STATUS_PENDING_HR, $gmRequest->status);

        // GM cannot self-approve Tier 2
        $this->actingAs($this->gmUserA)
            ->postJson(route('leave.approveTier2', $gmRequest))
            ->assertForbidden();

        // HRD approves Tier 2 -> approved + FIFO debit
        $this->actingAs($this->hrUserA)
            ->postJson(route('leave.approveTier2', $gmRequest), ['notes' => 'Disahkan langsung oleh HRD.'])
            ->assertOk()
            ->assertJsonPath('data.status', LeaveRequest::STATUS_APPROVED);

        $this->assertSame(10, (int) $accrual->fresh()->remaining_amount);

        // Print receipt hides the unused Tier 1 block (no "Menunggu Persetujuan" placeholder)
        $printHtml = $this->actingAs($this->gmUserA)
            ->get(route('leave.print', $gmRequest))
            ->assertOk()
            ->getContent();

        $this->assertStringContainsString('Bima General Manager', $printHtml);
        $this->assertStringContainsString('Dewi HRD', $printHtml);
        $this->assertStringContainsString('signature-grid--two', $printHtml);
        $this->assertStringNotContainsString(__('leave.print_sig_pending'), $printHtml);
    }

    public function test_legacy_in_flight_hod_request_completes_without_deadlock_or_validation_error(): void
    {
        Carbon::setTestNow(Carbon::create(2026, 12, 1, 9, 0, 0, 'Asia/Jakarta'));

        $accrual = $this->ledgerService->recordAccrual($this->foHodEmpA, 'AL', 12, ['accrual_year' => 2026]);
        $alType = LeaveType::findByCode('AL', $this->companyA->id);

        // Simulate legacy v1.3.1 in-flight HOD request that already passed HR Tier 1 and sits in pending_manager
        $legacyReqA = LeaveRequest::withoutGlobalScopes()->create([
            'company_id' => $this->companyA->id,
            'employee_id' => $this->foHodEmpA->id,
            'leave_type_id' => $alType->id,
            'start_date' => '2026-12-18',
            'end_date' => '2026-12-19',
            'total_days' => 2,
            'reason' => 'In-flight legacy HOD request A',
            'status' => LeaveRequest::STATUS_PENDING_MANAGER,
            'hr_approved_by' => $this->hrUserA->id,
            'hr_approved_at' => Carbon::now('Asia/Jakarta')->subDay(),
        ]);

        // Legacy in-flight request can be finalized cleanly via approveTier1 by GM (standard button)
        $this->actingAs($this->gmUserA)
            ->postJson(route('leave.approveTier1', $legacyReqA), ['notes' => 'Finalisasi atasan langsung.'])
            ->assertOk()
            ->assertJsonPath('data.status', LeaveRequest::STATUS_APPROVED);

        $legacyReqA->refresh();
        $this->assertSame(LeaveRequest::STATUS_APPROVED, $legacyReqA->status);
        $this->assertSame($this->gmUserA->id, $legacyReqA->manager_approved_by);
        $this->assertSame($this->hrUserA->id, $legacyReqA->hr_approved_by);
        $this->assertNotNull($legacyReqA->ledger_entry_id);
        $this->assertSame(10, (int) $accrual->fresh()->remaining_amount);

        // And legacy in-flight request also finalizes cleanly if hit via approveTier2
        $legacyReqB = LeaveRequest::withoutGlobalScopes()->create([
            'company_id' => $this->companyA->id,
            'employee_id' => $this->foHodEmpA->id,
            'leave_type_id' => $alType->id,
            'start_date' => '2026-12-22',
            'end_date' => '2026-12-22',
            'total_days' => 1,
            'reason' => 'In-flight legacy HOD request B',
            'status' => LeaveRequest::STATUS_PENDING_MANAGER,
            'hr_approved_by' => $this->hrUserA->id,
            'hr_approved_at' => Carbon::now('Asia/Jakarta')->subDay(),
        ]);

        $this->actingAs($this->gmUserA)
            ->postJson(route('leave.approveTier2', $legacyReqB), ['notes' => 'Finalisasi via endpoint tier2.'])
            ->assertOk()
            ->assertJsonPath('data.status', LeaveRequest::STATUS_APPROVED);

        $this->assertSame(9, (int) $accrual->fresh()->remaining_amount);
    }

    public function test_manager_role_can_access_and_process_direct_subordinates_across_departments_with_guards(): void
    {
        Carbon::setTestNow(Carbon::create(2026, 12, 1, 9, 0, 0, 'Asia/Jakarta'));

        // 1. Sidebar & mobile drawer navigation expose both Verifikasi Presensi and Cuti to manager
        $dashboardHtml = $this->actingAs($this->gmUserA)
            ->get(route('dashboard'))
            ->assertOk()
            ->getContent();

        $this->assertStringContainsString(route('attendance.verifications.index'), $dashboardHtml);
        $this->assertStringContainsString(route('leave.index'), $dashboardHtml);

        // 2. Attendance Verification scope: GM (EXEC) sees & approves cross-dept direct subordinates (FO HOD + HK Supervisor)
        Storage::disk('local')->put("attendance_proofs/{$this->companyA->id}/2026-12/hod.webp", 'img');
        $hodAttendance = Attendance::withoutGlobalScopes()->create([
            'company_id' => $this->companyA->id,
            'employee_id' => $this->foHodEmpA->id,
            'clock_in_at' => Carbon::create(2026, 12, 1, 8, 5, 0, 'Asia/Jakarta'),
            'clock_in_latitude' => -7.7955800,
            'clock_in_longitude' => 110.3694900,
            'clock_in_distance_meters' => 3000,
            'status' => 'pending_verification',
            'late_minutes' => 0,
            'is_outside_geofence' => true,
            'outside_category' => 'client_visit',
            'outside_location_name' => 'Bandara YIA Terminal',
            'proof_photo_path' => "attendance_proofs/{$this->companyA->id}/2026-12/hod.webp",
            'notes' => 'Koordinasi VIP Bandara.',
        ]);

        $spvAttendance = Attendance::withoutGlobalScopes()->create([
            'company_id' => $this->companyA->id,
            'employee_id' => $this->hkSupervisorEmpA->id,
            'clock_in_at' => Carbon::create(2026, 12, 1, 8, 10, 0, 'Asia/Jakarta'),
            'clock_in_latitude' => -7.7955800,
            'clock_in_longitude' => 110.3694900,
            'clock_in_distance_meters' => 2500,
            'status' => 'pending_verification',
            'late_minutes' => 0,
            'is_outside_geofence' => true,
            'outside_category' => 'procurement',
            'outside_location_name' => 'Vendor Linen Jogja',
            'proof_photo_path' => "attendance_proofs/{$this->companyA->id}/2026-12/hod.webp",
            'notes' => 'Inspeksi linen.',
        ]);

        $unrelatedAttendance = Attendance::withoutGlobalScopes()->create([
            'company_id' => $this->companyA->id,
            'employee_id' => $this->hkUnrelatedStaffEmpA->id,
            'clock_in_at' => Carbon::create(2026, 12, 1, 8, 15, 0, 'Asia/Jakarta'),
            'clock_in_latitude' => -7.7955800,
            'clock_in_longitude' => 110.3694900,
            'clock_in_distance_meters' => 1500,
            'status' => 'pending_verification',
            'late_minutes' => 0,
            'is_outside_geofence' => true,
            'outside_category' => 'other',
            'outside_location_name' => 'Lokasi Lain HK',
            'proof_photo_path' => "attendance_proofs/{$this->companyA->id}/2026-12/hod.webp",
            'notes' => 'Bukan bawahan GM.',
        ]);

        $gmSelfAttendance = Attendance::withoutGlobalScopes()->create([
            'company_id' => $this->companyA->id,
            'employee_id' => $this->gmEmpA->id,
            'clock_in_at' => Carbon::create(2026, 12, 1, 8, 20, 0, 'Asia/Jakarta'),
            'clock_in_latitude' => -7.7955800,
            'clock_in_longitude' => 110.3694900,
            'clock_in_distance_meters' => 1200,
            'status' => 'pending_verification',
            'late_minutes' => 0,
            'is_outside_geofence' => true,
            'outside_category' => 'event',
            'outside_location_name' => 'Lokasi GM Pribadi',
            'proof_photo_path' => "attendance_proofs/{$this->companyA->id}/2026-12/hod.webp",
            'notes' => 'Rapat GM.',
        ]);

        $tenantBAttendance = Attendance::withoutGlobalScopes()->create([
            'company_id' => $this->companyB->id,
            'employee_id' => $this->tenantBSubEmp->id,
            'clock_in_at' => Carbon::create(2026, 12, 1, 8, 25, 0, 'Asia/Jakarta'),
            'clock_in_latitude' => -7.2574720,
            'clock_in_longitude' => 112.7520880,
            'clock_in_distance_meters' => 900,
            'status' => 'pending_verification',
            'late_minutes' => 0,
            'is_outside_geofence' => true,
            'outside_category' => 'other',
            'outside_location_name' => 'Surabaya Tenant B',
            'proof_photo_path' => "attendance_proofs/{$this->companyA->id}/2026-12/hod.webp",
            'notes' => 'Lintas tenant.',
        ]);

        $verifResponse = $this->actingAs($this->gmUserA)
            ->get(route('attendance.verifications.index'))
            ->assertOk();

        $verifResponse->assertSee('Bandara YIA Terminal')
            ->assertSee('Vendor Linen Jogja')
            ->assertDontSee('Lokasi Lain HK')
            ->assertDontSee('Lokasi GM Pribadi')
            ->assertDontSee('Surabaya Tenant B');

        // GM can stream proof photo & approve/reject direct subordinates across departments
        $this->actingAs($this->gmUserA)
            ->get(route('attendance.proof', $hodAttendance))
            ->assertOk();

        $this->actingAs($this->gmUserA)
            ->postJson(route('attendance.verifications.approve', $hodAttendance))
            ->assertOk()
            ->assertJsonPath('data.status', 'on_time');

        $this->actingAs($this->gmUserA)
            ->postJson(route('attendance.verifications.reject', $spvAttendance), [
                'rejection_reason' => 'Koordinat tidak sesuai lokasi vendor.',
            ])
            ->assertOk()
            ->assertJsonPath('data.status', 'rejected');

        // GM blocked from self-approval, unrelated staff, and cross-tenant attendance
        $this->actingAs($this->gmUserA)
            ->postJson(route('attendance.verifications.approve', $gmSelfAttendance))
            ->assertForbidden();
        $this->actingAs($this->gmUserA)
            ->postJson(route('attendance.verifications.approve', $unrelatedAttendance))
            ->assertForbidden();
        $this->actingAs($this->gmUserA)
            ->postJson(route('attendance.verifications.approve', $tenantBAttendance))
            ->assertForbidden();

        // 3. Leave scope: GM sees & processes Tier 1 leave for cross-dept direct subordinates (HK Supervisor)
        $this->ledgerService->recordAccrual($this->hkSupervisorEmpA, 'AL', 12, ['accrual_year' => 2026]);
        $this->ledgerService->recordAccrual($this->hkUnrelatedStaffEmpA, 'AL', 12, ['accrual_year' => 2026]);
        $this->ledgerService->recordAccrual($this->tenantBSubEmp, 'AL', 12, ['accrual_year' => 2026]);
        $alTypeA = LeaveType::findByCode('AL', $this->companyA->id);
        $alTypeB = LeaveType::findByCode('AL', $this->companyB->id);

        $spvLeave = $this->leaveRequestService->submitRequest($this->hkSupervisorEmpA, [
            'leave_type_id' => $alTypeA->id,
            'start_date' => '2026-12-20',
            'end_date' => '2026-12-20',
            'reason' => 'Cuti HK Supervisor bawahan GM.',
        ], null, $this->hkSupervisorUserA);

        $unrelatedLeave = $this->leaveRequestService->submitRequest($this->hkUnrelatedStaffEmpA, [
            'leave_type_id' => $alTypeA->id,
            'start_date' => '2026-12-21',
            'end_date' => '2026-12-21',
            'reason' => 'Cuti staf HK bukan bawahan GM.',
        ], null, $this->hkUnrelatedStaffUserA);

        $tenantBLeave = $this->leaveRequestService->submitRequest($this->tenantBSubEmp, [
            'leave_type_id' => $alTypeB->id,
            'start_date' => '2026-12-22',
            'end_date' => '2026-12-22',
            'reason' => 'Cuti staf lintas tenant B.',
        ], null, $this->tenantBSubUser);

        $leavePage = $this->actingAs($this->gmUserA)
            ->get(route('leave.index'))
            ->assertOk();

        $leavePage->assertSee('Cuti HK Supervisor bawahan GM.')
            ->assertDontSee('Cuti staf HK bukan bawahan GM.')
            ->assertDontSee('Cuti staf lintas tenant B.');

        $this->actingAs($this->gmUserA)
            ->postJson(route('leave.approveTier1', $spvLeave))
            ->assertOk()
            ->assertJsonPath('data.status', LeaveRequest::STATUS_PENDING_HR);

        $this->actingAs($this->gmUserA)
            ->postJson(route('leave.approveTier1', $unrelatedLeave))
            ->assertForbidden();

        $this->actingAs($this->gmUserA)
            ->postJson(route('leave.approveTier1', $tenantBLeave))
            ->assertForbidden();
    }

    public function test_case_insensitive_username_login_uniqueness_and_login_password_toggle(): void
    {
        $user = User::factory()->create([
            'company_id' => $this->companyA->id,
            'name' => 'Bara Administrator',
            'username' => 'BaraAdmin',
            'email' => 'bara.admin@novotelyia.com',
            'password' => Hash::make('SecretPass123!'),
            'role' => 'admin_hr',
            'is_active' => true,
        ]);

        // 1. Login succeeds with exact, lowercase, uppercase, and whitespace-padded username
        foreach (['BaraAdmin', 'baraadmin', 'BARAADMIN', '  bArAaDmIn  '] as $attempt) {
            $this->post('/login', [
                'login' => $attempt,
                'password' => 'SecretPass123!',
            ])->assertRedirect(route('dashboard', absolute: false));

            $this->assertAuthenticatedAs($user);
            $this->post('/logout');
            $this->assertGuest();
        }

        // Email login remains unaffected and case-insensitive
        $this->post('/login', [
            'login' => '  Bara.Admin@NovotelYIA.com ',
            'password' => 'SecretPass123!',
        ])->assertRedirect(route('dashboard', absolute: false));
        $this->assertAuthenticatedAs($user);
        $this->post('/logout');

        // 2. Staff creation rejects duplicate username differing only by casing
        $this->actingAs($this->hrUserA)
            ->post(route('staff.store'), [
                'name' => 'Bara Clone',
                'username' => 'baraadmin',
                'email' => 'bara.clone@novotelyia.com',
                'department_id' => $this->foDeptA->id,
                'position' => 'Staff',
                'join_date' => '2026-01-10',
                'role' => 'user',
            ])
            ->assertSessionHasErrors('username');

        // 3. Staff update rejects another user's username with different casing, while allowing self casing update
        $this->actingAs($this->hrUserA)
            ->put(route('staff.update', $this->foHodEmpA), [
                'name' => 'Hendra FO HOD',
                'username' => 'BARAADMIN',
                'email' => $this->foHodUserA->email,
                'department_id' => $this->foDeptA->id,
                'position' => 'Front Office Manager',
                'role' => 'manager',
            ])
            ->assertSessionHasErrors('username');

        $this->actingAs($this->hrUserA)
            ->put(route('staff.update', $this->foHodEmpA), [
                'name' => 'Hendra FO HOD',
                'username' => 'Hendra_Hod',
                'email' => $this->foHodUserA->email,
                'department_id' => $this->foDeptA->id,
                'position' => 'Front Office Manager',
                'role' => 'manager',
            ])
            ->assertSessionHasNoErrors()
            ->assertRedirect(route('staff.index'));

        $this->assertSame('Hendra_Hod', $this->foHodUserA->fresh()->username);

        // 4. Database-level functional unique index enforces case-insensitive uniqueness
        $this->expectException(QueryException::class);
        User::factory()->create([
            'company_id' => $this->companyA->id,
            'username' => 'baraadmin',
            'email' => 'bara.db@novotelyia.com',
        ]);
    }

    public function test_login_page_renders_accessible_alpine_password_visibility_toggle_in_id_and_en(): void
    {
        foreach (['id', 'en'] as $locale) {
            app()->setLocale($locale);

            $html = $this->get(route('login'))
                ->assertOk()
                ->getContent();

            $this->assertStringContainsString('x-data="{ showPassword: false }"', $html);
            $this->assertStringContainsString("x-bind:type=\"showPassword ? 'text' : 'password'\"", $html);
            $this->assertStringContainsString('type="button"', $html);
            $this->assertStringContainsString('@click="showPassword = !showPassword"', $html);
            $this->assertStringContainsString('aria-controls="password"', $html);
            $this->assertStringContainsString(__('common.login_show_password'), $html);
            $this->assertStringContainsString(__('common.login_hide_password'), $html);
            // Heroicons eye & eye-slash paths
            $this->assertStringContainsString('M2.036 12.322', $html);
            $this->assertStringContainsString('M3.98 8.223', $html);
        }
    }
}
