<?php

namespace Tests\Feature;

use App\Http\Controllers\RosterController;
use App\Models\Company;
use App\Models\Department;
use App\Models\Employee;
use App\Models\PublicHoliday;
use App\Models\User;
use Carbon\Carbon;
use Database\Seeders\CompanySeeder;
use Database\Seeders\NovotelOrganizationSeeder;
use Database\Seeders\NovotelShiftSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

class V140Phase4Test extends TestCase
{
    use RefreshDatabase;

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    /**
     * @return array{company: Company, dept: Department, adminUser: User, managerUser: User}
     */
    protected function seedFixture(): array
    {
        $this->seed([
            CompanySeeder::class,
            NovotelOrganizationSeeder::class,
            NovotelShiftSeeder::class,
        ]);

        $company = Company::where('code', 'NOVOTEL-YIA')->firstOrFail();
        $dept = Department::withoutGlobalScopes()
            ->where('company_id', $company->id)
            ->where('code', 'FO')
            ->firstOrFail();

        $adminUser = User::create([
            'company_id' => $company->id,
            'name' => 'HR Admin Phase4',
            'username' => 'hr_admin_p4',
            'email' => 'hr.p4@novotel-yia.com',
            'password' => Hash::make('Password123!'),
            'role' => 'admin_hr',
            'is_active' => true,
        ]);
        Employee::withoutGlobalScopes()->create([
            'company_id' => $company->id,
            'user_id' => $adminUser->id,
            'department_id' => $dept->id,
            'position' => 'HR Manager',
            'join_date' => '2025-01-01',
            'status' => 'active',
        ]);

        $managerUser = User::create([
            'company_id' => $company->id,
            'name' => 'Bara Rifki',
            'username' => 'bara_mgr_p4',
            'email' => 'bara.p4@novotel-yia.com',
            'password' => Hash::make('Password123!'),
            'role' => 'manager',
            'is_active' => true,
        ]);
        Employee::withoutGlobalScopes()->create([
            'company_id' => $company->id,
            'user_id' => $managerUser->id,
            'department_id' => $dept->id,
            'position' => 'Front Office Manager',
            'join_date' => '2025-01-02',
            'status' => 'active',
        ]);

        // Nama tepat 3 karakter
        $short3User = User::create([
            'company_id' => $company->id,
            'name' => 'Ais',
            'username' => 'ais_p4',
            'email' => 'ais.p4@novotel-yia.com',
            'password' => Hash::make('Password123!'),
            'role' => 'user',
            'is_active' => true,
        ]);
        Employee::withoutGlobalScopes()->create([
            'company_id' => $company->id,
            'user_id' => $short3User->id,
            'department_id' => $dept->id,
            'position' => 'Receptionist',
            'join_date' => '2025-01-03',
            'status' => 'active',
        ]);

        // Nama tepat 2 karakter dengan spasi tepi
        $short2User = User::create([
            'company_id' => $company->id,
            'name' => '  Li  ',
            'username' => 'li_p4',
            'email' => 'li.p4@novotel-yia.com',
            'password' => Hash::make('Password123!'),
            'role' => 'user',
            'is_active' => true,
        ]);
        Employee::withoutGlobalScopes()->create([
            'company_id' => $company->id,
            'user_id' => $short2User->id,
            'department_id' => $dept->id,
            'position' => 'Bellboy',
            'join_date' => '2025-01-04',
            'status' => 'active',
        ]);

        // Nama multibyte Unicode > 3 karakter
        $unicodeUser = User::create([
            'company_id' => $company->id,
            'name' => 'Élodie',
            'username' => 'elodie_p4',
            'email' => 'elodie.p4@novotel-yia.com',
            'password' => Hash::make('Password123!'),
            'role' => 'user',
            'is_active' => true,
        ]);
        Employee::withoutGlobalScopes()->create([
            'company_id' => $company->id,
            'user_id' => $unicodeUser->id,
            'department_id' => $dept->id,
            'position' => 'Concierge',
            'join_date' => '2025-01-05',
            'status' => 'active',
        ]);

        return compact('company', 'dept', 'adminUser', 'managerUser');
    }

