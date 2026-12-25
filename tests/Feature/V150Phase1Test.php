<?php

namespace Tests\Feature;

use App\Models\Company;
use App\Models\Department;
use App\Models\Employee;
use App\Models\Shift;
use App\Models\Tag;
use App\Models\User;
use App\Models\WorkSchedule;
use Carbon\Carbon;
use Database\Seeders\CompanySeeder;
use Database\Seeders\NovotelOrganizationSeeder;
use Database\Seeders\NovotelShiftSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

class V150Phase1Test extends TestCase
{
    use RefreshDatabase;

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    /**
     * @return array{
     *     hotelA: Company,
     *     hotelB: Company,
     *     foDeptA: Department,
     *     hkDeptA: Department,
     *     hrDeptA: Department,
     *     adminUser: User,
     *     adminEmp: Employee,
     *     managerUser: User,
     *     managerEmp: Employee,
     *     staffUser: User,
     *     staffEmp: Employee,
     *     secondStaffUser: User,
     *     secondStaffEmp: Employee,
     *     hkDraftUser: User,
     *     hkDraftEmp: Employee,
     *     offUser: User,
     *     offEmp: Employee,
     *     leaveUser: User,
     *     leaveEmp: Employee,
     *     customUser: User,
     *     customEmp: Employee,
     *     tenantBUser: User,
     *     tenantBEmp: Employee,
     *     shiftMO: Shift,
     *     shiftAF: Shift,
     *     shiftNI: Shift,
     *     shiftB: Shift
     * }
     */
    protected function seedFixture(): array
    {
        $this->seed([
            CompanySeeder::class,
            NovotelOrganizationSeeder::class,
            NovotelShiftSeeder::class,
        ]);

        $hotelA = Company::where('code', 'NOVOTEL-YIA')->firstOrFail();
        $hotelB = Company::create([
            'code' => 'MERCURE-SBY',
            'name' => 'Mercure Surabaya Grand Mirama',
            'latitude' => '-7.2856000',
            'longitude' => '112.7421000',
            'geofence_radius_meters' => 150,
            'accent_color' => '#7C3AED',
            'is_active' => true,
        ]);

        $foDeptA = Department::withoutGlobalScopes()->where('company_id', $hotelA->id)->where('code', 'FO')->firstOrFail();
        $hkDeptA = Department::withoutGlobalScopes()->where('company_id', $hotelA->id)->where('code', 'HK')->firstOrFail();
        $hrDeptA = Department::withoutGlobalScopes()->where('company_id', $hotelA->id)->where('code', 'HR')->firstOrFail();
        $foDeptB = Department::withoutGlobalScopes()->create([
            'company_id' => $hotelB->id,
            'code' => 'FO',
            'name' => 'Front Office Mercure',
            'is_operational' => true,
            'min_staff_per_shift' => 2,
            'is_executive_oversight' => false,
        ]);

        $shiftMO = Shift::withoutGlobalScopes()->where('company_id', $hotelA->id)->where('code', 'MO')->firstOrFail();
        $shiftAF = Shift::withoutGlobalScopes()->where('company_id', $hotelA->id)->where('code', 'AF')->firstOrFail();
        $shiftNI = Shift::withoutGlobalScopes()->where('company_id', $hotelA->id)->where('code', 'NI')->firstOrFail();
        $shiftB = Shift::withoutGlobalScopes()->create([
            'company_id' => $hotelB->id,
            'code' => 'MO',
            'name' => 'Morning Shift Mercure',
            'start_time' => '07:00:00',
            'end_time' => '15:00:00',
            'grace_period_minutes' => 15,
            'color_badge' => '#7C3AED',
            'is_active' => true,
        ]);

        $makeUserEmp = function (Company $company, Department $dept, string $name, string $username, string $email, string $role, string $position, ?Employee $manager = null): array {
            $user = User::create([
                'company_id' => $company->id,
                'name' => $name,
                'username' => $username,
                'email' => $email,
                'password' => Hash::make('Password123!'),
                'role' => $role,
                'is_active' => true,
            ]);
            $emp = Employee::withoutGlobalScopes()->create([
                'company_id' => $company->id,
                'user_id' => $user->id,
                'department_id' => $dept->id,
                'manager_id' => $manager?->id,
                'position' => $position,
                'join_date' => '2025-01-10',
                'status' => 'active',
            ]);

            return [$user, $emp];
        };

        [$adminUser, $adminEmp] = $makeUserEmp($hotelA, $hrDeptA, 'Clara HR Admin', 'clara_hr_v150', 'clara.v150@novotel-yia.com', 'admin_hr', 'HR Manager');
        [$managerUser, $managerEmp] = $makeUserEmp($hotelA, $foDeptA, 'Arif FO Manager', 'arif_mgr_v150', 'arif.v150@novotel-yia.com', 'manager', 'Front Office Manager');
        [$staffUser, $staffEmp] = $makeUserEmp($hotelA, $foDeptA, 'Nadia FO Staff', 'nadia_fo_v150', 'nadia.v150@novotel-yia.com', 'user', 'Guest Service Agent', $managerEmp);
        [$secondStaffUser, $secondStaffEmp] = $makeUserEmp($hotelA, $foDeptA, 'Bagas Night Auditor', 'bagas_ni_v150', 'bagas.v150@novotel-yia.com', 'user', 'Night Auditor', $managerEmp);
        [$hkDraftUser, $hkDraftEmp] = $makeUserEmp($hotelA, $hkDeptA, 'Dina HK Draft', 'dina_hk_v150', 'dina.v150@novotel-yia.com', 'user', 'Room Attendant');
        [$offUser, $offEmp] = $makeUserEmp($hotelA, $hkDeptA, 'Eko Off Staff', 'eko_off_v150', 'eko.v150@novotel-yia.com', 'user', 'Room Attendant');
        [$leaveUser, $leaveEmp] = $makeUserEmp($hotelA, $foDeptA, 'Fajar Leave Staff', 'fajar_leave_v150', 'fajar.v150@novotel-yia.com', 'user', 'Bellboy', $managerEmp);
        [$customUser, $customEmp] = $makeUserEmp($hotelA, $hkDeptA, 'Gita Custom Shift', 'gita_custom_v150', 'gita.v150@novotel-yia.com', 'user', 'HK Supervisor');
        [$tenantBUser, $tenantBEmp] = $makeUserEmp($hotelB, $foDeptB, 'Sinta Mercure Staff', 'sinta_b_v150', 'sinta.v150@mercure-sby.com', 'user', 'Receptionist Mercure');

        return compact(
            'hotelA',
            'hotelB',
            'foDeptA',
            'hkDeptA',
            'hrDeptA',
            'adminUser',
            'adminEmp',
            'managerUser',
            'managerEmp',
            'staffUser',
            'staffEmp',
            'secondStaffUser',
            'secondStaffEmp',
            'hkDraftUser',
            'hkDraftEmp',
            'offUser',
            'offEmp',
            'leaveUser',
            'leaveEmp',
            'customUser',
            'customEmp',
            'tenantBUser',
            'tenantBEmp',
            'shiftMO',
            'shiftAF',
            'shiftNI',
            'shiftB'
        );
    }

