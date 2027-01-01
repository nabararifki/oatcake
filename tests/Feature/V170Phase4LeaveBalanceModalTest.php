<?php

namespace Tests\Feature;

use App\Models\Attendance;
use App\Models\Company;
use App\Models\Department;
use App\Models\Employee;
use App\Models\LeaveLedgerEntry;
use App\Models\LeaveRequest;
use App\Models\LeaveType;
use App\Models\PublicHoliday;
use App\Models\User;
use App\Services\DpCommitService;
use App\Services\LeaveLedgerService;
use Carbon\Carbon;
use Database\Seeders\LeaveTypeSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

class V170Phase4LeaveBalanceModalTest extends TestCase
{
    use RefreshDatabase;

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    /**
     * @return array{
     *     companyA: Company,
     *     companyB: Company,
     *     superAdmin: User,
     *     staffUserA: User,
     *     staffEmpA: Employee,
     *     otherUserA: User,
     *     otherEmpA: Employee,
     *     deptA: Department
     * }
     */
    protected function createFixture(): array
    {
        $this->seed(LeaveTypeSeeder::class);

        $companyA = Company::create([
            'code' => 'OAT-V170-P4A',
            'name' => 'Oatcake Alpha Resort',
            'latitude' => -7.9048250,
            'longitude' => 110.0572110,
            'geofence_radius' => 100,
            'geofence_radius_meters' => 100,
            'timezone' => 'Asia/Jakarta',
            'is_active' => true,
        ]);

        $companyB = Company::create([
            'code' => 'OAT-V170-P4B',
            'name' => 'Oatcake Beta Resort',
            'latitude' => -7.9048250,
            'longitude' => 110.0572110,
            'geofence_radius' => 100,
            'geofence_radius_meters' => 100,
            'timezone' => 'Asia/Jakarta',
            'is_active' => true,
        ]);

        $deptA = Department::withoutGlobalScopes()->create([
            'company_id' => $companyA->id,
            'code' => 'FO',
            'name' => 'Front Office',
            'is_operational' => true,
            'min_staff_per_shift' => 1,
            'is_executive_oversight' => false,
        ]);

        $superAdmin = User::create([
            'company_id' => null,
            'name' => 'Root Admin P4',
            'username' => 'root_v170_p4',
            'email' => 'root.p4@oatcake.test',
            'password' => Hash::make('Password123!'),
            'role' => 'super_admin',
            'is_active' => true,
            'locale' => 'id',
        ]);

        $staffUserA = User::create([
            'company_id' => $companyA->id,
            'name' => 'Rina Saldo',
            'username' => 'rina_v170_p4',
            'email' => 'rina.p4@oatcake.test',
            'password' => Hash::make('Password123!'),
            'role' => 'user',
            'is_active' => true,
            'locale' => 'id',
        ]);

        $staffEmpA = Employee::withoutGlobalScopes()->create([
            'company_id' => $companyA->id,
            'user_id' => $staffUserA->id,
            'department_id' => $deptA->id,
            'position' => 'Guest Service Agent',
            'join_date' => '2025-01-10',
            'status' => 'active',
        ]);

        $otherUserA = User::create([
            'company_id' => $companyA->id,
            'name' => 'Budi Rekan',
            'username' => 'budi_v170_p4',
            'email' => 'budi.p4@oatcake.test',
            'password' => Hash::make('Password123!'),
            'role' => 'user',
            'is_active' => true,
            'locale' => 'id',
        ]);

        $otherEmpA = Employee::withoutGlobalScopes()->create([
            'company_id' => $companyA->id,
            'user_id' => $otherUserA->id,
            'department_id' => $deptA->id,
            'position' => 'Bellboy',
            'join_date' => '2025-02-01',
            'status' => 'active',
        ]);

        return compact(
            'companyA',
            'companyB',
            'superAdmin',
            'staffUserA',
            'staffEmpA',
            'otherUserA',
            'otherEmpA',
            'deptA'
        );
    }

