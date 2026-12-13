<?php

namespace Tests\Feature;

use App\Models\Company;
use App\Models\Department;
use App\Models\Employee;
use App\Models\Tag;
use App\Models\User;
use Database\Seeders\CompanySeeder;
use Database\Seeders\DefaultTagSeeder;
use Database\Seeders\NovotelOrganizationSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

class V140Phase2Test extends TestCase
{
    use RefreshDatabase;

    protected Company $companyA;
    protected Company $companyB;
    protected Department $foDeptA;
    protected Department $hkDeptA;
    protected Department $deptB;
    protected User $superUserA;
    protected User $hrUserA;
    protected Employee $hrEmpA;
    protected User $foManagerUserA;
    protected Employee $foManagerEmpA;
    protected User $foSpvUserA;
    protected Employee $foSpvEmpA;
    protected User $foSpvPeerUserA;
    protected Employee $foSpvPeerEmpA;
    protected User $foStaffUserA;
    protected Employee $foStaffEmpA;
    protected User $hkStaffUserA;
    protected Employee $hkStaffEmpA;
    protected User $staffUserB;
    protected Employee $staffEmpB;
    protected Tag $tagFirstAiderA;
    protected Tag $tagFireWardenA;
    protected Tag $tagDwA;
    protected Tag $tagCasA;
    protected Tag $tagHodA;
    protected Tag $tagFirstAiderB;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed([
            CompanySeeder::class,
            NovotelOrganizationSeeder::class,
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

        $this->tagFirstAiderA = Tag::withoutGlobalScopes()->firstOrCreate(
            ['company_id' => $this->companyA->id, 'code' => 'FIRST_AIDER'],
            ['name' => 'First Aider', 'badge_color' => '#10B981']
        );
        $this->tagFireWardenA = Tag::withoutGlobalScopes()->firstOrCreate(
            ['company_id' => $this->companyA->id, 'code' => 'FIRE_WARDEN'],
            ['name' => 'Fire Warden', 'badge_color' => '#EF4444']
        );
        $this->tagDwA = Tag::withoutGlobalScopes()
            ->where('company_id', $this->companyA->id)
            ->where('system_code', 'DW')
            ->firstOrFail();
        $this->tagCasA = Tag::withoutGlobalScopes()
            ->where('company_id', $this->companyA->id)
            ->where('system_code', 'CAS')
            ->firstOrFail();
        $this->tagHodA = Tag::withoutGlobalScopes()
            ->where('company_id', $this->companyA->id)
            ->where('system_code', 'HOD')
            ->firstOrFail();

        $this->tagFirstAiderB = Tag::withoutGlobalScopes()->create([
            'company_id' => $this->companyB->id,
            'code' => 'FIRST_AIDER_B',
            'name' => 'First Aider Tenant B',
            'badge_color' => '#0EA5E9',
        ]);

        $this->superUserA = User::factory()->create([
            'company_id' => $this->companyA->id,
            'name' => 'Owner Super User A',
            'username' => 'p2_owner_a',
            'email' => 'p2.owner@novotelyia.com',
            'role' => 'super_user',
            'is_active' => true,
        ]);

        $this->hrUserA = User::factory()->create([
            'company_id' => $this->companyA->id,
            'name' => 'Dewi HRD',
            'username' => 'p2_dewi_hr',
            'email' => 'p2.dewi@novotelyia.com',
            'role' => 'admin_hr',
            'is_active' => true,
        ]);
        $this->hrEmpA = Employee::withoutGlobalScopes()->create([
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
            'username' => 'p2_hendra_mgr',
            'email' => 'p2.hendra@novotelyia.com',
            'role' => 'manager',
            'is_active' => true,
        ]);
        $this->foManagerEmpA = Employee::withoutGlobalScopes()->create([
            'company_id' => $this->companyA->id,
            'user_id' => $this->foManagerUserA->id,
            'department_id' => $this->foDeptA->id,
            'position' => 'Front Office Manager',
            'join_date' => '2022-05-01',
            'status' => 'active',
        ]);

        $this->foSpvUserA = User::factory()->create([
            'company_id' => $this->companyA->id,
            'name' => 'Raka FO Supervisor',
            'username' => 'p2_raka_spv',
            'email' => 'p2.raka@novotelyia.com',
            'role' => 'admin_staff',
            'is_active' => true,
        ]);
        $this->foSpvEmpA = Employee::withoutGlobalScopes()->create([
            'company_id' => $this->companyA->id,
            'user_id' => $this->foSpvUserA->id,
            'department_id' => $this->foDeptA->id,
            'manager_id' => $this->foManagerEmpA->id,
            'position' => 'Duty Supervisor',
            'join_date' => '2023-03-01',
            'status' => 'active',
        ]);

        $this->foSpvPeerUserA = User::factory()->create([
            'company_id' => $this->companyA->id,
            'name' => 'Bagas FO Peer Supervisor',
            'username' => 'p2_bagas_spv',
            'email' => 'p2.bagas@novotelyia.com',
            'role' => 'admin_staff',
            'is_active' => true,
        ]);
        $this->foSpvPeerEmpA = Employee::withoutGlobalScopes()->create([
            'company_id' => $this->companyA->id,
            'user_id' => $this->foSpvPeerUserA->id,
            'department_id' => $this->foDeptA->id,
            'manager_id' => $this->foManagerEmpA->id,
            'position' => 'Shift Supervisor',
            'join_date' => '2023-04-01',
            'status' => 'active',
        ]);

        $this->foStaffUserA = User::factory()->create([
            'company_id' => $this->companyA->id,
            'name' => 'Citra FO Agent',
            'username' => 'p2_citra_fo',
            'email' => 'p2.citra@novotelyia.com',
            'avatar_path' => 'branding/avatars/citra.webp',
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
            'phone' => '+6281234567890',
            'status' => 'active',
        ]);

        $this->hkStaffUserA = User::factory()->create([
            'company_id' => $this->companyA->id,
            'name' => 'Sari HK Attendant',
            'username' => 'p2_sari_hk',
            'email' => 'p2.sari@novotelyia.com',
            'role' => 'user',
            'is_active' => true,
        ]);
        $this->hkStaffEmpA = Employee::withoutGlobalScopes()->create([
            'company_id' => $this->companyA->id,
            'user_id' => $this->hkStaffUserA->id,
            'department_id' => $this->hkDeptA->id,
            'position' => 'Room Attendant',
            'join_date' => '2024-02-15',
            'status' => 'active',
        ]);

        $this->staffUserB = User::factory()->create([
            'company_id' => $this->companyB->id,
            'name' => 'Tenant B Agent',
            'username' => 'p2_tenant_b',
            'email' => 'p2.tenantb@mercure.test',
            'role' => 'user',
            'is_active' => true,
        ]);
        $this->staffEmpB = Employee::withoutGlobalScopes()->create([
            'company_id' => $this->companyB->id,
            'user_id' => $this->staffUserB->id,
            'department_id' => $this->deptB->id,
            'position' => 'Front Desk B',
            'join_date' => '2024-03-01',
            'status' => 'active',
        ]);
    }

    public function test_staff_directory_supports_multi_tag_combined_filters_and_pagination_query_string(): void
    {
        $this->foStaffEmpA->tags()->sync([$this->tagFirstAiderA->id, $this->tagDwA->id]);
        $this->hkStaffEmpA->tags()->sync([$this->tagFireWardenA->id]);

        // Create 26 additional tagged FO staff so pagination (> 24 per page) activates
        for ($i = 1; $i <= 26; $i++) {
            $u = User::factory()->create([
                'company_id' => $this->companyA->id,
                'name' => sprintf('Paginated FO Staff %02d', $i),
                'username' => sprintf('paginated_fo_%02d', $i),
                'email' => sprintf('paginated.fo.%02d@novotelyia.com', $i),
                'role' => 'user',
                'is_active' => true,
            ]);
            $emp = Employee::withoutGlobalScopes()->create([
                'company_id' => $this->companyA->id,
                'user_id' => $u->id,
                'department_id' => $this->foDeptA->id,
                'position' => 'Bellboy',
                'join_date' => '2025-01-01',
                'status' => 'active',
            ]);
            $emp->tags()->sync([$this->tagFirstAiderA->id]);
        }

        // 1. Multi-select tag_ids[] filters across FO and HK for admin_hr
        $multiResp = $this->actingAs($this->hrUserA)
            ->get(route('staff.index', ['tag_ids' => [$this->tagDwA->id, $this->tagFireWardenA->id]]));

        $multiResp->assertOk()
            ->assertSee('Citra FO Agent')
            ->assertSee('Sari HK Attendant')
            ->assertDontSee('Paginated FO Staff 01');

        // 2. Combined filter (tag_ids[] + department_id + search) + pagination preserves query string
        $page1Html = $this->actingAs($this->hrUserA)
            ->get(route('staff.index', [
                'tag_ids' => [$this->tagFirstAiderA->id],
                'department_id' => $this->foDeptA->id,
                'search' => 'Paginated FO Staff',
            ]))
            ->assertOk()
            ->getContent();

        $this->assertStringContainsString('Paginated FO Staff 01', $page1Html);
        $this->assertStringNotContainsString('Paginated FO Staff 26', $page1Html);
        $this->assertStringNotContainsString('Sari HK Attendant', $page1Html);
        $this->assertStringContainsString('page=2', $page1Html);
        $this->assertStringContainsString('tag_ids', $page1Html);

        $page2Html = $this->actingAs($this->hrUserA)
            ->get(route('staff.index', [
                'tag_ids' => [$this->tagFirstAiderA->id],
                'department_id' => $this->foDeptA->id,
                'search' => 'Paginated FO Staff',
                'page' => 2,
            ]))
            ->assertOk()
            ->getContent();

        $this->assertStringContainsString('Paginated FO Staff 25', $page2Html);
        $this->assertStringContainsString('Paginated FO Staff 26', $page2Html);
        $this->assertStringNotContainsString('Paginated FO Staff 01', $page2Html);
    }

    public function test_tag_filter_preserves_strict_department_rank_and_tenant_isolation_for_manager_and_admin_staff(): void
    {
        // Attach HOD / FIRST_AIDER across FO lower-rank, FO higher-rank (HR), HK staff, and foreign tenant
        $this->foStaffEmpA->tags()->sync([$this->tagFirstAiderA->id, $this->tagHodA->id]);
        $this->hrEmpA->tags()->sync([$this->tagFirstAiderA->id, $this->tagHodA->id]);
        $this->foManagerEmpA->tags()->sync([$this->tagFirstAiderA->id, $this->tagHodA->id]);
        $this->hkStaffEmpA->tags()->sync([$this->tagFirstAiderA->id, $this->tagHodA->id]);
        $this->staffEmpB->tags()->sync([$this->tagFirstAiderB->id]);

        // admin_staff filtering by FIRST_AIDER + HOD must ONLY see FO user/admin_staff, never FO Manager, Admin HR, HK, or Tenant B
        $spvHtml = $this->actingAs($this->foSpvUserA)
            ->get(route('staff.index', ['tag_ids' => [$this->tagFirstAiderA->id, $this->tagHodA->id]]))
            ->assertOk()
            ->getContent();

        $this->assertStringContainsString('Citra FO Agent', $spvHtml);
        $this->assertStringNotContainsString('Hendra FO Manager', $spvHtml);
        $this->assertStringNotContainsString('Dewi HRD', $spvHtml);
        $this->assertStringNotContainsString('Sari HK Attendant', $spvHtml);
        $this->assertStringNotContainsString('Tenant B Agent', $spvHtml);

        // Manager filtering by FIRST_AIDER + foreign Tenant B tag ID must NOT leak HK, Admin HR, or Tenant B
        $mgrHtml = $this->actingAs($this->foManagerUserA)
            ->get(route('staff.index', ['tag_ids' => [$this->tagFirstAiderA->id, $this->tagFirstAiderB->id]]))
            ->assertOk()
            ->getContent();

        $this->assertStringContainsString('Citra FO Agent', $mgrHtml);
        $this->assertStringNotContainsString('Dewi HRD', $mgrHtml);
        $this->assertStringNotContainsString('Sari HK Attendant', $mgrHtml);
        $this->assertStringNotContainsString('Tenant B Agent', $mgrHtml);
    }

    public function test_employee_detail_endpoint_returns_complete_non_sensitive_profile_rbac_flags_and_blocks_idor(): void
    {
        $this->foStaffEmpA->tags()->sync([
            $this->tagFirstAiderA->id,
            $this->tagFireWardenA->id,
            $this->tagDwA->id,
            $this->tagCasA->id,
        ]);

        // 1. admin_hr sees complete non-sensitive profile + full tags + can_update=true + can_delete=true
        $hrResp = $this->actingAs($this->hrUserA)
            ->getJson(route('staff.show', $this->foStaffEmpA))
            ->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('data.name', 'Citra FO Agent')
            ->assertJsonPath('data.email', 'p2.citra@novotelyia.com')
            ->assertJsonPath('data.username', 'p2_citra_fo')
            ->assertJsonPath('data.position', 'Guest Service Agent')
            ->assertJsonPath('data.department_code', 'FO')
            ->assertJsonPath('data.manager_name', 'Hendra FO Manager')
            ->assertJsonPath('data.join_date', '2024-01-10')
            ->assertJsonPath('data.phone', '+6281234567890')
            ->assertJsonPath('data.role', 'user')
            ->assertJsonPath('data.status', 'active')
            ->assertJsonPath('data.is_active', true)
            ->assertJsonPath('data.avatar_url', asset('storage/branding/avatars/citra.webp'))
            ->assertJsonPath('data.can_update', true)
            ->assertJsonPath('data.can_delete', true)
            ->assertJsonCount(4, 'data.tags');

        $rawPayload = json_encode($hrResp->json(), JSON_UNESCAPED_SLASHES);
        $this->assertStringContainsString('branding/avatars/citra.webp', $rawPayload);
        $this->assertStringNotContainsString('"password"', $rawPayload);
        $this->assertStringNotContainsString('remember_token', $rawPayload);
        $this->assertStringNotContainsString('google_id', $rawPayload);
        $this->assertStringNotContainsString('two_factor_secret', $rawPayload);
        $this->assertStringNotContainsString('"nik"', $rawPayload);

        // 2. admin_staff viewing equal-rank peer in own department -> can view, but can_update=false & can_delete=false
        $this->actingAs($this->foSpvUserA)
            ->getJson(route('staff.show', $this->foSpvPeerEmpA))
            ->assertOk()
            ->assertJsonPath('data.can_update', false)
            ->assertJsonPath('data.can_delete', false)
            ->assertJsonPath('data.edit_url', null)
            ->assertJsonPath('data.delete_url', null);

        // 3. admin_staff viewing self -> can_update=true, can_delete=false (cannot delete self)
        $this->actingAs($this->foSpvUserA)
            ->getJson(route('staff.show', $this->foSpvEmpA))
            ->assertOk()
            ->assertJsonPath('data.can_update', true)
            ->assertJsonPath('data.can_delete', false);

        // 4. IDOR protections (HTTP 403)
        $this->actingAs($this->foSpvUserA)->getJson(route('staff.show', $this->foManagerEmpA))->assertForbidden();
        $this->actingAs($this->foSpvUserA)->getJson(route('staff.show', $this->hkStaffEmpA))->assertForbidden();
        $this->actingAs($this->foManagerUserA)->getJson(route('staff.show', $this->hrEmpA))->assertForbidden();
        $this->actingAs($this->foManagerUserA)->getJson(route('staff.show', $this->hkStaffEmpA))->assertForbidden();
        $this->actingAs($this->hrUserA)->getJson(route('staff.show', $this->staffEmpB))->assertForbidden();
        $this->actingAs($this->foStaffUserA)->getJson(route('staff.show', $this->foStaffEmpA))->assertForbidden();
    }

    public function test_staff_directory_renders_list_card_toggle_modals_card_overflow_tags_and_avoids_n_plus_one(): void
    {
        $this->foStaffEmpA->tags()->sync([
            $this->tagFirstAiderA->id,
            $this->tagFireWardenA->id,
            $this->tagDwA->id,
            $this->tagCasA->id,
        ]);

        // Seed 12 extra employees to confirm eager loading stays within strict query budget
        for ($i = 1; $i <= 12; $i++) {
            $u = User::factory()->create([
                'company_id' => $this->companyA->id,
                'name' => 'Bulk Agent '.$i,
                'username' => 'bulk_agent_'.$i,
                'email' => "bulk.agent.{$i}@novotelyia.com",
                'role' => 'user',
                'is_active' => true,
            ]);
            $emp = Employee::withoutGlobalScopes()->create([
                'company_id' => $this->companyA->id,
                'user_id' => $u->id,
                'department_id' => $this->foDeptA->id,
                'manager_id' => $this->foManagerEmpA->id,
                'position' => 'Agent',
                'join_date' => '2025-01-01',
                'status' => 'active',
            ]);
            $emp->tags()->sync([$this->tagFirstAiderA->id]);
        }

        $conn = DB::connection();
        $conn->flushQueryLog();
        $conn->enableQueryLog();

        $html = $this->actingAs($this->hrUserA)
            ->get(route('staff.index'))
            ->assertOk()
            ->getContent();

        $queries = $conn->getQueryLog();
        $conn->disableQueryLog();

        $this->assertLessThanOrEqual(14, count($queries), 'GET /staff exceeded expected eager-loaded query budget.');

        // Toggle controls + localStorage persistence + modals + clickable name triggers in both List and Card views
        $this->assertStringContainsString('oatcake_staff_view_mode', $html);
        $this->assertStringContainsString('staff-view-mode-list', $html);
        $this->assertStringContainsString('staff-view-mode-card', $html);
        $this->assertStringContainsString('staff-list-view', $html);
        $this->assertStringContainsString('staff-card-view', $html);
        $this->assertStringContainsString('staff-detail-modal', $html);
        $this->assertStringContainsString('staff-tag-filter-modal', $html);
        $this->assertStringContainsString('data-staff-detail-trigger="list"', $html);
        $this->assertStringContainsString('data-staff-detail-trigger="card"', $html);
        $this->assertStringContainsString(route('staff.show', $this->foStaffEmpA), $html);
        $this->assertStringContainsString('branding/avatars/citra.webp', $html);
        // 4 tags on Citra -> 3 visible + "+1" overflow badge on Card
        $this->assertStringContainsString('+1', $html);

        // Card view section must NOT contain Edit or Delete buttons on the card surface
        $cardStart = strpos($html, 'id="staff-card-view"');
        $detailModalStart = strpos($html, 'staff-detail-modal');
        $this->assertNotFalse($cardStart);
        $this->assertNotFalse($detailModalStart);
        $cardSection = substr($html, $cardStart, $detailModalStart - $cardStart);
        $this->assertStringNotContainsString(route('staff.edit', $this->foStaffEmpA), $cardSection);
        $this->assertStringNotContainsString('openDeleteModal(', $cardSection);
    }
}