    public function test_roster_collapsed_name_truncates_multibyte_safely_and_hides_avatar_in_collapsed_mode(): void
    {
        $this->assertSame('Bar...', RosterController::formatCollapsedName('Bara Rifki'));
        $this->assertSame('Bar...', RosterController::formatCollapsedName('  Bara  '));
        $this->assertSame('Ais', RosterController::formatCollapsedName('Ais'));
        $this->assertSame('Eko', RosterController::formatCollapsedName('  Eko  '));
        $this->assertSame('Li', RosterController::formatCollapsedName('  Li  '));
        $this->assertSame('Élo...', RosterController::formatCollapsedName('Élodie'));
        $this->assertSame('日本語...', RosterController::formatCollapsedName('日本語テスト'));
        $this->assertSame('日本語', RosterController::formatCollapsedName('日本語'));
        $this->assertSame('-', RosterController::formatCollapsedName('   '));

        Carbon::setTestNow(Carbon::create(2026, 12, 13, 10, 0, 0, 'Asia/Jakarta'));
        $f = $this->seedFixture();

        $response = $this->actingAs($f['adminUser'])->get(route('roster.index'));
        $response->assertOk();

        $employeesPayload = collect($response->viewData('employeesPayload'))->keyBy('name');
        $this->assertSame('Bar...', $employeesPayload->get('Bara Rifki')['collapsed_name'] ?? null);
        $this->assertSame('Ais', $employeesPayload->get('Ais')['collapsed_name'] ?? null);
        $this->assertSame('Li', $employeesPayload->get('  Li  ')['collapsed_name'] ?? null);
        $this->assertSame('Élo...', $employeesPayload->get('Élodie')['collapsed_name'] ?? null);

        $html = $response->getContent();
        // Saat staffColumnCollapsed === true: hanya span o-roster-collapsed-name dirender (avatar di dalam !staffColumnCollapsed)
        $this->assertStringContainsString('<template x-if="staffColumnCollapsed">', $html);
        $this->assertStringContainsString('<template x-if="!staffColumnCollapsed">', $html);
        $this->assertStringContainsString('o-roster-collapsed-name', $html);
        $this->assertStringContainsString('x-text="emp.collapsed_name || formatCollapsedName(emp.name)"', $html);
        $this->assertStringContainsString(':title="emp.name || \'-\'"', $html);
        $this->assertStringContainsString(':aria-label="emp.name || \'-\'"', $html);
    }

    public function test_roster_sticky_date_header_uses_solid_opaque_backgrounds_and_syncs_horizontal_scroll(): void
    {
        Carbon::setTestNow(Carbon::create(2026, 12, 13, 10, 0, 0, 'Asia/Jakarta'));
        $f = $this->seedFixture();

        PublicHoliday::firstOrCreate(
            [
                'company_id' => $f['company']->id,
                'holiday_date' => '2026-12-25',
            ],
            [
                'name' => 'Hari Raya Natal',
                'is_national' => true,
            ]
        );

        $response = $this->actingAs($f['adminUser'])->get(route('roster.index', ['month' => 12, 'year' => 2026]));
        $response->assertOk();
        $html = $response->getContent();

        $this->assertStringContainsString('x-ref="rosterPageScroll"', $html);
        $this->assertStringContainsString('overflow-y-auto overflow-x-hidden relative o-inset-stage', $html);
        $this->assertStringContainsString('id="roster-sticky-header"', $html);
        $this->assertStringContainsString('sticky top-0 z-30 flex items-stretch bg-surface border-b border-line', $html);
        $this->assertStringContainsString('o-roster-corner relative z-40 bg-surface', $html);
        $this->assertStringContainsString('x-ref="stickyHeaderScroll"', $html);
        $this->assertStringContainsString('@scroll.passive="syncHeaderScroll($event)"', $html);

        // Ekstrak blok header tanggal (stickyHeaderScroll) untuk memastikan 100% latar solid tanpa kelas transparan
        preg_match('/x-ref="stickyHeaderScroll".*?<div id="roster-gantt-viewport"/s', $html, $matches);
        $stickyHeaderHtml = $matches[0] ?? '';
        $this->assertNotSame('', $stickyHeaderHtml);

        $this->assertStringContainsString('o-roster-date-today', $stickyHeaderHtml);
        $this->assertStringContainsString('bg-rose-100 dark:bg-rose-950', $stickyHeaderHtml);
        $this->assertStringContainsString('bg-zinc-200 dark:bg-zinc-800', $stickyHeaderHtml);
        $this->assertStringContainsString('bg-surface-muted text-ink', $stickyHeaderHtml);

        $this->assertStringNotContainsString('bg-accent/15', $stickyHeaderHtml);
        $this->assertStringNotContainsString('bg-accent/10', $stickyHeaderHtml);
        $this->assertStringNotContainsString('bg-rose-500/10', $stickyHeaderHtml);
        $this->assertStringNotContainsString('bg-surface-muted/90', $stickyHeaderHtml);
        $this->assertStringNotContainsString('hover:bg-surface-muted/70', $stickyHeaderHtml);
        $this->assertStringNotContainsString('bg-transparent', $stickyHeaderHtml);
    }