    /**
     * 1. Akurasi FEFO: pemotongan parsial, lot kadaluarsa dikecualikan, urutan expires_at ASC lalu null,
     *    indikator is_expiring_soon (<= 30 hari), dan total lot identik dengan getBalance().
     */
    public function test_fefo_breakdown_handles_partial_consumption_expired_exclusion_and_non_expiring_ordering(): void
    {
        Carbon::setTestNow(Carbon::create(2027, 1, 1, 9, 0, 0, 'Asia/Jakarta'));
        $fixture = $this->createFixture();
        $ledgerService = app(LeaveLedgerService::class);
        $dpType = LeaveType::findByCode('DP', $fixture['companyA']->id);

        // Expired lot (-5 days) -> must NEVER appear
        $ledgerService->recordCredit($fixture['staffEmpA'], $dpType, 2, [
            'expires_at' => '2026-12-27',
            'notes' => 'Expired DP Lot',
        ]);

        // Non-expiring lot (null) -> must appear LAST
        $ledgerService->recordCredit($fixture['staffEmpA'], $dpType, 1, [
            'expires_at' => null,
            'notes' => 'Permanent Compensation Lot',
        ]);

        // Lot expiring in 60 days
        $ledgerService->recordCredit($fixture['staffEmpA'], $dpType, 4, [
            'expires_at' => '2027-03-02',
            'notes' => 'Later Expiry Lot',
        ]);

        // Lot expiring in 15 days (soon <= 30 days) -> must be depleted FIRST
        $ledgerService->recordCredit($fixture['staffEmpA'], $dpType, 3, [
            'expires_at' => '2027-01-16',
            'notes' => 'Soon Expiry Lot',
        ]);

        // Debit 1 day -> depletes +15d lot partially (3 -> 2)
        $ledgerService->recordDebit($fixture['staffEmpA'], $dpType, 1, [
            'notes' => 'Leave usage 1 day',
        ]);

        $response = $this->actingAs($fixture['staffUserA'])
            ->getJson(route('leaves.balance-breakdown', $dpType))
            ->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('has_employee', true)
            ->assertJsonPath('active_balance', 7)
            ->assertJsonPath('deficit_amount', 0);

        $lots = $response->json('lots');
        $this->assertCount(3, $lots);

        // Order: +15d (partially used, expiring soon), +60d, null expiry
        $this->assertSame('Soon Expiry Lot', $lots[0]['description']);
        $this->assertSame(2, $lots[0]['remaining_amount']);
        $this->assertSame(3, $lots[0]['original_amount']);
        $this->assertTrue($lots[0]['is_partially_used']);
        $this->assertSame(15, $lots[0]['days_until_expiry']);
        $this->assertTrue($lots[0]['is_expiring_soon']);

        $this->assertSame('Later Expiry Lot', $lots[1]['description']);
        $this->assertSame(4, $lots[1]['remaining_amount']);
        $this->assertFalse($lots[1]['is_partially_used']);
        $this->assertSame(60, $lots[1]['days_until_expiry']);
        $this->assertFalse($lots[1]['is_expiring_soon']);

        $this->assertSame('Permanent Compensation Lot', $lots[2]['description']);
        $this->assertSame(1, $lots[2]['remaining_amount']);
        $this->assertNull($lots[2]['expires_at']);
        $this->assertFalse($lots[2]['is_expiring_soon']);

        // Strict parity with LeaveLedgerService::getBalance()
        $sumLots = array_sum(array_column($lots, 'remaining_amount'));
        $this->assertSame($ledgerService->getBalance($fixture['staffEmpA'], $dpType), $sumLots);

        // Debit 3 more days -> fully depletes remaining 2d of +15d lot AND consumes 1d of +60d lot
        $ledgerService->recordDebit($fixture['staffEmpA'], $dpType, 3, [
            'notes' => 'Leave usage 3 days',
        ]);

        $respAfter = $this->actingAs($fixture['staffUserA'])
            ->getJson(route('leaves.balance-breakdown', $dpType))
            ->assertOk()
            ->assertJsonPath('active_balance', 4);

        $lotsAfter = $respAfter->json('lots');
        $this->assertCount(2, $lotsAfter);
        $this->assertSame('Later Expiry Lot', $lotsAfter[0]['description']);
        $this->assertSame(3, $lotsAfter[0]['remaining_amount']);
        $this->assertSame(4, $lotsAfter[0]['original_amount']);
        $this->assertTrue($lotsAfter[0]['is_partially_used']);
        $this->assertSame('Permanent Compensation Lot', $lotsAfter[1]['description']);
        $this->assertSame(
            $ledgerService->getBalance($fixture['staffEmpA'], $dpType),
            array_sum(array_column($lotsAfter, 'remaining_amount'))
        );
    }

