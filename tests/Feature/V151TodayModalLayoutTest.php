<?php

namespace Tests\Feature;

use App\Models\Company;
use App\Models\Department;
use App\Models\Employee;
use App\Models\Shift;
use App\Models\User;
use App\Models\WorkSchedule;
use Carbon\Carbon;
use Database\Seeders\CompanySeeder;
use Database\Seeders\NovotelOrganizationSeeder;
use Database\Seeders\NovotelShiftSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Blade;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

class V151TodayModalLayoutTest extends TestCase
{
    use RefreshDatabase;

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    /**
     * @return array{hotel: Company, dept: Department, staffUser: User, staffEmp: Employee, shiftMO: Shift}
     */
    protected function seedFixture(): array
    {
        $this->seed([
            CompanySeeder::class,
            NovotelOrganizationSeeder::class,
            NovotelShiftSeeder::class,
        ]);

        $hotel = Company::where('code', 'NOVOTEL-YIA')->firstOrFail();
        $dept = Department::withoutGlobalScopes()
            ->where('company_id', $hotel->id)
            ->where('code', 'FO')
            ->firstOrFail();
        $shiftMO = Shift::withoutGlobalScopes()
            ->where('company_id', $hotel->id)
            ->where('code', 'MO')
            ->firstOrFail();

        $staffUser = User::create([
            'company_id' => $hotel->id,
            'name' => 'Rani FO Staff',
            'username' => 'rani_fo_v151',
            'email' => 'rani.v151@novotel-yia.com',
            'password' => Hash::make('Password123!'),
            'role' => 'user',
            'is_active' => true,
        ]);

        $staffEmp = Employee::withoutGlobalScopes()->create([
            'company_id' => $hotel->id,
            'user_id' => $staffUser->id,
            'department_id' => $dept->id,
            'position' => 'Guest Service Agent',
            'join_date' => '2025-02-01',
            'status' => 'active',
        ]);

        return compact('hotel', 'dept', 'staffUser', 'staffEmp', 'shiftMO');
    }

    protected function extractTodayModalHtml(string $html): string
    {
        $matched = preg_match(
            '/<dialog\b[^>]*aria-labelledby="modal-title-today-schedules-modal"[^>]*>.*?<\/dialog>/s',
            $html,
            $matches
        );

        $this->assertSame(1, $matched, 'today-schedules-modal dialog element must be present.');

        return $matches[0];
    }