    public function test_main_views_remove_table_vertical_scroll_while_preserving_modal_vertical_scroll(): void
    {
        Carbon::setTestNow(Carbon::create(2026, 12, 13, 10, 0, 0, 'Asia/Jakarta'));
        $f = $this->seedFixture();

        // 1. Roster menggunakan single main scroll dan viewport tabel horizontal-only
        $rosterHtml = $this->actingAs($f['adminUser'])->get(route('roster.index'))->assertOk()->getContent();
        $this->assertStringContainsString('<div id="roster-gantt-viewport"', $rosterHtml);
        $this->assertStringContainsString('class="overflow-x-auto relative z-10 bg-canvas"', $rosterHtml);
        // Modal Filter Tag & Master Shift di Roster tetap memiliki scroll vertikal
        $this->assertStringContainsString('<div class="max-h-72 overflow-y-auto space-y-1.5 pr-1">', $rosterHtml);

        // 2. Main views berbasis x-ui.table memakai overflow-x-auto tanpa max-h-[var(--table-max-h)]
        $mainRoutes = [
            route('staff.index'),
            route('leave.index'),
            route('attendance.index'),
            route('attendance.verifications.index'),
            route('departments.index'),
            route('settings.company'),
        ];

        foreach ($mainRoutes as $url) {
            $pageHtml = $this->actingAs($f['adminUser'])->get($url)->assertOk()->getContent();
            $this->assertStringContainsString('<div class="overflow-x-auto">', $pageHtml, "Expected overflow-x-auto on {$url}");
            $this->assertStringNotContainsString('overflow-auto max-h-[var(--table-max-h)]', $pageHtml, "Unexpected table vertical scroll on {$url}");
        }

        // 3. Verifikasi scroll vertikal modal tetap dipertahankan (Cuti Ledger, Staff Tag Filter, Dashboard Modal Jadwal Hari Ini)
        $leaveHtml = $this->actingAs($f['adminUser'])->get(route('leave.index'))->assertOk()->getContent();
        $this->assertStringContainsString('<div class="max-h-[70dvh] overflow-y-auto text-sm text-ink">', $leaveHtml);
        $this->assertStringContainsString('<div class="overflow-x-auto max-h-72 rounded-xl border border-line">', $leaveHtml);

        $staffHtml = $this->actingAs($f['adminUser'])->get(route('staff.index'))->assertOk()->getContent();
        $this->assertStringContainsString('<div class="max-h-72 overflow-y-auto space-y-1.5 pr-1">', $staffHtml);

        $dashboardHtml = $this->actingAs($f['adminUser'])->get(route('dashboard'))->assertOk()->getContent();
        $this->assertStringContainsString('w-full flex-1 min-h-0 overflow-x-auto overflow-y-auto overscroll-x-contain overscroll-y-contain rounded-2xl', $dashboardHtml);
    }
}