    public function test_primary_ui_pages_have_no_sprint_or_scrum_labels_in_id_and_en_locales(): void
    {
        Carbon::setTestNow(Carbon::create(2026, 12, 25, 10, 0, 0, 'Asia/Jakarta'));
        $f = $this->seedFixture();

        foreach (['id', 'en'] as $locale) {
            app()->setLocale($locale);

            // Guest login page
            auth()->logout();
            $this->app['auth']->forgetGuards();
            $loginHtml = $this->withSession(['locale' => $locale])
                ->get(route('login'))
                ->assertOk()
                ->getContent();
            $this->assertDoesNotMatchRegularExpression('/\b(sprint|scrum)\b/i', $loginHtml, "Login page ({$locale}) must not contain Sprint/Scrum labels.");

            // Role dashboards
            foreach ([$f['staffUser'], $f['managerUser'], $f['adminUser']] as $actor) {
                $actor->forceFill(['locale' => $locale])->save();
                $dashboardHtml = $this->actingAs($actor)
                    ->withSession(['locale' => $locale])
                    ->get(route('dashboard'))
                    ->assertOk()
                    ->getContent();

                $this->assertDoesNotMatchRegularExpression('/\b(sprint|scrum)\b/i', $dashboardHtml, "Dashboard ({$actor->role}, {$locale}) must not contain Sprint/Scrum labels.");
            }

            // Staff user sees clean replacement labels on Dashboard when unscheduled
            $staffDashboardHtml = $this->actingAs($f['staffUser'])
                ->withSession(['locale' => $locale])
                ->get(route('dashboard'))
                ->assertOk()
                ->getContent();

            $this->assertStringContainsString(e(__('common.not_scheduled_today', [], $locale)), $staffDashboardHtml);
            $this->assertStringContainsString(e(__('common.today_shift_roster_desc', [], $locale)), $staffDashboardHtml);
            $this->assertStringContainsString(e(__('common.working_days_unit', [], $locale)), $staffDashboardHtml);
            $this->assertStringContainsString(e(__('common.annual_leave_desc', [], $locale)), $staffDashboardHtml);

            // Primary module pages as Admin HR
            foreach (['staff.index', 'roster.index', 'leave.index', 'attendance.index'] as $routeName) {
                $moduleHtml = $this->actingAs($f['adminUser'])
                    ->withSession(['locale' => $locale])
                    ->get(route($routeName))
                    ->assertOk()
                    ->getContent();

                $this->assertDoesNotMatchRegularExpression('/\b(sprint|scrum)\b/i', $moduleHtml, "Route {$routeName} ({$locale}) must not contain Sprint/Scrum labels.");
            }
        }
    }