    public function test_today_schedules_modal_uses_expanded_vertical_layout_and_bottom_collapsible_shift_filter(): void
    {
        Carbon::setTestNow(Carbon::create(2026, 12, 25, 10, 0, 0, 'Asia/Jakarta'));
        $f = $this->seedFixture();

        WorkSchedule::withoutGlobalScopes()->create([
            'company_id' => $f['hotel']->id,
            'employee_id' => $f['staffEmp']->id,
            'shift_id' => $f['shiftMO']->id,
            'schedule_date' => Carbon::today('Asia/Jakarta')->toDateString(),
            'status' => 'published',
            'created_by' => $f['staffUser']->id,
        ]);

        $fullHtml = $this->actingAs($f['staffUser'])
            ->get(route('dashboard'))
            ->assertOk()
            ->getContent();

        $modalHtml = $this->extractTodayModalHtml($fullHtml);

        // 1. Expanded vertical layout classes
        $this->assertStringContainsString('py-3 sm:py-5', $modalHtml);
        $this->assertStringContainsString('h-[90vh]', $modalHtml);
        $this->assertStringContainsString('h-[90dvh]', $modalHtml);
        $this->assertStringContainsString('max-h-[92vh]', $modalHtml);
        $this->assertStringContainsString('max-h-[92dvh]', $modalHtml);
        $this->assertStringContainsString('flex flex-col', $modalHtml);
        $this->assertStringContainsString('overflow-hidden', $modalHtml);
        $this->assertStringContainsString('shrink-0 flex items-center justify-between gap-4 border-b border-line pb-3', $modalHtml);
        $this->assertStringContainsString('w-full flex-1 min-h-0 overflow-x-auto overflow-y-auto overscroll-x-contain overscroll-y-contain rounded-2xl', $modalHtml);
        $this->assertStringNotContainsString('max-h-[65dvh]', $modalHtml);

        // 2. Strict vertical DOM ordering: Header -> Schedule Table -> Unique Staff Footer -> Filter Bar -> Toggle -> Quick Reset -> Panel
        $posHeader = strpos($modalHtml, 'id="modal-title-today-schedules-modal"');
        $posTimeline = strpos($modalHtml, 'data-employee-id="' . $f['staffEmp']->id . '"');
        $posFooter = strpos($modalHtml, 'data-today-schedules-footer');
        $posFilterBar = strpos($modalHtml, 'data-today-shift-filter-bar');
        $posToggle = strpos($modalHtml, 'data-today-shift-filter-toggle');
        $posReset = strpos($modalHtml, 'data-today-shift-filter-reset');
        $posPanel = strpos($modalHtml, 'data-today-shift-filter-panel');

        $this->assertNotFalse($posHeader);
        $this->assertNotFalse($posTimeline);
        $this->assertNotFalse($posFooter);
        $this->assertNotFalse($posFilterBar);
        $this->assertNotFalse($posToggle);
        $this->assertNotFalse($posReset);
        $this->assertNotFalse($posPanel);

        $this->assertLessThan($posTimeline, $posHeader, 'Header must appear before schedule timeline.');
        $this->assertLessThan($posFooter, $posTimeline, 'Schedule timeline must appear before unique staff footer.');
        $this->assertLessThan($posFilterBar, $posFooter, 'Unique staff footer must appear before shift filter bar.');
        $this->assertLessThan($posToggle, $posFilterBar, 'Filter toggle must be inside shift filter bar.');
        $this->assertLessThan($posReset, $posToggle, 'Quick reset button must follow toggle button as sibling.');
        $this->assertLessThan($posPanel, $posReset, 'Collapsible panel must appear after header controls.');

        // Ensure reset button is NOT nested inside toggle button
        $toggleButtonClosePos = strpos($modalHtml, '</button>', $posToggle);
        $this->assertNotFalse($toggleButtonClosePos);
        $this->assertGreaterThan($toggleButtonClosePos, $posReset, 'Quick reset button must not be nested inside toggle button.');

        // 3. Collapsible behavior & Alpine hooks
        $this->assertStringContainsString('shiftFilterOpen: false', $fullHtml);
        $this->assertStringContainsString('resetModalState()', $fullHtml);
        $this->assertStringContainsString("dlg.addEventListener('close', () => resetModalState())", $modalHtml);
        $this->assertStringContainsString(':aria-expanded="shiftFilterOpen.toString()"', $modalHtml);
        $this->assertStringContainsString('aria-controls="today-shift-filter-panel"', $modalHtml);
        $this->assertStringContainsString('rotate-180', $modalHtml);
        $this->assertStringContainsString('@click.stop="resetFilter()"', $modalHtml);
        $this->assertStringContainsString('x-show="shiftFilterOpen"', $modalHtml);
        $this->assertStringContainsString('x-collapse', $modalHtml);
        $this->assertStringContainsString('max-h-36 overflow-y-auto', $modalHtml);

        // 4. Semantic tokens only (no raw bg-white or raw emoji)
        $this->assertStringNotContainsString('bg-white', $modalHtml);
        $this->assertDoesNotMatchRegularExpression('/[\x{1F300}-\x{1FAFF}\x{2600}-\x{27BF}]/u', $modalHtml);
    }

    public function test_shift_filter_collapsible_block_is_hidden_when_available_shifts_is_empty(): void
    {
        Carbon::setTestNow(Carbon::create(2026, 12, 25, 10, 0, 0, 'Asia/Jakarta'));
        $f = $this->seedFixture();

        $fullHtml = $this->actingAs($f['staffUser'])
            ->get(route('dashboard'))
            ->assertOk()
            ->getContent();

        $modalHtml = $this->extractTodayModalHtml($fullHtml);

        $this->assertStringContainsString('data-today-schedules-footer', $modalHtml);
        $this->assertStringNotContainsString('data-today-shift-filter-bar', $modalHtml);
        $this->assertStringNotContainsString('data-today-shift-filter-toggle', $modalHtml);
        $this->assertStringNotContainsString('data-today-shift-filter-panel', $modalHtml);
    }

    public function test_default_modal_without_full_height_retains_standard_body_scroll_wrapper(): void
    {
        $html = Blade::render(<<<'BLADE'
            <x-ui.modal name="standard-modal" title="Standard Modal" maxWidth="lg">
                <p>Standard Body</p>
            </x-ui.modal>
        BLADE);

        $this->assertStringContainsString('<div class="max-h-[70dvh] overflow-y-auto text-sm text-ink">', $html);
        $this->assertStringNotContainsString('h-[90dvh]', $html);
    }
}
