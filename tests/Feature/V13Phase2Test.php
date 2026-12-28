<?php

namespace Tests\Feature;

use App\Models\Company;
use App\Models\Department;
use App\Models\Employee;
use App\Models\LeaveRequest;
use App\Models\LeaveType;
use App\Models\Shift;
use App\Models\User;
use App\Models\WorkSchedule;
use App\Services\LeaveApprovalService;
use App\Services\LeaveLedgerService;
use App\Services\LeaveRequestService;
use Database\Seeders\LeaveTypeSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class V13Phase2Test extends TestCase
{
    use RefreshDatabase;

    /**
     * @return array{
     *     company: Company,
     *     otherCompany: Company,
     *     department: Department,
     *     adminUser: User,
     *     adminEmp: Employee,
     *     managerUser: User,
     *     managerEmp: Employee,
     *     staffUser: User,
     *     staffEmp: Employee,
     *     otherStaffUser: User,
     *     otherTenantUser: User,
     *     alType: LeaveType,
     *     slType: LeaveType
     * }
     */
    protected function createFixture(): array
    {
        $this->seed(LeaveTypeSeeder::class);

        $company = Company::create([
            'code' => 'OAT-V13P2',
            'name' => 'Oatcake Phase 2 Resort',
            'address' => 'Jl. Malioboro No. 88, Yogyakarta',
            'latitude' => -7.9048250,
            'longitude' => 110.0572110,
            'geofence_radius' => 150,
            'geofence_radius_meters' => 150,
            'timezone' => 'Asia/Jakarta',
            'is_active' => true,
        ]);

        $otherCompany = Company::create([
            'code' => 'OTHER-V13',
            'name' => 'Other Tenant Hotel',
            'latitude' => -6.2000000,
            'longitude' => 106.8166667,
            'geofence_radius' => 150,
            'geofence_radius_meters' => 150,
            'timezone' => 'Asia/Jakarta',
            'is_active' => true,
        ]);

        $department = Department::withoutGlobalScopes()->create([
            'company_id' => $company->id,
            'code' => 'FO',
            'name' => 'Front Office',
            'is_operational' => true,
            'min_staff_per_shift' => 1,
            'is_executive_oversight' => false,
        ]);

        $adminUser = User::create([
            'company_id' => $company->id,
            'name' => 'Sinta HR Director',
            'username' => 'sinta_hr_p2',
            'email' => 'sinta.hr@p2.test',
            'password' => Hash::make('Password123!'),
            'role' => 'admin_hr',
            'avatar_path' => 'branding/avatars/sinta/avatar.webp',
            'signature_path' => null,
            'is_active' => true,
        ]);

        $adminEmp = Employee::withoutGlobalScopes()->create([
            'company_id' => $company->id,
            'user_id' => $adminUser->id,
            'department_id' => $department->id,
            'position' => 'HR Manager',
            'join_date' => '2022-05-10',
            'status' => 'active',
        ]);

        $managerUser = User::create([
            'company_id' => $company->id,
            'name' => 'Bagus FO Manager',
            'username' => 'bagus_mgr_p2',
            'email' => 'bagus.mgr@p2.test',
            'password' => Hash::make('Password123!'),
            'role' => 'manager',
            'signature_path' => 'branding/signatures/manager/sig_mgr.png',
            'is_active' => true,
        ]);

        $managerEmp = Employee::withoutGlobalScopes()->create([
            'company_id' => $company->id,
            'user_id' => $managerUser->id,
            'department_id' => $department->id,
            'position' => 'Front Office Manager',
            'join_date' => '2023-02-15',
            'status' => 'active',
        ]);

        $staffUser = User::create([
            'company_id' => $company->id,
            'name' => 'Citra Guest Agent',
            'username' => 'citra_staff_p2',
            'email' => 'citra.staff@p2.test',
            'password' => Hash::make('Password123!'),
            'role' => 'user',
            'signature_path' => 'branding/signatures/staff/sig_staff.png',
            'is_active' => true,
        ]);

        $staffEmp = Employee::withoutGlobalScopes()->create([
            'company_id' => $company->id,
            'user_id' => $staffUser->id,
            'department_id' => $department->id,
            'manager_id' => $managerEmp->id,
            'position' => 'Guest Relations Officer',
            'join_date' => '2024-04-01',
            'status' => 'active',
        ]);

        $otherStaffUser = User::create([
            'company_id' => $company->id,
            'name' => 'Dodi Peer Staff',
            'username' => 'dodi_peer_p2',
            'email' => 'dodi.peer@p2.test',
            'password' => Hash::make('Password123!'),
            'role' => 'user',
            'is_active' => true,
        ]);

        Employee::withoutGlobalScopes()->create([
            'company_id' => $company->id,
            'user_id' => $otherStaffUser->id,
            'department_id' => $department->id,
            'position' => 'Bellman',
            'join_date' => '2024-06-01',
            'status' => 'active',
        ]);

        $otherTenantUser = User::create([
            'company_id' => $otherCompany->id,
            'name' => 'Cross Tenant Admin',
            'username' => 'cross_admin_p2',
            'email' => 'cross.admin@other.test',
            'password' => Hash::make('Password123!'),
            'role' => 'admin_hr',
            'is_active' => true,
        ]);

        $alType = LeaveType::findByCode('AL', $company->id);
        $slType = LeaveType::findByCode('SL', $company->id);

        app(LeaveLedgerService::class)->recordAccrual($staffEmp, $alType, 12, [
            'accrual_year' => 2026,
            'notes' => '2026 Annual Accrual',
            'created_by' => $adminUser->id,
        ]);

        return compact(
            'company',
            'otherCompany',
            'department',
            'adminUser',
            'adminEmp',
            'managerUser',
            'managerEmp',
            'staffUser',
            'staffEmp',
            'otherStaffUser',
            'otherTenantUser',
            'alType',
            'slType'
        );
    }

    public function test_module_1_leave_attachment_uses_alpine_preview_modal_and_supports_inline_or_download(): void
    {
        Storage::fake('local');
        app()->setLocale('id');
        $fixture = $this->createFixture();

        $attachmentPath = "leave_attachments/{$fixture['company']->id}/2026-12/surat_sakit.pdf";
        Storage::disk('local')->put($attachmentPath, "%PDF-1.4\n%OATCAKE-TEST\n");

        $leaveRequest = LeaveRequest::withoutGlobalScopes()->create([
            'company_id' => $fixture['company']->id,
            'employee_id' => $fixture['staffEmp']->id,
            'leave_type_id' => $fixture['slType']->id,
            'start_date' => '2026-12-20',
            'end_date' => '2026-12-21',
            'total_days' => 2,
            'reason' => 'Demam tinggi dan perlu istirahat medis',
            'attachment_path' => $attachmentPath,
            'status' => LeaveRequest::STATUS_PENDING_MANAGER,
        ]);

        $leaveHtml = $this->actingAs($fixture['staffUser'])
            ->get(route('leave.index'))
            ->assertOk()
            ->getContent();

        $this->assertStringContainsString('Lihat Lampiran', $leaveHtml);
        $this->assertStringNotContainsString('Lihat Bukti', $leaveHtml);
        $this->assertStringContainsString('open-attachment-modal', $leaveHtml);
        $this->assertStringContainsString('Unduh Lampiran', $leaveHtml);
        $this->assertStringContainsString("['png', 'jpg', 'jpeg', 'webp'].includes(this.extension)", $leaveHtml);
        $this->assertStringContainsString("this.extension === 'pdf'", $leaveHtml);
        $this->assertStringContainsString('class="w-full h-[70vh]', $leaveHtml);
        $this->assertStringContainsString('class="max-w-full h-auto', $leaveHtml);
        $this->assertStringNotContainsString('href="'.route('leave.attachment', $leaveRequest).'"', $leaveHtml);

        // Inline stream vs explicit ?download=1
        $inlineResponse = $this->actingAs($fixture['staffUser'])
            ->get(route('leave.attachment', $leaveRequest))
            ->assertOk();
        $this->assertStringContainsString('inline', (string) $inlineResponse->headers->get('Content-Disposition'));

        $downloadResponse = $this->actingAs($fixture['staffUser'])
            ->get(route('leave.attachment', ['leaveRequest' => $leaveRequest, 'download' => 1]))
            ->assertOk();
        $this->assertStringContainsString('attachment', (string) $downloadResponse->headers->get('Content-Disposition'));
        $this->assertStringContainsString('surat_sakit.pdf', (string) $downloadResponse->headers->get('Content-Disposition'));
    }

    public function test_module_2_printable_leave_receipt_renders_a4_document_with_e_signatures_and_rbac(): void
    {
        app()->setLocale('id');
        $fixture = $this->createFixture();

        $leaveRequestService = app(LeaveRequestService::class);
        $leaveApprovalService = app(LeaveApprovalService::class);

        $leaveRequest = $leaveRequestService->submitRequest($fixture['staffEmp'], [
            'leave_type_id' => $fixture['alType']->id,
            'start_date' => '2026-12-22',
            'end_date' => '2026-12-23',
            'reason' => 'Acara keluarga di luar kota',
        ]);

        $leaveRequest = $leaveApprovalService->approveTier1($leaveRequest, $fixture['managerUser'], 'Disetujui operasional FO');
        $leaveRequest = $leaveApprovalService->approveTier2($leaveRequest, $fixture['adminUser'], 'Disetujui HR final');

        // /leave table action column includes "Cetak Bukti" modal trigger without target="_blank"
        $leaveHtml = $this->actingAs($fixture['staffUser'])
            ->get(route('leave.index'))
            ->assertOk()
            ->getContent();
        $this->assertStringContainsString('Cetak Bukti', $leaveHtml);
        $this->assertStringContainsString('open-receipt-modal', $leaveHtml);
        $this->assertStringContainsString('receipt-iframe', $leaveHtml);
        $this->assertStringContainsString('bg-white', $leaveHtml);
        $this->assertStringContainsString('printReceipt()', $leaveHtml);
        $this->assertStringContainsString(route('leave.print', $leaveRequest), $leaveHtml);
        $this->assertStringNotContainsString('href="'.route('leave.print', $leaveRequest).'"', $leaveHtml);

        // Standalone print view works by numeric ID and UUID
        foreach ([$leaveRequest->id, $leaveRequest->uuid] as $identifier) {
            $printHtml = $this->actingAs($fixture['staffUser'])
                ->get(url("/leave/{$identifier}/print"))
                ->assertOk()
                ->getContent();

            // Pure standalone HTML (no app sidebar/topbar), print CSS & manual window.print() (no auto-print onload flash)
            $this->assertStringNotContainsString('Sidebar Navigation', $printHtml);
            $this->assertStringNotContainsString('window.onload', $printHtml);
            $this->assertStringContainsString('@media print', $printHtml);
            $this->assertStringContainsString('.no-print', $printHtml);
            $this->assertStringContainsString('window.print()', $printHtml);

            // Applicant & Quota info
            $this->assertStringContainsString('Citra Guest Agent', $printHtml);
            $this->assertStringContainsString('Guest Relations Officer', $printHtml);
            $this->assertStringContainsString('Front Office', $printHtml);
            $this->assertStringContainsString('01/04/2024', $printHtml);
            $this->assertStringContainsString('22/12/2026', $printHtml);
            $this->assertStringContainsString('23/12/2026', $printHtml);
            $this->assertStringContainsString('Acara keluarga di luar kota', $printHtml);
            $this->assertStringContainsString('12 Hari', $printHtml);
            $this->assertStringContainsString('2 Hari', $printHtml);
            $this->assertStringContainsString('10 Hari', $printHtml);

            // 3 Signature parties: Applicant & Manager PNG rendered, HR blank (and HR avatar NEVER used)
            $this->assertStringContainsString('branding/signatures/staff/sig_staff.png', $printHtml);
            $this->assertStringContainsString('branding/signatures/manager/sig_mgr.png', $printHtml);
            $this->assertStringContainsString('Bagus FO Manager', $printHtml);
            $this->assertStringContainsString('Sinta HR Director', $printHtml);
            $this->assertStringContainsString('HR Manager', $printHtml);
            $this->assertStringNotContainsString('branding/avatars/sinta/avatar.webp', $printHtml);
        }

        // Unrelated peer employee & cross-tenant user receive 403
        $this->actingAs($fixture['otherStaffUser'])
            ->get(url("/leave/{$leaveRequest->id}/print"))
            ->assertForbidden();

        $this->actingAs($fixture['otherTenantUser'])
            ->get(url("/leave/{$leaveRequest->id}/print"))
            ->assertForbidden();
    }

    public function test_module_3_leave_approval_uses_builtin_off_without_creating_master_shift_rows(): void
    {
        $fixture = $this->createFixture();
        $leaveRequestService = app(LeaveRequestService::class);
        $leaveApprovalService = app(LeaveApprovalService::class);

        // Case A: Company has a non-OFF shift named "Back Office" AND a "LIBUR" shift -> still uses built-in OFF (shift_id = null)
        Shift::withoutGlobalScopes()->create([
            'company_id' => $fixture['company']->id,
            'code' => 'BO',
            'name' => 'Back Office',
            'start_time' => '09:00:00',
            'end_time' => '17:00:00',
            'is_active' => true,
        ]);

        $liburShift = Shift::withoutGlobalScopes()->create([
            'company_id' => $fixture['company']->id,
            'code' => 'LIBUR',
            'name' => 'Libur',
            'start_time' => '00:00:00',
            'end_time' => '00:00:00',
            'is_active' => true,
        ]);

        $shiftCountBeforeA = Shift::withoutGlobalScopes()->where('company_id', $fixture['company']->id)->count();

        $reqA = $leaveRequestService->submitRequest($fixture['staffEmp'], [
            'leave_type_id' => $fixture['alType']->id,
            'start_date' => '2026-12-24',
            'end_date' => '2026-12-24',
            'reason' => 'Cuti Natal',
        ]);
        $reqA = $leaveApprovalService->approveTier1($reqA, $fixture['managerUser']);
        $leaveApprovalService->approveTier2($reqA, $fixture['adminUser']);

        // Built-in OFF (shift_id = null) used; no extra OFF shift created in master shifts table
        $this->assertSame($shiftCountBeforeA, Shift::withoutGlobalScopes()->where('company_id', $fixture['company']->id)->count());
        $this->assertSame(0, Shift::withoutGlobalScopes()->where('company_id', $fixture['company']->id)->where('code', 'OFF')->count());
        $wsA = WorkSchedule::withoutGlobalScopes()
            ->where('company_id', $fixture['company']->id)
            ->where('employee_id', $fixture['staffEmp']->id)
            ->whereDate('schedule_date', '2026-12-24')
            ->firstOrFail();
        $this->assertNull($wsA->shift_id);
        $this->assertTrue($wsA->load('shift')->isOff());
        $this->assertTrue($wsA->isLockedLeave());

        // Case B: Remove LIBUR and test a company with NO OFF/LIBUR shift -> still creates zero fallback OFF shift rows
        $liburShift->forceDelete();
        $shiftCountBeforeB = Shift::withoutGlobalScopes()->where('company_id', $fixture['company']->id)->count();

        $reqB1 = $leaveRequestService->submitRequest($fixture['staffEmp'], [
            'leave_type_id' => $fixture['alType']->id,
            'start_date' => '2026-12-26',
            'end_date' => '2026-12-26',
            'reason' => 'Cuti Akhir Tahun 1',
        ]);
        $reqB1 = $leaveApprovalService->approveTier1($reqB1, $fixture['managerUser']);
        $leaveApprovalService->approveTier2($reqB1, $fixture['adminUser']);

        $this->assertSame(0, Shift::withoutGlobalScopes()->where('company_id', $fixture['company']->id)->where('code', 'OFF')->count());
        $this->assertSame($shiftCountBeforeB, Shift::withoutGlobalScopes()->where('company_id', $fixture['company']->id)->count());

        $reqB2 = $leaveRequestService->submitRequest($fixture['staffEmp'], [
            'leave_type_id' => $fixture['alType']->id,
            'start_date' => '2026-12-28',
            'end_date' => '2026-12-28',
            'reason' => 'Cuti Akhir Tahun 2',
        ]);
        $reqB2 = $leaveApprovalService->approveTier1($reqB2, $fixture['managerUser']);
        $leaveApprovalService->approveTier2($reqB2, $fixture['adminUser']);

        $this->assertSame(0, Shift::withoutGlobalScopes()->where('company_id', $fixture['company']->id)->where('code', 'OFF')->count());
        $this->assertSame($shiftCountBeforeB, Shift::withoutGlobalScopes()->where('company_id', $fixture['company']->id)->count());
        $wsB2 = WorkSchedule::withoutGlobalScopes()
            ->where('company_id', $fixture['company']->id)
            ->where('employee_id', $fixture['staffEmp']->id)
            ->whereDate('schedule_date', '2026-12-28')
            ->firstOrFail();
        $this->assertNull($wsB2->shift_id);
        $this->assertTrue($wsB2->isOff());
        $this->assertTrue($wsB2->isLockedLeave());
    }
}