    public function test_today_schedules_modal_includes_available_shifts_overnight_and_custom_shift_without_shift_id(): void
    {
        Carbon::setTestNow(Carbon::create(2026, 12, 25, 11, 0, 0, 'Asia/Jakarta'));
        $f = $this->seedFixture();

        $yesterdayStr = Carbon::yesterday('Asia/Jakarta')->toDateString();
        $todayStr = Carbon::today('Asia/Jakarta')->toDateString();

        // 1. Yesterday published overnight shift (NI: 23:00-07:00)
        WorkSchedule::withoutGlobalScopes()->create([
            'company_id' => $f['hotelA']->id,
            'employee_id' => $f['secondStaffEmp']->id,
            'shift_id' => $f['shiftNI']->id,
            'schedule_date' => $yesterdayStr,
            'status' => 'published',
            'created_by' => $f['managerUser']->id,
        ]);

        // 2. Today published template shift (MO: 07:00-15:00)
        WorkSchedule::withoutGlobalScopes()->create([
            'company_id' => $f['hotelA']->id,
            'employee_id' => $f['staffEmp']->id,
            'shift_id' => $f['shiftMO']->id,
            'schedule_date' => $todayStr,
            'status' => 'published',
            'created_by' => $f['managerUser']->id,
        ]);

        // 3. Today published custom-time schedule WITHOUT shift_id (09:30-17:30)
        $customSchedule = WorkSchedule::withoutGlobalScopes()->create([
            'company_id' => $f['hotelA']->id,
            'employee_id' => $f['customEmp']->id,
            'shift_id' => null,
            'custom_start_time' => '09:30:00',
            'custom_end_time' => '17:30:00',
            'schedule_date' => $todayStr,
            'status' => 'published',
            'created_by' => $f['managerUser']->id,
        ]);

        // 4. Excluded Day Off (shift_id = null, null custom times)
        WorkSchedule::withoutGlobalScopes()->create([
            'company_id' => $f['hotelA']->id,
            'employee_id' => $f['offEmp']->id,
            'shift_id' => null,
            'schedule_date' => $todayStr,
            'status' => 'published',
            'created_by' => $f['managerUser']->id,
        ]);

        // 5. Excluded LEAVE schedule (even with shift_id or custom times)
        WorkSchedule::withoutGlobalScopes()->create([
            'company_id' => $f['hotelA']->id,
            'employee_id' => $f['leaveEmp']->id,
            'shift_id' => null,
            'custom_start_time' => '08:00:00',
            'custom_end_time' => '16:00:00',
            'schedule_date' => $todayStr,
            'status' => 'published',
            'notes' => 'LEAVE:AL:1|Approved annual leave',
            'created_by' => $f['managerUser']->id,
        ]);

        $json = $this->actingAs($f['staffUser'])->getJson(route('dashboard'));
        $json->assertOk()
            ->assertJsonPath('total_scheduled', 3)
            ->assertJsonPath('total_unique_staff', 3)
            ->assertJsonCount(3, 'available_shifts')
            ->assertJsonCount(3, 'schedules');

        $availableShifts = $json->json('available_shifts');
        // Sorted deterministically by start_time ASC: 07:00 (MO), 09:30 (custom), 23:00 (NI)
        $this->assertSame([
            'shift:' . $f['shiftMO']->id,
            'custom:09:30-17:30',
            'shift:' . $f['shiftNI']->id,
        ], array_column($availableShifts, 'shift_filter_key'));

        foreach ($availableShifts as $opt) {
            $this->assertArrayHasKey('shift_code', $opt);
            $this->assertArrayHasKey('shift_name', $opt);
            $this->assertArrayHasKey('start_time', $opt);
            $this->assertArrayHasKey('end_time', $opt);
            $this->assertArrayHasKey('color_badge', $opt);
            $this->assertSame(1, $opt['staff_count']);
        }

        $this->assertTrue($availableShifts[1]['is_custom']);
        $this->assertSame(__('dashboard.custom_shift_code'), $availableShifts[1]['shift_code']);
        $this->assertSame('09:30', $availableShifts[1]['start_time']);
        $this->assertSame('17:30', $availableShifts[1]['end_time']);
        $this->assertSame('#64748B', $availableShifts[1]['color_badge']);

        $schedulesById = collect($json->json('schedules'))->keyBy('id');
        $this->assertSame('custom:09:30-17:30', $schedulesById[$customSchedule->id]['shift_filter_key']);
        $this->assertTrue($schedulesById[$customSchedule->id]['is_custom_shift']);

        $htmlResp = $this->actingAs($f['staffUser'])->get(route('dashboard'));
        $htmlResp->assertOk()
            ->assertSee('data-today-shift-filter-bar', escape: false)
            ->assertSee('data-today-shift-filter-reset', escape: false)
            ->assertSee('data-shift-filter-pill="shift:' . $f['shiftMO']->id . '"', escape: false)
            ->assertSee('data-shift-filter-pill="custom:09:30-17:30"', escape: false)
            ->assertSee('data-shift-filter-pill="shift:' . $f['shiftNI']->id . '"', escape: false)
            ->assertSee('data-shift-filter-key="custom:09:30-17:30"', escape: false)
            ->assertSee('todaySchedulesModalFilter', escape: false)
            ->assertSee('selectedShiftKeys', escape: false)
            ->assertSee('toggleShift(', escape: false)
            ->assertSee('filteredUniqueStaffCount', escape: false)
            ->assertSee('data-today-schedules-footer', escape: false)
            ->assertSee('data-today-unique-staff-count', escape: false)
            ->assertSee('Gita Custom Shift')
            ->assertSee('Bagas Night Auditor')
            ->assertSee('Nadia FO Staff')
            ->assertDontSee('Eko Off Staff')
            ->assertDontSee('Fajar Leave Staff');
    }

