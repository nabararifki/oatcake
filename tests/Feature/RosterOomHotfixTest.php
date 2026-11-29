<?php

namespace Tests\Feature;

use App\Models\Company;
use App\Models\Department;
use App\Models\Employee;
use App\Models\Shift;
use App\Models\User;
use App\Models\WorkSchedule;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

class RosterOomHotfixTest extends TestCase
{
    use RefreshDatabase;

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    public function test_roster_tbody_renders_alpine_x_for_without_server_side_employee_day_matrix_explosion(): void
    {
        Carbon::setTestNow(Carbon::create(2026, 11, 20, 10, 0, 0, 'Asia/Jakarta'));

        $company = Company::create([
            'code' => 'OAT-OOM',
            'name' => 'Oatcake OOM Guard Hotel',
            'latitude' => -7.9048250,
            'longitude' => 110.0572110,
            'geofence_radius' => 150,
            'geofence_radius_meters' => 150,
            'timezone' => 'Asia/Jakarta',
            'is_active' => true,
        ]);

        $dept = Department::withoutGlobalScopes()->create([
            'company_id' => $company->id,
            'code' => 'FO',
            'name' => 'Front Office',
            'is_operational' => true,
            'min_staff_per_shift' => 1,
            'is_executive_oversight' => false,
        ]);

        $adminUser = User::create([
            'company_id' => $company->id,
            'name' => 'Admin OOM',
            'username' => 'admin_oom',
            'email' => 'admin.oom@oatcake.test',
            'password' => Hash::make('Password123!'),
            'role' => 'admin_hr',
            'is_active' => true,
        ]);

        $shiftMo = Shift::withoutGlobalScopes()->create([
            'company_id' => $company->id,
            'code' => 'MO',
            'name' => 'Morning Shift',
            'start_time' => '07:00:00',
            'end_time' => '15:00:00',
            'cross_day' => false,
            'grace_period_minutes' => 15,
            'color_badge' => '#3B82F6',
            'is_active' => true,
        ]);

        // Seed 40 active employees with multiple schedules across the month
        for ($i = 1; $i <= 40; $i++) {
            $u = User::create([
                'company_id' => $company->id,
                'name' => "Staff Member {$i}",
                'username' => "staff_oom_{$i}",
                'email' => "staff.oom.{$i}@oatcake.test",
                'password' => Hash::make('Password123!'),
                'role' => 'user',
                'avatar_path' => $i % 2 === 0 ? "branding/avatars/{$i}/avatar.webp" : null,
                'is_active' => true,
            ]);

            $emp = Employee::withoutGlobalScopes()->create([
                'company_id' => $company->id,
                'user_id' => $u->id,
                'department_id' => $dept->id,
                'position' => 'Associate',
                'join_date' => '2025-01-01',
                'status' => 'active',
            ]);

            WorkSchedule::withoutGlobalScopes()->create([
                'company_id' => $company->id,
                'employee_id' => $emp->id,
                'shift_id' => $shiftMo->id,
                'schedule_date' => sprintf('2026-11-%02d', (($i - 1) % 28) + 1),
                'status' => 'published',
                'created_by' => $adminUser->id,
            ]);
        }

        $response = $this->actingAs($adminUser)
            ->get(route('roster.index', ['month' => 11, 'year' => 2026]));

        $response->assertOk();
        $html = $response->getContent();

        // Constant O(1) Blade template structure using Alpine x-for instead of N x 31 server loops
        $this->assertStringContainsString('<template x-for="emp in filteredEmployees" :key="emp.id">', $html);
        $this->assertStringContainsString('<template x-for="d in days" :key="emp.id + \'-\' + d.date">', $html);
        $this->assertSame(1, substr_count($html, 'class="o-roster-cell '), 'Roster cell markup must appear once inside x-for template.');
        $this->assertLessThan(500 * 1024, strlen($html), 'Roster HTML payload should stay compact well under 500 KB.');

        // Preserves all v1.2 features (avatar_url + anomalies + payload completeness)
        $this->assertStringContainsString(':src="emp.avatar_url"', $html);
        $this->assertStringContainsString('sched.is_mangkir', $html);
        $this->assertStringContainsString('sched.is_late', $html);
        $this->assertStringContainsString('sched.is_missing_clock_out', $html);

        $employeesPayload = $response->viewData('employeesPayload');
        $this->assertCount(40, $employeesPayload);
    }
}
