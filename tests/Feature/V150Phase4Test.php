<?php

namespace Tests\Feature;

use App\Models\Attendance;
use App\Models\BroadcastMessage;
use App\Models\BroadcastMessageRecipient;
use App\Models\Company;
use App\Models\Department;
use App\Models\Employee;
use App\Models\PushSubscription;
use App\Models\Shift;
use App\Models\User;
use App\Models\UserNotification;
use App\Models\UserNotificationPreference;
use App\Models\WorkSchedule;
use App\Services\WebPushService;
use App\Support\WebPushNotificationRegistry;
use Carbon\Carbon;
use Database\Seeders\CompanySeeder;
use Database\Seeders\NovotelOrganizationSeeder;
use Database\Seeders\NovotelShiftSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request as HttpClientRequest;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class V150Phase4Test extends TestCase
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
        $endpoint = "https://fcm.googleapis.com/fcm/send/v150-p4-{$suffix}-{$user->id}";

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
     *     hotelA: Company,
     *     hotelB: Company,
     *     foDeptA: Department,
     *     hkDeptA: Department,
     *     shiftMO: Shift,
     *     shiftNI: Shift,
     *     adminUser: User,
     *     managerUser: User,
     *     managerEmp: Employee,
     *     adminStaffUser: User,
     *     foStaffUser: User,
     *     foStaffEmp: Employee,
     *     hkStaffUser: User,
     *     hkStaffEmp: Employee,
     *     tenantBUser: User,
     *     tenantBEmp: Employee
     * }
     */
    private function seedFixture(): array
    {
        $this->seed([
            CompanySeeder::class,
            NovotelOrganizationSeeder::class,
            NovotelShiftSeeder::class,
        ]);

        $hotelA = Company::where('code', 'NOVOTEL-YIA')->firstOrFail();
        $hotelA->update(['timezone' => 'Asia/Jakarta', 'latitude' => -7.9048250, 'longitude' => 110.0572110, 'geofence_radius_meters' => 150]);

        $hotelB = Company::create([
            'code' => 'MERCURE-SBY',
            'name' => 'Mercure Surabaya',
            'latitude' => '-7.2856000',
            'longitude' => '112.7421000',
            'geofence_radius_meters' => 150,
            'accent_color' => '#7C3AED',
            'timezone' => 'Asia/Jakarta',
            'is_active' => true,
        ]);

        $foDeptA = Department::withoutGlobalScopes()->where('company_id', $hotelA->id)->where('code', 'FO')->firstOrFail();
        $hkDeptA = Department::withoutGlobalScopes()->where('company_id', $hotelA->id)->where('code', 'HK')->firstOrFail();
        $foDeptB = Department::withoutGlobalScopes()->create([
            'company_id' => $hotelB->id,
            'code' => 'FO',
            'name' => 'FO Mercure',
            'is_operational' => true,
            'min_staff_per_shift' => 1,
            'is_executive_oversight' => false,
        ]);

        $shiftMO = Shift::withoutGlobalScopes()->where('company_id', $hotelA->id)->where('code', 'MO')->firstOrFail();
        $shiftNI = Shift::withoutGlobalScopes()->where('company_id', $hotelA->id)->where('code', 'NI')->firstOrFail();

        $makeUser = fn (Company $c, string $name, string $username, string $email, string $role) => User::create([
            'company_id' => $c->id,
            'name' => $name,
            'username' => $username,
            'email' => $email,
            'password' => Hash::make('Password123!'),
            'role' => $role,
            'is_active' => true,
            'locale' => 'id',
        ]);

        $makeEmp = fn (Company $c, User $u, Department $d, string $pos, ?Employee $mgr = null) => Employee::withoutGlobalScopes()->create([
            'company_id' => $c->id,
            'user_id' => $u->id,
            'department_id' => $d->id,
            'manager_id' => $mgr?->id,
            'position' => $pos,
            'join_date' => '2025-01-01',
            'status' => 'active',
        ]);

        // Admin HR intentionally without Employee/department to test 422 on department scope
        $adminUser = $makeUser($hotelA, 'Clara HR', 'clara_hr_p4', 'clara.p4@novotel-yia.com', 'admin_hr');
        $managerUser = $makeUser($hotelA, 'Arif Manager', 'arif_mgr_p4', 'arif.p4@novotel-yia.com', 'manager');
        $managerEmp = $makeEmp($hotelA, $managerUser, $foDeptA, 'FO Manager');
        $adminStaffUser = $makeUser($hotelA, 'Budi Supervisor', 'budi_sup_p4', 'budi.p4@novotel-yia.com', 'admin_staff');
        $makeEmp($hotelA, $adminStaffUser, $foDeptA, 'FO Supervisor', $managerEmp);
        $foStaffUser = $makeUser($hotelA, 'Nadia FO', 'nadia_fo_p4', 'nadia.p4@novotel-yia.com', 'user');
        $foStaffEmp = $makeEmp($hotelA, $foStaffUser, $foDeptA, 'GSA', $managerEmp);
        $hkStaffUser = $makeUser($hotelA, 'Dina HK', 'dina_hk_p4', 'dina.p4@novotel-yia.com', 'user');
        $hkStaffEmp = $makeEmp($hotelA, $hkStaffUser, $hkDeptA, 'Room Attendant');
        $tenantBUser = $makeUser($hotelB, 'Sinta Mercure', 'sinta_b_p4', 'sinta.p4@mercure-sby.com', 'user');
        $tenantBEmp = $makeEmp($hotelB, $tenantBUser, $foDeptB, 'GSA Mercure');

        return compact(
            'hotelA',
            'hotelB',
            'foDeptA',
            'hkDeptA',
            'shiftMO',
            'shiftNI',
            'adminUser',
            'managerUser',
            'managerEmp',
            'adminStaffUser',
            'foStaffUser',
            'foStaffEmp',
            'hkStaffUser',
            'hkStaffEmp',
            'tenantBUser',
            'tenantBEmp'
        );
    }

    public function test_rbac_recipient_search_and_target_scoping_exclude_sender_and_isolate_tenant(): void
    {
        $f = $this->seedFixture();

        // user and admin_staff get 403 and do NOT see Broadcast tab
        foreach ([$f['foStaffUser'], $f['adminStaffUser']] as $blocked) {
            $this->actingAs($blocked)
                ->getJson(route('notifications.broadcasts.recipients', ['q' => '@nadia']))
                ->assertForbidden();

            $this->actingAs($blocked)
                ->postJson(route('notifications.broadcasts.store'), [
                    'body' => 'Unauthorized',
                    'target_scope' => 'company',
                    'trigger_mode' => 'immediate',
                ])
                ->assertForbidden();

            $html = $this->actingAs($blocked)->get(route('dashboard'))->assertOk()->getContent();
            $this->assertStringNotContainsString('data-broadcast-tab', $html);
        }

        // Manager sees Broadcast tab and searches @username isolated to company & excluding self
        $managerHtml = $this->actingAs($f['managerUser'])->get(route('dashboard'))->assertOk()->getContent();
        $this->assertStringContainsString('data-broadcast-tab', $managerHtml);
        $this->assertStringContainsString('data-broadcast-panel', $managerHtml);
        $this->assertStringContainsString('data-broadcast-viewer-modal', $managerHtml);

        $search = $this->actingAs($f['managerUser'])
            ->getJson(route('notifications.broadcasts.recipients', ['q' => '@']))
            ->assertOk();
        $foundUsernames = array_column($search->json('recipients'), 'username');
        $this->assertContains('nadia_fo_p4', $foundUsernames);
        $this->assertContains('dina_hk_p4', $foundUsernames);
        $this->assertNotContains('arif_mgr_p4', $foundUsernames);
        $this->assertNotContains('sinta_b_p4', $foundUsernames);

        $narrow = $this->actingAs($f['managerUser'])
            ->getJson(route('notifications.broadcasts.recipients', ['q' => '@dina']))
            ->assertOk();
        $this->assertSame(['dina_hk_p4'], array_column($narrow->json('recipients'), 'username'));

        // Department broadcast excludes sender and HK staff
        $deptResp = $this->actingAs($f['managerUser'])
            ->postJson(route('notifications.broadcasts.store'), [
                'body' => 'Briefing FO hari ini',
                'target_scope' => 'department',
                'trigger_mode' => 'immediate',
            ])
            ->assertCreated();
        $deptBroadcastId = $deptResp->json('broadcast_id');
        $deptRecipientIds = BroadcastMessageRecipient::withoutGlobalScopes()
            ->where('broadcast_message_id', $deptBroadcastId)
            ->pluck('user_id')
            ->all();
        $this->assertContains($f['foStaffUser']->id, $deptRecipientIds);
        $this->assertContains($f['adminStaffUser']->id, $deptRecipientIds);
        $this->assertNotContains($f['managerUser']->id, $deptRecipientIds);
        $this->assertNotContains($f['hkStaffUser']->id, $deptRecipientIds);
        $this->assertNotContains($f['tenantBUser']->id, $deptRecipientIds);

        // Manager IS allowed to send company-wide broadcast (excludes sender & tenant B)
        $companyResp = $this->actingAs($f['managerUser'])
            ->postJson(route('notifications.broadcasts.store'), [
                'body' => 'Info seluruh hotel',
                'target_scope' => 'company',
                'trigger_mode' => 'immediate',
            ])
            ->assertCreated();
        $compRecipientIds = BroadcastMessageRecipient::withoutGlobalScopes()
            ->where('broadcast_message_id', $companyResp->json('broadcast_id'))
            ->pluck('user_id')
            ->all();
        $this->assertContains($f['foStaffUser']->id, $compRecipientIds);
        $this->assertContains($f['hkStaffUser']->id, $compRecipientIds);
        $this->assertNotContains($f['managerUser']->id, $compRecipientIds);
        $this->assertNotContains($f['tenantBUser']->id, $compRecipientIds);

        // Admin without department gets 422 on department scope
        $this->actingAs($f['adminUser'])
            ->postJson(route('notifications.broadcasts.store'), [
                'body' => 'No dept',
                'target_scope' => 'department',
                'trigger_mode' => 'immediate',
            ])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['target_scope']);

        // Specific scope rejects cross-tenant or sender-only target with 422
        $this->actingAs($f['managerUser'])
            ->postJson(route('notifications.broadcasts.store'), [
                'body' => 'Invalid target',
                'target_scope' => 'specific',
                'trigger_mode' => 'immediate',
                'recipient_user_ids' => [$f['tenantBUser']->id, $f['managerUser']->id],
            ])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['recipient_user_ids']);
    }

    public function test_immediate_broadcast_bypasses_disabled_preferences_and_uses_default_title_fallback(): void
    {
        $f = $this->seedFixture();
        Http::fake(['https://fcm.googleapis.com/*' => Http::response('', 201)]);

        $sub = $this->createSubscriptionFor($f['foStaffUser'], 'imm');
        UserNotificationPreference::create([
            'user_id' => $f['foStaffUser']->id,
            'web_push_preferences' => [
                WebPushNotificationRegistry::MODULE_PERSONAL_LEAVE => false,
                WebPushNotificationRegistry::MODULE_ROSTER_SCHEDULE => false,
                WebPushNotificationRegistry::MODULE_BROADCAST_MESSAGE => false,
            ],
        ]);

        $resp = $this->actingAs($f['managerUser'])
            ->postJson(route('notifications.broadcasts.store'), [
                'title' => '',
                'body' => 'Rapat darurat di lobi jam 14:00.',
                'target_scope' => 'specific',
                'trigger_mode' => 'immediate',
                'recipient_user_ids' => [$f['foStaffUser']->id],
            ])
            ->assertCreated()
            ->assertJsonPath('delivered_count', 1)
            ->assertJsonPath('pending_count', 0);

        $broadcastId = $resp->json('broadcast_id');
        $notif = UserNotification::withoutGlobalScopes()
            ->where('user_id', $f['foStaffUser']->id)
            ->where('category', 'broadcast_message')
            ->firstOrFail();

        $this->assertSame(__('pwa.broadcast_default_title'), $notif->title);
        $this->assertSame($broadcastId, (int) ($notif->meta['broadcast_message_id'] ?? 0));
        $this->assertNotNull($notif->pushed_at);
        Http::assertSent(fn (HttpClientRequest $req): bool => $req->url() === $sub->endpoint);

        // GET /notifications exposes broadcast_message_id for clicking to open modal
        $inbox = $this->actingAs($f['foStaffUser'])->getJson(route('notifications.index'))->assertOk();
        $this->assertSame($broadcastId, $inbox->json('notifications.0.broadcast_message_id'));
    }

    public function test_after_clock_in_regular_and_outside_with_anti_leak_and_multi_queue_read_sync(): void
    {
        Storage::fake('local');
        Carbon::setTestNow(Carbon::create(2026, 12, 25, 6, 30, 0, 'Asia/Jakarta'));
        $f = $this->seedFixture();
        Http::fake(['https://fcm.googleapis.com/*' => Http::response('', 201)]);

        $subFo = $this->createSubscriptionFor($f['foStaffUser'], 'ci-fo');
        $subHk = $this->createSubscriptionFor($f['hkStaffUser'], 'ci-hk');

        WorkSchedule::withoutGlobalScopes()->create([
            'company_id' => $f['hotelA']->id,
            'employee_id' => $f['foStaffEmp']->id,
            'shift_id' => $f['shiftMO']->id,
            'schedule_date' => '2026-12-25',
            'status' => 'published',
        ]);
        WorkSchedule::withoutGlobalScopes()->create([
            'company_id' => $f['hotelA']->id,
            'employee_id' => $f['hkStaffEmp']->id,
            'shift_id' => $f['shiftMO']->id,
            'schedule_date' => '2026-12-25',
            'status' => 'published',
        ]);

        // Two broadcasts queued for after_clock_in
        $b1Id = $this->actingAs($f['managerUser'])
            ->postJson(route('notifications.broadcasts.store'), [
                'title' => 'Pesan Pertama',
                'body' => 'Cek kesiapan counter pagi.',
                'target_scope' => 'specific',
                'trigger_mode' => 'after_clock_in',
                'recipient_user_ids' => [$f['foStaffUser']->id, $f['hkStaffUser']->id],
            ])
            ->assertCreated()
            ->assertJsonPath('delivered_count', 0)
            ->assertJsonPath('pending_count', 2)
            ->json('broadcast_id');

        $b2Id = $this->actingAs($f['managerUser'])
            ->postJson(route('notifications.broadcasts.store'), [
                'title' => 'Pesan Kedua',
                'body' => 'VIP check-in jam 11:00.',
                'target_scope' => 'specific',
                'trigger_mode' => 'after_clock_in',
                'recipient_user_ids' => [$f['foStaffUser']->id],
            ])
            ->assertCreated()
            ->assertJsonPath('pending_count', 1)
            ->json('broadcast_id');

        // Anti-leak: pending recipients CANNOT read broadcast before clocking in & ZERO UserNotifications exist
        $this->assertSame(0, UserNotification::withoutGlobalScopes()->count());
        $this->actingAs($f['foStaffUser'])->getJson(route('notifications.broadcasts.show', $b1Id))->assertForbidden();
        $this->actingAs($f['tenantBUser'])->getJson(route('notifications.broadcasts.show', $b1Id))->assertForbidden();

        // FO staff clocks in normally -> BOTH broadcasts delivered atomically in chronological order!
        Carbon::setTestNow(Carbon::create(2026, 12, 25, 6, 55, 0, 'Asia/Jakarta'));
        $clockInResp = $this->actingAs($f['foStaffUser'])
            ->postJson(route('attendance.clockIn'), [
                'latitude' => -7.9048250,
                'longitude' => 110.0572110,
                'photo' => UploadedFile::fake()->image('in.jpg'),
            ])
            ->assertOk();

        $triggeredFo = $clockInResp->json('triggered_broadcasts');
        $this->assertCount(2, $triggeredFo);
        $this->assertSame([$b1Id, $b2Id], array_column($triggeredFo, 'broadcast_message_id'));
        $this->assertSame(2, UserNotification::withoutGlobalScopes()->where('user_id', $f['foStaffUser']->id)->count());
        Http::assertSent(fn (HttpClientRequest $req): bool => $req->url() === $subFo->endpoint);

        // Reading broadcast 1 marks BOTH broadcast recipient & UserNotification as read
        $showResp = $this->actingAs($f['foStaffUser'])
            ->getJson(route('notifications.broadcasts.show', $b1Id))
            ->assertOk()
            ->assertJsonPath('unread_count', 1);
        $this->assertNotNull($showResp->json('broadcast.read_at'));

        // HK staff clocks in OUTSIDE geofence -> broadcast 1 triggered!
        $outsideResp = $this->actingAs($f['hkStaffUser'])
            ->postJson(route('attendance.clockInOutside'), [
                'latitude' => -7.795580,
                'longitude' => 110.369490,
                'outside_category' => 'client_visit',
                'outside_location_name' => 'Bandara YIA',
                'notes' => 'Penjemputan tamu VIP pagi',
                'photo' => UploadedFile::fake()->image('out.jpg'),
            ])
            ->assertCreated();

        $triggeredHk = $outsideResp->json('triggered_broadcasts');
        $this->assertCount(1, $triggeredHk);
        $this->assertSame($b1Id, $triggeredHk[0]['broadcast_message_id']);
        Http::assertSent(fn (HttpClientRequest $req): bool => $req->url() === $subHk->endpoint);
    }

    public function test_after_clock_out_overnight_shift_fallback_immediate_and_daily_expiration(): void
    {
        Storage::fake('local');
        $f = $this->seedFixture();
        Http::fake(['https://fcm.googleapis.com/*' => Http::response('', 201)]);

        $this->createSubscriptionFor($f['foStaffUser'], 'co-fo');
        $this->createSubscriptionFor($f['hkStaffUser'], 'co-hk');

        // 1. Daily expiration: broadcast created yesterday NEVER triggers today
        Carbon::setTestNow(Carbon::create(2026, 12, 24, 9, 0, 0, 'Asia/Jakarta'));
        $expiredId = $this->actingAs($f['managerUser'])
            ->postJson(route('notifications.broadcasts.store'), [
                'title' => 'Pesan Kemarin',
                'body' => 'Sudah kedaluwarsa hari ini.',
                'target_scope' => 'specific',
                'trigger_mode' => 'after_clock_in',
                'recipient_user_ids' => [$f['hkStaffUser']->id],
            ])
            ->assertCreated()
            ->json('broadcast_id');

        // 2. Overnight shift started yesterday (23:00), clocking out today morning (07:00)
        $wsNight = WorkSchedule::withoutGlobalScopes()->create([
            'company_id' => $f['hotelA']->id,
            'employee_id' => $f['foStaffEmp']->id,
            'shift_id' => $f['shiftNI']->id,
            'schedule_date' => '2026-12-24',
            'status' => 'published',
        ]);
        Attendance::withoutGlobalScopes()->create([
            'company_id' => $f['hotelA']->id,
            'employee_id' => $f['foStaffEmp']->id,
            'work_schedule_id' => $wsNight->id,
            'clock_in_at' => Carbon::create(2026, 12, 24, 22, 55, 0, 'Asia/Jakarta'),
            'status' => 'on_time',
        ]);

        // Move to today 06:30 WIB: create after_clock_out broadcast for FO (still open) & check fallback
        Carbon::setTestNow(Carbon::create(2026, 12, 25, 6, 30, 0, 'Asia/Jakarta'));
        $coId = $this->actingAs($f['managerUser'])
            ->postJson(route('notifications.broadcasts.store'), [
                'title' => 'Handover Malam',
                'body' => 'Pastikan log audit diserahkan ke tim pagi.',
                'target_scope' => 'specific',
                'trigger_mode' => 'after_clock_out',
                'recipient_user_ids' => [$f['foStaffUser']->id],
            ])
            ->assertCreated()
            ->assertJsonPath('pending_count', 1)
            ->json('broadcast_id');

        // HK clocks in today -> yesterday's expired broadcast MUST NOT trigger
        WorkSchedule::withoutGlobalScopes()->create([
            'company_id' => $f['hotelA']->id,
            'employee_id' => $f['hkStaffEmp']->id,
            'shift_id' => $f['shiftMO']->id,
            'schedule_date' => '2026-12-25',
            'status' => 'published',
        ]);
        Carbon::setTestNow(Carbon::create(2026, 12, 25, 6, 55, 0, 'Asia/Jakarta'));
        $hkClockIn = $this->actingAs($f['hkStaffUser'])
            ->postJson(route('attendance.clockIn'), [
                'latitude' => -7.9048250,
                'longitude' => 110.0572110,
                'photo' => UploadedFile::fake()->image('hk-in.jpg'),
            ])
            ->assertOk();
        $this->assertSame([], $hkClockIn->json('triggered_broadcasts'));
        $this->assertDatabaseHas('broadcast_message_recipients', [
            'broadcast_message_id' => $expiredId,
            'user_id' => $f['hkStaffUser']->id,
            'status' => BroadcastMessageRecipient::STATUS_PENDING,
        ]);

        // Fallback immediate: HK ALREADY clocked in today -> new after_clock_in broadcast delivers immediately!
        $fallbackResp = $this->actingAs($f['managerUser'])
            ->postJson(route('notifications.broadcasts.store'), [
                'title' => 'Info Susulan',
                'body' => 'Ada inspeksi kebersihan pukul 10:00.',
                'target_scope' => 'specific',
                'trigger_mode' => 'after_clock_in',
                'recipient_user_ids' => [$f['hkStaffUser']->id],
            ])
            ->assertCreated()
            ->assertJsonPath('delivered_count', 1)
            ->assertJsonPath('pending_count', 0);
        $this->assertDatabaseHas('broadcast_message_recipients', [
            'broadcast_message_id' => $fallbackResp->json('broadcast_id'),
            'user_id' => $f['hkStaffUser']->id,
            'status' => BroadcastMessageRecipient::STATUS_DELIVERED,
            'delivery_mode' => BroadcastMessageRecipient::DELIVERY_FALLBACK_IMMEDIATE,
        ]);

        // FO clocks out from overnight shift at 07:05 -> after_clock_out broadcast triggers!
        Carbon::setTestNow(Carbon::create(2026, 12, 25, 7, 5, 0, 'Asia/Jakarta'));
        $foClockOut = $this->actingAs($f['foStaffUser'])
            ->postJson(route('attendance.clockOut'), [
                'latitude' => -7.9048250,
                'longitude' => 110.0572110,
                'photo' => UploadedFile::fake()->image('fo-out.jpg'),
            ])
            ->assertOk();

        $triggeredCo = $foClockOut->json('triggered_broadcasts');
        $this->assertCount(1, $triggeredCo);
        $this->assertSame($coId, $triggeredCo[0]['broadcast_message_id']);
        $this->assertSame(BroadcastMessageRecipient::DELIVERY_TRIGGERED_CLOCK_OUT, $triggeredCo[0]['delivery_mode']);

        // Broadcast modal HTML contains zero raw bg-white
        $html = $this->actingAs($f['managerUser'])->get(route('dashboard'))->assertOk()->getContent();
        $modalPos = strpos($html, 'data-broadcast-viewer-modal');
        $this->assertNotFalse($modalPos);
        $modalHtml = substr($html, $modalPos, strpos($html, '</dialog>', $modalPos) - $modalPos);
        $this->assertStringNotContainsString('bg-white', $modalHtml);
        $this->assertSame(BroadcastMessage::TRIGGER_AFTER_CLOCK_OUT, BroadcastMessage::findOrFail($coId)->trigger_mode);
    }
}
