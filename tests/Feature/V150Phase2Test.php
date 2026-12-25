<?php

namespace Tests\Feature;

use App\Models\Company;
use App\Models\Department;
use App\Models\Employee;
use App\Models\LeaveType;
use App\Models\PushSubscription;
use App\Models\User;
use App\Models\UserNotification;
use App\Models\UserNotificationPreference;
use App\Services\LeaveApprovalService;
use App\Services\LeaveLedgerService;
use App\Services\LeaveRequestService;
use App\Services\WebPushService;
use App\Support\WebPushNotificationRegistry;
use Carbon\Carbon;
use Database\Seeders\CompanySeeder;
use Database\Seeders\LeaveTypeSeeder;
use Database\Seeders\NovotelOrganizationSeeder;
use Database\Seeders\NovotelShiftSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request as HttpClientRequest;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class V150Phase2Test extends TestCase
{
    use RefreshDatabase;

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    /**
     * @return array{p256dh: string, auth: string}
     */
    private function generateFakePushKeys(): array
    {
        $ec = openssl_pkey_new([
            'curve_name' => 'prime256v1',
            'private_key_type' => OPENSSL_KEYTYPE_EC,
        ]);
        $details = openssl_pkey_get_details($ec)['ec'];
        $rawPub = "\x04"
            .str_pad($details['x'], 32, "\x00", STR_PAD_LEFT)
            .str_pad($details['y'], 32, "\x00", STR_PAD_LEFT);

        return [
            'p256dh' => WebPushService::base64UrlEncode($rawPub),
            'auth' => WebPushService::base64UrlEncode(random_bytes(16)),
        ];
    }

    private function createSubscriptionFor(User $user, string $suffix): PushSubscription
    {
        $keys = $this->generateFakePushKeys();
        $endpoint = "https://fcm.googleapis.com/fcm/send/v150-p2-{$suffix}-{$user->id}";

        return PushSubscription::withoutGlobalScopes()->create([
            'company_id' => $user->company_id,
            'user_id' => $user->id,
            'endpoint' => $endpoint,
            'endpoint_hash' => hash('sha256', $endpoint),
            'public_key' => $keys['p256dh'],
            'auth_token' => $keys['auth'],
            'content_encoding' => 'aes128gcm',
        ]);
    }

    /**
     * @return array{
     *     company: Company,
     *     foDept: Department,
     *     hrDept: Department,
     *     superAdmin: User,
     *     superUser: User,
     *     adminHr: User,
     *     manager: User,
     *     managerEmp: Employee,
     *     adminStaff: User,
     *     staffA: User,
     *     staffAEmp: Employee,
     *     staffB: User,
     *     staffBEmp: Employee,
     *     staffC: User,
     *     staffCEmp: Employee
     * }
     */
    private function seedFixture(): array
    {
        $this->seed([
            CompanySeeder::class,
            NovotelOrganizationSeeder::class,
            NovotelShiftSeeder::class,
            LeaveTypeSeeder::class,
        ]);

        $company = Company::where('code', 'NOVOTEL-YIA')->firstOrFail();
        $foDept = Department::withoutGlobalScopes()->where('company_id', $company->id)->where('code', 'FO')->firstOrFail();
        $hrDept = Department::withoutGlobalScopes()->where('company_id', $company->id)->where('code', 'HR')->firstOrFail();

        $makeUser = fn (string $name, string $username, string $email, string $role, ?int $companyId) => User::create([
            'company_id' => $companyId,
            'name' => $name,
            'username' => $username,
            'email' => $email,
            'password' => Hash::make('Password123!'),
            'role' => $role,
            'is_active' => true,
        ]);

        $superAdmin = $makeUser('Super Admin P2', 'sa_v150_p2', 'sa.v150p2@oatcake.local', 'super_admin', $company->id);
        $superUser = $makeUser('Super User P2', 'su_v150_p2', 'su.v150p2@novotel-yia.com', 'super_user', $company->id);
        $adminHr = $makeUser('Admin HR P2', 'hr_v150_p2', 'hr.v150p2@novotel-yia.com', 'admin_hr', $company->id);
        $manager = $makeUser('Manager FO P2', 'mgr_v150_p2', 'mgr.v150p2@novotel-yia.com', 'manager', $company->id);
        $adminStaff = $makeUser('Admin Staff P2', 'sup_v150_p2', 'sup.v150p2@novotel-yia.com', 'admin_staff', $company->id);
        $staffA = $makeUser('Staff A P2', 'staffa_v150_p2', 'staffa.v150p2@novotel-yia.com', 'user', $company->id);
        $staffB = $makeUser('Staff B P2', 'staffb_v150_p2', 'staffb.v150p2@novotel-yia.com', 'user', $company->id);
        $staffC = $makeUser('Staff C P2', 'staffc_v150_p2', 'staffc.v150p2@novotel-yia.com', 'user', $company->id);

        $managerEmp = Employee::withoutGlobalScopes()->create([
            'company_id' => $company->id,
            'user_id' => $manager->id,
            'department_id' => $foDept->id,
            'position' => 'FO Manager',
            'join_date' => '2024-01-01',
            'status' => 'active',
        ]);

        Employee::withoutGlobalScopes()->create([
            'company_id' => $company->id,
            'user_id' => $adminHr->id,
            'department_id' => $hrDept->id,
            'position' => 'HR Manager',
            'join_date' => '2024-01-01',
            'status' => 'active',
        ]);

        $makeEmp = fn (User $u, string $pos) => Employee::withoutGlobalScopes()->create([
            'company_id' => $company->id,
            'user_id' => $u->id,
            'department_id' => $foDept->id,
            'manager_id' => $managerEmp->id,
            'position' => $pos,
            'join_date' => '2025-01-01',
            'status' => 'active',
        ]);

        $staffAEmp = $makeEmp($staffA, 'GSA A');
        $staffBEmp = $makeEmp($staffB, 'GSA B');
        $staffCEmp = $makeEmp($staffC, 'GSA C');

        return compact(
            'company',
            'foDept',
            'hrDept',
            'superAdmin',
            'superUser',
            'adminHr',
            'manager',
            'managerEmp',
            'adminStaff',
            'staffA',
            'staffAEmp',
            'staffB',
            'staffBEmp',
            'staffC',
            'staffCEmp'
        );
    }

    public function test_new_user_without_preference_row_defaults_to_enabled_for_all_modules(): void
    {
        $f = $this->seedFixture();

        $this->assertDatabaseMissing('user_notification_preferences', ['user_id' => $f['staffA']->id]);

        foreach (array_keys(WebPushNotificationRegistry::all()) as $moduleKey) {
            $this->assertTrue($f['staffA']->allowsWebPush($moduleKey));
        }

        $resp = $this->actingAs($f['staffA'])->getJson(route('notifications.preferences.index'));
        $resp->assertOk()
            ->assertJsonPath('values.'.WebPushNotificationRegistry::MODULE_PERSONAL_LEAVE, true)
            ->assertJsonPath('values.'.WebPushNotificationRegistry::MODULE_ROSTER_SCHEDULE, true)
            ->assertJsonPath('values.'.WebPushNotificationRegistry::MODULE_PERSONAL_ATTENDANCE, true)
            ->assertJsonPath('values.'.WebPushNotificationRegistry::MODULE_BROADCAST_MESSAGE, true);

        $this->assertArrayNotHasKey(
            WebPushNotificationRegistry::MODULE_TEAM_APPROVALS,
            $resp->json('values')
        );
    }

    public function test_disabling_module_blocks_only_webpush_keeps_in_app_and_batches_multi_recipient_without_n_plus_one(): void
    {
        Carbon::setTestNow(Carbon::create(2026, 12, 25, 9, 0, 0, 'Asia/Jakarta'));
        $f = $this->seedFixture();

        Http::fake([
            'https://fcm.googleapis.com/*' => Http::response('', 201),
        ]);

        $subA = $this->createSubscriptionFor($f['staffA'], 'batch');
        $subB = $this->createSubscriptionFor($f['staffB'], 'batch');
        $subC = $this->createSubscriptionFor($f['staffC'], 'batch');

        // Staff A disables roster_schedule WebPush; Staff B & C stay default (enabled)
        $this->actingAs($f['staffA'])
            ->putJson(route('notifications.preferences.update'), [
                'preferences' => [
                    WebPushNotificationRegistry::MODULE_ROSTER_SCHEDULE => false,
                ],
            ])
            ->assertOk()
            ->assertJsonPath('values.'.WebPushNotificationRegistry::MODULE_ROSTER_SCHEDULE, false);

        $conn = DB::connection();
        $conn->flushQueryLog();
        $conn->enableQueryLog();

        $notifications = app(WebPushService::class)->notifyUsers(
            [$f['staffA'], $f['staffB'], $f['staffC']],
            'roster_published',
            'Jadwal Terbit',
            'Jadwal bulan Januari sudah terbit.',
            '/roster',
            [],
            WebPushNotificationRegistry::MODULE_ROSTER_SCHEDULE
        );

        $queries = $conn->getQueryLog();
        $conn->disableQueryLog();

        $this->assertCount(3, $notifications);

        // In-app notifications exist for ALL 3 users
        $notifA = UserNotification::withoutGlobalScopes()->where('user_id', $f['staffA']->id)->firstOrFail();
        $notifB = UserNotification::withoutGlobalScopes()->where('user_id', $f['staffB']->id)->firstOrFail();
        $notifC = UserNotification::withoutGlobalScopes()->where('user_id', $f['staffC']->id)->firstOrFail();

        // Staff A got NO WebPush; Staff B & C DID receive WebPush
        $this->assertNull($notifA->pushed_at);
        $this->assertNotNull($notifB->pushed_at);
        $this->assertNotNull($notifC->pushed_at);

        Http::assertSentCount(2);
        Http::assertNotSent(fn (HttpClientRequest $req): bool => $req->url() === $subA->endpoint);
        Http::assertSent(fn (HttpClientRequest $req): bool => $req->url() === $subB->endpoint);
        Http::assertSent(fn (HttpClientRequest $req): bool => $req->url() === $subC->endpoint);

        // Batch query guarantee: exactly 1 SELECT query for user_notification_preferences and 1 SELECT for push_subscriptions
        $prefQueries = array_filter($queries, fn (array $q): bool => str_starts_with(strtolower(ltrim($q['query'])), 'select') && str_contains($q['query'], 'user_notification_preferences'));
        $subSelectQueries = array_filter($queries, fn (array $q): bool => str_starts_with(strtolower(ltrim($q['query'])), 'select') && str_contains($q['query'], 'push_subscriptions'));
        $this->assertCount(1, $prefQueries, 'Expected exactly 1 batch SELECT query on user_notification_preferences.');
        $this->assertCount(1, $subSelectQueries, 'Expected exactly 1 batch SELECT query on push_subscriptions.');

        // Disambiguation test: LeaveApprovalService::approveTier1 uses team_approvals for HR and personal_leave for applicant
        Http::fake([
            'https://fcm.googleapis.com/*' => Http::response('', 201),
        ]);
        $hrSub = $this->createSubscriptionFor($f['adminHr'], 'hr-t1');
        $staffSub = $this->createSubscriptionFor($f['staffA'], 'staff-t1');

        // HR turns OFF team_approvals; Staff A turns OFF roster_schedule (personal_leave remains ON)
        $this->actingAs($f['adminHr'])
            ->putJson(route('notifications.preferences.update'), [
                'preferences' => [
                    WebPushNotificationRegistry::MODULE_TEAM_APPROVALS => false,
                ],
            ])
            ->assertOk();

        $alType = LeaveType::findByCode('AL', $f['company']->id);
        app(LeaveLedgerService::class)->recordAccrual($f['staffAEmp'], $alType, 12, ['accrual_year' => 2026]);
        $leaveReq = app(LeaveRequestService::class)->submitRequest($f['staffAEmp'], [
            'leave_type_id' => $alType->id,
            'start_date' => '2026-12-28',
            'end_date' => '2026-12-29',
            'reason' => 'Family trip',
        ], null, $f['staffA']);

        // HR got in-app notification for leave_submitted, NO WebPush
        $hrSubmitted = UserNotification::withoutGlobalScopes()
            ->where('user_id', $f['adminHr']->id)
            ->where('category', 'leave_submitted')
            ->first();
        if ($hrSubmitted !== null) {
            $this->assertNull($hrSubmitted->pushed_at);
        }

        app(LeaveApprovalService::class)->approveTier1($leaveReq, $f['manager'], 'Approved by manager');

        $hrTier1 = UserNotification::withoutGlobalScopes()
            ->where('user_id', $f['adminHr']->id)
            ->where('category', 'leave_tier1_approved')
            ->firstOrFail();
        $staffTier1 = UserNotification::withoutGlobalScopes()
            ->where('user_id', $f['staffA']->id)
            ->where('category', 'leave_tier1_approved')
            ->firstOrFail();

        $this->assertNull($hrTier1->pushed_at);
        $this->assertNotNull($staffTier1->pushed_at);

        Http::assertNotSent(fn (HttpClientRequest $req): bool => $req->url() === $hrSub->endpoint);
        Http::assertSent(fn (HttpClientRequest $req): bool => $req->url() === $staffSub->endpoint);
    }

    public function test_role_based_module_visibility_and_strict_notification_panel_location(): void
    {
        $f = $this->seedFixture();

        // 1. Regular user does NOT see team_approvals in JSON or modal HTML and cannot update it
        $userJson = $this->actingAs($f['staffA'])->getJson(route('notifications.preferences.index'));
        $userJson->assertOk();
        $userKeys = array_column($userJson->json('preferences'), 'key');
        $this->assertContains(WebPushNotificationRegistry::MODULE_PERSONAL_LEAVE, $userKeys);
        $this->assertContains(WebPushNotificationRegistry::MODULE_ROSTER_SCHEDULE, $userKeys);
        $this->assertContains(WebPushNotificationRegistry::MODULE_PERSONAL_ATTENDANCE, $userKeys);
        $this->assertContains(WebPushNotificationRegistry::MODULE_BROADCAST_MESSAGE, $userKeys);
        $this->assertNotContains(WebPushNotificationRegistry::MODULE_TEAM_APPROVALS, $userKeys);

        $userDashboardHtml = $this->actingAs($f['staffA'])->get(route('dashboard'))->assertOk()->getContent();
        $this->assertStringContainsString('data-notification-preferences-panel', $userDashboardHtml);
        $this->assertStringNotContainsString('data-notif-pref-row="team_approvals"', $userDashboardHtml);

        $this->actingAs($f['staffA'])
            ->putJson(route('notifications.preferences.update'), [
                'preferences' => [
                    WebPushNotificationRegistry::MODULE_TEAM_APPROVALS => false,
                ],
            ])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['preferences.'.WebPushNotificationRegistry::MODULE_TEAM_APPROVALS]);

        // 2. Profile page does NOT render notification preferences shortcut or panel
        $profileHtml = $this->actingAs($f['staffA'])->get(route('profile.edit'))->assertOk()->getContent();
        $this->assertStringNotContainsString('id="notification-preferences"', $profileHtml);
        $this->assertStringNotContainsString(route('notifications.preferences.index'), $profileHtml);
        // Note: the global app layout contains the notifications modal itself, so confirm the main content slot has no duplicate link/section
        $mainSlotStart = strpos($profileHtml, '<main');
        $mainSlotEnd = strpos($profileHtml, '</main>');
        $mainSlotHtml = ($mainSlotStart !== false && $mainSlotEnd !== false)
            ? substr($profileHtml, $mainSlotStart, $mainSlotEnd - $mainSlotStart)
            : '';
        $this->assertStringNotContainsString('data-notification-preferences-panel', $mainSlotHtml);
        $this->assertStringNotContainsString('data-notif-pref-row=', $mainSlotHtml);

        // 3. Managerial & HR roles DO see and can toggle team_approvals
        foreach ([$f['adminStaff'], $f['manager'], $f['adminHr'], $f['superUser'], $f['superAdmin']] as $actor) {
            $resp = $this->actingAs($actor)->getJson(route('notifications.preferences.index'));
            $resp->assertOk();
            $keys = array_column($resp->json('preferences'), 'key');
            $this->assertContains(
                WebPushNotificationRegistry::MODULE_TEAM_APPROVALS,
                $keys,
                "Role {$actor->role} must see team_approvals."
            );

            $html = $this->actingAs($actor)->get(route('dashboard'))->assertOk()->getContent();
            $this->assertStringContainsString('data-notif-pref-row="team_approvals"', $html);

            $this->actingAs($actor)
                ->putJson(route('notifications.preferences.update'), [
                    'preferences' => [
                        WebPushNotificationRegistry::MODULE_TEAM_APPROVALS => false,
                    ],
                ])
                ->assertOk()
                ->assertJsonPath('values.'.WebPushNotificationRegistry::MODULE_TEAM_APPROVALS, false);
        }
    }

    public function test_broadcast_message_is_strictly_always_on_and_locked_against_tampering(): void
    {
        $f = $this->seedFixture();

        Http::fake([
            'https://fcm.googleapis.com/*' => Http::response('', 201),
        ]);

        $sub = $this->createSubscriptionFor($f['staffA'], 'broadcast');

        // 1. HTTP attempt to disable broadcast_message is rejected with 422
        $this->actingAs($f['staffA'])
            ->putJson(route('notifications.preferences.update'), [
                'preferences' => [
                    WebPushNotificationRegistry::MODULE_BROADCAST_MESSAGE => false,
                ],
            ])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['preferences.'.WebPushNotificationRegistry::MODULE_BROADCAST_MESSAGE]);

        // 2. Unknown module key is rejected with 422
        $this->actingAs($f['staffA'])
            ->putJson(route('notifications.preferences.update'), [
                'preferences' => [
                    'nonexistent_module' => false,
                ],
            ])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['preferences.nonexistent_module']);

        // 3. Even if corrupted directly in DB, always_on forces true everywhere
        UserNotificationPreference::create([
            'user_id' => $f['staffA']->id,
            'web_push_preferences' => [
                WebPushNotificationRegistry::MODULE_BROADCAST_MESSAGE => false,
            ],
        ]);

        $this->assertTrue($f['staffA']->fresh()->allowsWebPush(WebPushNotificationRegistry::MODULE_BROADCAST_MESSAGE));

        $prefResp = $this->actingAs($f['staffA'])->getJson(route('notifications.preferences.index'));
        $prefResp->assertOk()
            ->assertJsonPath('values.'.WebPushNotificationRegistry::MODULE_BROADCAST_MESSAGE, true);

        $broadcastDef = collect($prefResp->json('preferences'))
            ->firstWhere('key', WebPushNotificationRegistry::MODULE_BROADCAST_MESSAGE);
        $this->assertTrue($broadcastDef['always_on']);
        $this->assertTrue($broadcastDef['enabled']);

        // 4. Broadcast WebPush still delivers despite corrupted DB value
        $notif = app(WebPushService::class)->notifyUser(
            $f['staffA']->fresh(),
            'broadcast_message',
            'Pengumuman Penting',
            'Simulasi kebakaran pukul 10:00 WIB.',
            '/dashboard'
        );

        $this->assertNotNull($notif->pushed_at);
        Http::assertSent(fn (HttpClientRequest $req): bool => $req->url() === $sub->endpoint);

        // 5. Modal HTML renders locked disabled switch and Always On badge
        $html = $this->actingAs($f['staffA'])->get(route('dashboard'))->assertOk()->getContent();
        $this->assertStringContainsString('data-notif-pref-row="broadcast_message"', $html);
        $this->assertStringContainsString('data-always-on="true"', $html);
        $this->assertStringContainsString('aria-disabled="true"', $html);
        $this->assertStringContainsString(__('pwa.pref_badge_always_on'), $html);
    }

    public function test_user_can_only_modify_own_preferences_even_when_injecting_other_user_id(): void
    {
        $f = $this->seedFixture();

        $this->actingAs($f['staffA'])
            ->putJson(route('notifications.preferences.update'), [
                'user_id' => $f['staffB']->id,
                'preferences' => [
                    WebPushNotificationRegistry::MODULE_PERSONAL_LEAVE => false,
                ],
            ])
            ->assertOk()
            ->assertJsonPath('values.'.WebPushNotificationRegistry::MODULE_PERSONAL_LEAVE, false);

        // Staff A is updated; Staff B remains completely untouched at default true
        $this->assertFalse($f['staffA']->fresh()->allowsWebPush(WebPushNotificationRegistry::MODULE_PERSONAL_LEAVE));
        $this->assertTrue($f['staffB']->fresh()->allowsWebPush(WebPushNotificationRegistry::MODULE_PERSONAL_LEAVE));
        $this->assertDatabaseMissing('user_notification_preferences', [
            'user_id' => $f['staffB']->id,
        ]);
    }
}