    public function test_unique_staff_count_handles_consecutive_night_shifts_tenant_isolation_department_scoping_and_view_all_schedules(): void
    {
        Carbon::setTestNow(Carbon::create(2026, 12, 25, 13, 0, 0, 'Asia/Jakarta'));
        $f = $this->seedFixture();

        $yesterdayStr = Carbon::yesterday('Asia/Jakarta')->toDateString();
        $todayStr = Carbon::today('Asia/Jakarta')->toDateString();

        // Employee 1 (Nadia FO): yesterday NI + today AF (2 tracks, 1 unique employee)
        WorkSchedule::withoutGlobalScopes()->create([
            'company_id' => $f['hotelA']->id,
            'employee_id' => $f['staffEmp']->id,
            'shift_id' => $f['shiftNI']->id,
            'schedule_date' => $yesterdayStr,
            'status' => 'published',
            'created_by' => $f['managerUser']->id,
        ]);
        WorkSchedule::withoutGlobalScopes()->create([
            'company_id' => $f['hotelA']->id,
            'employee_id' => $f['staffEmp']->id,
            'shift_id' => $f['shiftAF']->id,
            'schedule_date' => $todayStr,
            'status' => 'published',
            'created_by' => $f['managerUser']->id,
        ]);

        // Employee 2 (Bagas FO): yesterday NI + today NI (2 tracks, 1 unique employee)
        WorkSchedule::withoutGlobalScopes()->create([
            'company_id' => $f['hotelA']->id,
            'employee_id' => $f['secondStaffEmp']->id,
            'shift_id' => $f['shiftNI']->id,
            'schedule_date' => $yesterdayStr,
            'status' => 'published',
            'created_by' => $f['managerUser']->id,
        ]);
        WorkSchedule::withoutGlobalScopes()->create([
            'company_id' => $f['hotelA']->id,
            'employee_id' => $f['secondStaffEmp']->id,
            'shift_id' => $f['shiftNI']->id,
            'schedule_date' => $todayStr,
            'status' => 'published',
            'created_by' => $f['managerUser']->id,
        ]);

        // Employee 3 (Dina HK): today DRAFT MO (hidden from regular user, visible to manager)
        WorkSchedule::withoutGlobalScopes()->create([
            'company_id' => $f['hotelA']->id,
            'employee_id' => $f['hkDraftEmp']->id,
            'shift_id' => $f['shiftMO']->id,
            'schedule_date' => $todayStr,
            'status' => 'draft',
            'created_by' => $f['managerUser']->id,
        ]);

        // Tenant B employee: today PUBLISHED MO (must NEVER leak to Tenant A)
        WorkSchedule::withoutGlobalScopes()->create([
            'company_id' => $f['hotelB']->id,
            'employee_id' => $f['tenantBEmp']->id,
            'shift_id' => $f['shiftB']->id,
            'schedule_date' => $todayStr,
            'status' => 'published',
            'created_by' => $f['tenantBUser']->id,
        ]);

        // A. Regular user: 4 tracks across 2 unique employees (draft & Tenant B excluded)
        $userJson = $this->actingAs($f['staffUser'])->getJson(route('dashboard'));
        $userJson->assertOk()
            ->assertJsonPath('total_scheduled', 4)
            ->assertJsonPath('total_unique_staff', 2)
            ->assertJsonCount(2, 'available_shifts');

        $userShifts = collect($userJson->json('available_shifts'))->keyBy('shift_filter_key');
        // NI has 3 tracks (Nadia yesterday + Bagas yesterday + Bagas today), but ONLY 2 unique employees!
        $this->assertSame(2, $userShifts['shift:' . $f['shiftNI']->id]['staff_count']);
        $this->assertSame(1, $userShifts['shift:' . $f['shiftAF']->id]['staff_count']);

        $userHtml = $this->actingAs($f['staffUser'])->get(route('dashboard'));
        $userHtml->assertOk()
            ->assertSee('data-shift-track-key="shift:' . $f['shiftNI']->id . '"', escape: false)
            ->assertSee('data-shift-track-key="shift:' . $f['shiftAF']->id . '"', escape: false)
            ->assertDontSee('Dina HK Draft')
            ->assertDontSee('Sinta Mercure Staff');
        $this->assertSame(2, $userHtml->viewData('todayUniqueStaffCount'));

        // B. Manager: sees 5 tracks across 3 unique employees (includes draft, excludes Tenant B)
        $managerJson = $this->actingAs($f['managerUser'])->getJson(route('dashboard'));
        $managerJson->assertOk()
            ->assertJsonPath('total_scheduled', 5)
            ->assertJsonPath('total_unique_staff', 3)
            ->assertJsonCount(3, 'available_shifts');

        $managerHtml = $this->actingAs($f['managerUser'])->get(route('dashboard'));
        $managerHtml->assertOk()
            ->assertSee('Dina HK Draft')
            ->assertDontSee('Sinta Mercure Staff');
        $this->assertSame(3, $managerHtml->viewData('todayUniqueStaffCount'));

        // Manager subordinates widget remains strictly scoped to own department / manager_id
        $subordinateIds = $managerHtml->viewData('subordinates')->pluck('id')->all();
        $this->assertNotContains($f['hkDraftEmp']->id, $subordinateIds);
        $this->assertNotContains($f['tenantBEmp']->id, $subordinateIds);
        $this->assertContains($f['staffEmp']->id, $subordinateIds);
        $this->assertContains($f['secondStaffEmp']->id, $subordinateIds);

        // C. VIEW_ALL_SCHEDULES tag still grants cross-department read-only access on Roster without regression
        $viewAllTag = Tag::withoutGlobalScopes()->where('company_id', $f['hotelA']->id)
            ->where('system_code', 'VIEW_ALL_SCHEDULES')
            ->firstOrFail();
        $f['staffEmp']->tags()->syncWithoutDetaching([$viewAllTag->id]);

        $rosterResp = $this->actingAs($f['staffUser'])->get(route('roster.index', [
            'department_id' => $f['hkDeptA']->id,
            'year' => 2026,
            'month' => 12,
        ]));
        $rosterResp->assertOk();
        $rosterEmployeeIds = $rosterResp->viewData('employees')->pluck('id')->all();
        $this->assertContains($f['hkDraftEmp']->id, $rosterEmployeeIds);
        $this->assertNotContains($f['tenantBEmp']->id, $rosterEmployeeIds);
    }
}