    /**
     * 2. Integrasi keterangan Fase 3: lot hasil Auto DP tampil sebagai 'Auto DP - Christmas'.
     */
    public function test_auto_dp_christmas_note_appears_in_breakdown_modal_payload(): void
    {
        Carbon::setTestNow(Carbon::create(2027, 12, 26, 9, 0, 0, 'Asia/Jakarta'));
        $fixture = $this->createFixture();
        $dpType = LeaveType::findByCode('DP', $fixture['companyA']->id);

        PublicHoliday::withoutGlobalScopes()->create([
            'company_id' => $fixture['companyA']->id,
            'holiday_date' => '2027-12-25',
            'name' => 'Christmas',
            'is_national' => true,
            'is_recurring' => false,
        ]);

        $attendance = Attendance::withoutGlobalScopes()->create([
            'company_id' => $fixture['companyA']->id,
            'employee_id' => $fixture['staffEmpA']->id,
            'clock_in_at' => Carbon::create(2027, 12, 25, 7, 0, 0, 'Asia/Jakarta'),
            'clock_out_at' => Carbon::create(2027, 12, 25, 15, 0, 0, 'Asia/Jakarta'),
            'status' => 'on_time',
            'is_provisional_dp' => true,
        ]);

        app(DpCommitService::class)->attemptCommitFromAttendance($attendance, $fixture['staffUserA']);

        $this->actingAs($fixture['staffUserA'])
            ->getJson(route('leaves.balance-breakdown', $dpType))
            ->assertOk()
            ->assertJsonPath('active_balance', 1)
            ->assertJsonPath('lots.0.description', 'Auto DP - Christmas');
    }

    /**
     * 3. Saldo pending mencakup pending_manager & pending_hr saja (approved/rejected/cancelled dikecualikan).
     */
    public function test_pending_balance_counts_only_non_final_pending_tiers_and_computes_available_balance(): void
    {
        Carbon::setTestNow(Carbon::create(2027, 1, 1, 9, 0, 0, 'Asia/Jakarta'));
        $fixture = $this->createFixture();
        $alType = LeaveType::findByCode('AL', $fixture['companyA']->id);

        app(LeaveLedgerService::class)->recordAccrual($fixture['staffEmpA'], $alType, 10, [
            'accrual_year' => 2027,
            'expires_at' => '2027-12-31',
            'notes' => 'Annual Leave 2027',
        ]);

        $statusesAndDays = [
            [LeaveRequest::STATUS_PENDING_MANAGER, 2, '2027-02-01', '2027-02-02'],
            [LeaveRequest::STATUS_PENDING_HR, 1, '2027-02-10', '2027-02-10'],
            [LeaveRequest::STATUS_APPROVED, 3, '2027-03-01', '2027-03-03'],
            [LeaveRequest::STATUS_REJECTED, 2, '2027-04-01', '2027-04-02'],
            [LeaveRequest::STATUS_CANCELLED, 4, '2027-05-01', '2027-05-04'],
        ];

        foreach ($statusesAndDays as [$status, $days, $start, $end]) {
            LeaveRequest::withoutGlobalScopes()->create([
                'company_id' => $fixture['companyA']->id,
                'employee_id' => $fixture['staffEmpA']->id,
                'leave_type_id' => $alType->id,
                'start_date' => $start,
                'end_date' => $end,
                'total_days' => $days,
                'reason' => "Test {$status}",
                'status' => $status,
            ]);
        }

        $this->actingAs($fixture['staffUserA'])
            ->getJson(route('leaves.balance-breakdown', $alType))
            ->assertOk()
            ->assertJsonPath('active_balance', 10)
            ->assertJsonPath('pending_balance', 3)
            ->assertJsonPath('pending_count', 2)
            ->assertJsonPath('available_balance', 7);
    }

    /**
     * 4. Semua kartu leave type aktif (termasuk tipe kustom) memicu modal rincian,
     *    bebas bg-white mentah & emoji mentah untuk locale id dan en.
     */
    public function test_all_active_quota_leave_type_cards_trigger_modal_in_id_and_en_without_raw_bg_white_or_emojis(): void
    {
        $fixture = $this->createFixture();

        // Add an extra active company-specific quota leave type (CL)
        LeaveType::withoutGlobalScopes()->create([
            'company_id' => $fixture['companyA']->id,
            'code' => 'CL',
            'name' => 'Compassionate Leave',
            'is_paid' => true,
            'requires_quota' => true,
            'requires_attachment' => false,
            'default_annual_quota' => 3,
            'validity_months' => 12,
            'is_active' => true,
        ]);

        $emojiRegex = '/[\x{1F300}-\x{1FAFF}\x{2600}-\x{27BF}\x{2300}-\x{23FF}\x{2B00}-\x{2BFF}]/u';

        foreach (['id' => 'Lihat rincian saldo & kadaluarsa', 'en' => 'View balance & expiry breakdown'] as $locale => $hint) {
            app()->setLocale($locale);
            $fixture['staffUserA']->update(['locale' => $locale]);

            $html = $this->actingAs($fixture['staffUserA'])
                ->get(route('leave.index'))
                ->assertOk()
                ->getContent();

            $this->assertStringContainsString('data-leave-balance-card="AL"', $html);
            $this->assertStringContainsString('data-leave-balance-card="DP"', $html);
            $this->assertStringContainsString('data-leave-balance-card="EO"', $html);
            $this->assertStringContainsString('data-leave-balance-card="CL"', $html);
            $this->assertStringContainsString('openBalanceBreakdownModal(', $html);
            $this->assertStringContainsString('leave-balance-breakdown-modal', $html);
            $this->assertStringContainsString(e($hint), $html);

            // Inspect cards grid & breakdown modal markup for zero raw bg-white and zero emojis
            $cardsStart = strpos($html, 'id="leave-balance-cards-grid"');
            $this->assertNotFalse($cardsStart);
            $cardsEnd = strpos($html, '<!-- Bilah Filter Riwayat Pengajuan Cuti -->', $cardsStart);
            $cardsHtml = $cardsEnd !== false ? substr($html, $cardsStart, $cardsEnd - $cardsStart) : '';

            $modalStart = strpos($html, 'id="leave-balance-breakdown-body"');
            $this->assertNotFalse($modalStart);
            $modalEnd = strpos($html, '<x-ui.attachment-modal', $modalStart);
            if ($modalEnd === false) {
                $modalEnd = strpos($html, '</div>', $modalStart + 100);
            }
            $modalHtml = substr($html, $modalStart, $modalEnd !== false ? $modalEnd - $modalStart : 4000);

            foreach (['cards' => $cardsHtml, 'modal' => $modalHtml] as $part => $snippet) {
                $this->assertSame(
                    0,
                    preg_match('/\bbg-white(?![\/\w-])/', $snippet),
                    "Leave {$part} ({$locale}) must not contain raw bg-white classes."
                );
                $this->assertSame(
                    0,
                    preg_match($emojiRegex, $snippet),
                    "Leave {$part} ({$locale}) must not contain raw Unicode emojis."
                );
            }
        }
    }

    /**
     * 5. Keamanan & Edge Cases: isolasi tenant (403), anti-IDOR (?employee_id diabaikan),
     *    akun tanpa profil employee (200 kosong aman), saldo nol, dan saldo defisit negatif.
     */
    public function test_security_tenant_isolation_anti_idor_no_employee_zero_and_deficit_balance(): void
    {
        Carbon::setTestNow(Carbon::create(2027, 1, 1, 9, 0, 0, 'Asia/Jakarta'));
        $fixture = $this->createFixture();
        $ledgerService = app(LeaveLedgerService::class);
        $dpType = LeaveType::findByCode('DP', $fixture['companyA']->id);

        // Cross-tenant custom leave type -> 403
        $foreignType = LeaveType::withoutGlobalScopes()->create([
            'company_id' => $fixture['companyB']->id,
            'code' => 'BTL',
            'name' => 'Beta Special Leave',
            'is_paid' => true,
            'requires_quota' => true,
            'requires_attachment' => false,
            'is_active' => true,
        ]);

        $this->actingAs($fixture['staffUserA'])
            ->getJson(route('leaves.balance-breakdown', $foreignType))
            ->assertForbidden();

        // Anti-IDOR: give other employee 5 DP, authenticated user 0 DP, pass ?employee_id=otherEmpA.id
        $ledgerService->recordCredit($fixture['otherEmpA'], $dpType, 5, [
            'expires_at' => '2027-06-01',
            'notes' => 'Other Employee Secret Lot',
        ]);

        $this->actingAs($fixture['staffUserA'])
            ->getJson(route('leaves.balance-breakdown', $dpType) . '?employee_id=' . $fixture['otherEmpA']->id)
            ->assertOk()
            ->assertJsonPath('has_employee', true)
            ->assertJsonPath('active_balance', 0)
            ->assertJsonPath('lots', []);

        // Super admin without employee profile -> HTTP 200 safe empty payload
        $this->actingAs($fixture['superAdmin'])
            ->getJson(route('leaves.balance-breakdown', $dpType))
            ->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('has_employee', false)
            ->assertJsonPath('active_balance', 0)
            ->assertJsonPath('pending_balance', 0)
            ->assertJsonPath('available_balance', 0)
            ->assertJsonPath('lots', []);

        // Negative deficit row reconciliation
        LeaveLedgerEntry::withoutGlobalScopes()->create([
            'company_id' => $fixture['companyA']->id,
            'employee_id' => $fixture['staffEmpA']->id,
            'leave_type_id' => $dpType->id,
            'transaction_type' => LeaveLedgerEntry::TYPE_ADJUSTMENT,
            'amount' => -2,
            'remaining_amount' => -2,
            'balance_after' => -2,
            'reference_type' => 'manual_adjustment',
            'notes' => 'Negative reconciliation',
        ]);

        $this->actingAs($fixture['staffUserA'])
            ->getJson(route('leaves.balance-breakdown', $dpType))
            ->assertOk()
            ->assertJsonPath('active_balance', -2)
            ->assertJsonPath('deficit_amount', 2)
            ->assertJsonPath('available_balance', -2)
            ->assertJsonPath('lots', []);
    }
}
