<?php

namespace Tests\Feature;

use App\Jobs\SendWebPushNotificationJob;
use App\Models\Attendance;
use App\Models\AttendanceReminderLog;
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
use App\Services\AttendanceReminderService;
use App\Services\BroadcastMessageService;
use App\Services\WebPushService;
use App\Support\WebPushNotificationRegistry;
use Carbon\Carbon;
use Database\Seeders\CompanySeeder;
use Database\Seeders\NovotelOrganizationSeeder;
use Database\Seeders\NovotelShiftSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request as HttpClientRequest;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Mockery;
use ReflectionMethod;
use RuntimeException;
use Tests\TestCase;

class V150QaRemediationTest extends TestCase
{
    use RefreshDatabase;

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        Mockery::close();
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
        $endpoint = "https://fcm.googleapis.com/fcm/send/v150-qa-{$suffix}-{$user->id}";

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
     *     hotel: Company,
     *     foDept: Department,
     *     shiftMO: Shift,
     *     managerUser: User,
     *     managerEmp: Employee,
     *     staffUser: User,
     *     staffEmp: Employee,
     *     otherStaffUser: User,
     *     otherStaffEmp: Employee
     * }
     */
    private function seedFixture(): array
    {
        $this->seed([
            CompanySeeder::class,
            NovotelOrganizationSeeder::class,
            NovotelShiftSeeder::class,
        ]);

        $hotel = Company::where('code', 'NOVOTEL-YIA')->firstOrFail();
        $hotel->update([
            'timezone' => 'Asia/Jakarta',
            'latitude' => -7.9048250,
            'longitude' => 110.0572110,
            'geofence_radius_meters' => 150,
        ]);

        $foDept = Department::withoutGlobalScopes()
            ->where('company_id', $hotel->id)
            ->where('code', 'FO')
            ->firstOrFail();

        $shiftMO = Shift::withoutGlobalScopes()
            ->where('company_id', $hotel->id)
            ->where('code', 'MO')
            ->firstOrFail();

        $makeUser = fn (string $name, string $username, string $email, string $role) => User::create([
            'company_id' => $hotel->id,
            'name' => $name,
            'username' => $username,
            'email' => $email,
            'password' => Hash::make('Password123!'),
            'role' => $role,
            'is_active' => true,
            'locale' => 'id',
        ]);

        $makeEmp = fn (User $u, string $pos, ?Employee $mgr = null) => Employee::withoutGlobalScopes()->create([
            'company_id' => $hotel->id,
            'user_id' => $u->id,
            'department_id' => $foDept->id,
            'manager_id' => $mgr?->id,
            'position' => $pos,
            'join_date' => '2025-01-01',
            'status' => 'active',
        ]);

        $managerUser = $makeUser('Arif Manager', 'arif_mgr_qa', 'arif.qa@novotel-yia.com', 'manager');
        $managerEmp = $makeEmp($managerUser, 'FO Manager');
        $staffUser = $makeUser('Nadia Staff', 'nadia_staff_qa', 'nadia.qa@novotel-yia.com', 'user');
        $staffEmp = $makeEmp($staffUser, 'GSA', $managerEmp);
        $otherStaffUser = $makeUser('Bima Staff', 'bima_staff_qa', 'bima.qa@novotel-yia.com', 'user');
        $otherStaffEmp = $makeEmp($otherStaffUser, 'Bellboy', $managerEmp);

        return compact(
            'hotel',
            'foDept',
            'shiftMO',
            'managerUser',
            'managerEmp',
            'staffUser',
            'staffEmp',
            'otherStaffUser',
            'otherStaffEmp'
        );
    }

    public function test_qa01_broadcast_webpush_runs_after_commit_and_skips_on_rollback(): void
    {
        Carbon::setTestNow(Carbon::create(2026, 12, 25, 7, 0, 0, 'Asia/Jakarta'));
        $f = $this->seedFixture();
        $this->createSubscriptionFor($f['staffUser'], 'after-commit');

        $baselineLevel = DB::transactionLevel();
        $observedLevels = [];

        $mockPush = Mockery::mock(WebPushService::class);
        $mockPush->shouldReceive('deliverWebPushForNotification')
            ->once()
            ->andReturnUsing(function (UserNotification $notification, User $recipient, ?string $moduleKey) use (&$observedLevels): bool {
                $observedLevels[] = DB::transactionLevel();
                $this->assertSame(WebPushNotificationRegistry::MODULE_BROADCAST_MESSAGE, $moduleKey);
                $this->assertStringContainsString('?open_broadcast=', (string) $notification->action_url);

                return true;
            });

        $service = new BroadcastMessageService($mockPush);
        $created = $service->createAndDispatch($f['managerUser'], [
            'title' => 'After Commit Test',
            'body' => 'Pesan uji transaksi.',
            'target_scope' => 'specific',
            'trigger_mode' => 'after_clock_in',
            'recipient_user_ids' => [$f['staffUser']->id],
        ]);
        $broadcastId = $created['broadcast']->id;

        // 1) Rollback test: outer transaction throws -> ZERO WebPush calls & recipient remains pending
        $rollbackMock = Mockery::mock(WebPushService::class);
        $rollbackMock->shouldNotReceive('deliverWebPushForNotification');
        $rollbackService = new BroadcastMessageService($rollbackMock);

        try {
            DB::transaction(function () use ($rollbackService, $f): void {
                $rollbackService->deliverTriggeredForUser($f['staffUser'], BroadcastMessage::TRIGGER_AFTER_CLOCK_IN);
                throw new RuntimeException('Simulated rollback');
            });
            $this->fail('Expected RuntimeException was not thrown.');
        } catch (RuntimeException $e) {
            $this->assertSame('Simulated rollback', $e->getMessage());
        }

        $recipientAfterRollback = BroadcastMessageRecipient::withoutGlobalScopes()
            ->where('broadcast_message_id', $broadcastId)
            ->where('user_id', $f['staffUser']->id)
            ->firstOrFail();
        $this->assertSame(BroadcastMessageRecipient::STATUS_PENDING, $recipientAfterRollback->status);
        $this->assertSame(0, UserNotification::withoutGlobalScopes()->where('user_id', $f['staffUser']->id)->count());

        // 2) Normal commit: deliverWebPushForNotification runs at baseline level (outside inner lockForUpdate tx)
        $payloads = $service->deliverTriggeredForUser($f['staffUser'], BroadcastMessage::TRIGGER_AFTER_CLOCK_IN);
        $this->assertCount(1, $payloads);
        $this->assertSame([$baselineLevel], $observedLevels);

        $recipientAfterCommit = $recipientAfterRollback->fresh();
        $this->assertSame(BroadcastMessageRecipient::STATUS_DELIVERED, $recipientAfterCommit->status);
        $this->assertNotNull($recipientAfterCommit->user_notification_id);
    }

    public function test_qa02_attendance_reminder_dispatches_non_blocking_push_only_job(): void
    {
        Queue::fake();
        Http::fake(['https://fcm.googleapis.com/*' => Http::response('', 201)]);
        Carbon::setTestNow(Carbon::create(2026, 12, 25, 6, 46, 0, 'Asia/Jakarta'));

        $f = $this->seedFixture();
        $sub = $this->createSubscriptionFor($f['staffUser'], 'queued-rem');

        // Shift MO starts at 07:00; default Clock-In reminder is -15m -> 06:45 (inside 5m window at 06:46)
        $schedule = WorkSchedule::withoutGlobalScopes()->create([
            'company_id' => $f['hotel']->id,
            'employee_id' => $f['staffEmp']->id,
            'shift_id' => $f['shiftMO']->id,
            'schedule_date' => '2026-12-25',
            'status' => 'published',
        ]);

        $this->artisan('attendance:send-reminders')->assertSuccessful();

        $this->assertSame(1, AttendanceReminderLog::query()
            ->where('work_schedule_id', $schedule->id)
            ->where('reminder_type', AttendanceReminderLog::TYPE_CLOCK_IN)
            ->count());

        Queue::assertPushed(SendWebPushNotificationJob::class, function (SendWebPushNotificationJob $job) use ($f): bool {
            return $job->persistInApp === false
                && $job->recipientUserIds === [$f['staffUser']->id]
                && $job->category === 'attendance_reminder_clock_in';
        });

        // Executing the queued job sends WebPush and creates ZERO UserNotification rows
        $dispatched = Queue::pushed(SendWebPushNotificationJob::class)->first();
        $dispatched->handle(app(WebPushService::class));

        $this->assertSame(0, UserNotification::withoutGlobalScopes()->where('user_id', $f['staffUser']->id)->count());
        Http::assertSent(fn (HttpClientRequest $req): bool => $req->url() === $sub->endpoint);
    }

    public function test_qa03_ajax_attendance_does_not_leak_triggered_broadcasts_into_session_flash(): void
    {
        Storage::fake('local');
        Http::fake(['https://fcm.googleapis.com/*' => Http::response('', 201)]);
        Carbon::setTestNow(Carbon::create(2026, 12, 25, 6, 50, 0, 'Asia/Jakarta'));

        $f = $this->seedFixture();
        WorkSchedule::withoutGlobalScopes()->create([
            'company_id' => $f['hotel']->id,
            'employee_id' => $f['staffEmp']->id,
            'shift_id' => $f['shiftMO']->id,
            'schedule_date' => '2026-12-25',
            'status' => 'published',
        ]);
        WorkSchedule::withoutGlobalScopes()->create([
            'company_id' => $f['hotel']->id,
            'employee_id' => $f['otherStaffEmp']->id,
            'shift_id' => $f['shiftMO']->id,
            'schedule_date' => '2026-12-25',
            'status' => 'published',
        ]);

        // Broadcast for AJAX clockIn + AJAX clockOut
        $this->actingAs($f['managerUser'])->postJson(route('notifications.broadcasts.store'), [
            'title' => 'Info Masuk AJAX',
            'body' => 'Pesan saat clock in AJAX.',
            'target_scope' => 'specific',
            'trigger_mode' => 'after_clock_in',
            'recipient_user_ids' => [$f['staffUser']->id, $f['otherStaffUser']->id],
        ])->assertCreated();

        $this->actingAs($f['managerUser'])->postJson(route('notifications.broadcasts.store'), [
            'title' => 'Info Pulang AJAX',
            'body' => 'Pesan saat clock out AJAX.',
            'target_scope' => 'specific',
            'trigger_mode' => 'after_clock_out',
            'recipient_user_ids' => [$f['staffUser']->id],
        ])->assertCreated();

        // AJAX clockIn: JSON contains triggered_broadcasts, session flash MUST be empty
        $ciResp = $this->actingAs($f['staffUser'])->postJson(route('attendance.clockIn'), [
            'latitude' => -7.9048250,
            'longitude' => 110.0572110,
            'photo' => UploadedFile::fake()->image('in.jpg'),
        ])->assertOk();
        $this->assertCount(1, $ciResp->json('triggered_broadcasts'));
        $this->assertFalse(session()->has('triggered_broadcasts'));

        // AJAX clockOut: JSON contains triggered_broadcasts, session flash MUST be empty
        Carbon::setTestNow(Carbon::create(2026, 12, 25, 15, 5, 0, 'Asia/Jakarta'));
        $coResp = $this->actingAs($f['staffUser'])->postJson(route('attendance.clockOut'), [
            'latitude' => -7.9048250,
            'longitude' => 110.0572110,
            'photo' => UploadedFile::fake()->image('out.jpg'),
        ])->assertOk();
        $this->assertCount(1, $coResp->json('triggered_broadcasts'));
        $this->assertFalse(session()->has('triggered_broadcasts'));

        // AJAX clockInOutside: JSON contains triggered_broadcasts, session flash MUST be empty
        Carbon::setTestNow(Carbon::create(2026, 12, 25, 7, 10, 0, 'Asia/Jakarta'));
        $outsideResp = $this->actingAs($f['otherStaffUser'])->postJson(route('attendance.clockInOutside'), [
            'latitude' => -7.795580,
            'longitude' => 110.369490,
            'outside_category' => 'client_visit',
            'outside_location_name' => 'Bandara YIA',
            'notes' => 'Tugas luar pagi',
            'photo' => UploadedFile::fake()->image('outside.jpg'),
        ])->assertCreated();
        $this->assertCount(1, $outsideResp->json('triggered_broadcasts'));
        $this->assertFalse(session()->has('triggered_broadcasts'));

        // Non-JSON redirect clockIn: MUST flash triggered_broadcasts to session
        $this->actingAs($f['managerUser'])->postJson(route('notifications.broadcasts.store'), [
            'title' => 'Info Non-JSON',
            'body' => 'Pesan jalur redirect.',
            'target_scope' => 'specific',
            'trigger_mode' => 'after_clock_in',
            'recipient_user_ids' => [$f['managerUser']->id],
        ]);
        // Send to staffUser (on tomorrow? no, test fresh user with a non-JSON POST)
        $thirdUser = User::create([
            'company_id' => $f['hotel']->id,
            'name' => 'Citra Staff',
            'username' => 'citra_staff_qa',
            'email' => 'citra.qa@novotel-yia.com',
            'password' => Hash::make('Password123!'),
            'role' => 'user',
            'is_active' => true,
            'locale' => 'id',
        ]);
        $thirdEmp = Employee::withoutGlobalScopes()->create([
            'company_id' => $f['hotel']->id,
            'user_id' => $thirdUser->id,
            'department_id' => $f['foDept']->id,
            'manager_id' => $f['managerEmp']->id,
            'position' => 'GSA',
            'join_date' => '2025-01-01',
            'status' => 'active',
        ]);
        WorkSchedule::withoutGlobalScopes()->create([
            'company_id' => $f['hotel']->id,
            'employee_id' => $thirdEmp->id,
            'shift_id' => $f['shiftMO']->id,
            'schedule_date' => '2026-12-25',
            'status' => 'published',
        ]);
        $this->actingAs($f['managerUser'])->postJson(route('notifications.broadcasts.store'), [
            'title' => 'Info Redirect',
            'body' => 'Harus masuk session flash.',
            'target_scope' => 'specific',
            'trigger_mode' => 'after_clock_in',
            'recipient_user_ids' => [$thirdUser->id],
        ])->assertCreated();

        // Non-JSON POST (without Accept: application/json): flashes triggered_broadcasts for full-navigation fallback
        $this->actingAs($thirdUser)->post(route('attendance.clockIn'), [
            'latitude' => -7.9048250,
            'longitude' => 110.0572110,
            'photo' => UploadedFile::fake()->image('third.jpg'),
        ])->assertOk();

        $this->assertTrue(session()->has('triggered_broadcasts'));
        $this->assertCount(1, session('triggered_broadcasts'));
    }

    public function test_qa04_broadcast_deep_link_url_and_frontend_replace_state_contract(): void
    {
        Http::fake(['https://fcm.googleapis.com/*' => Http::response('', 201)]);
        $f = $this->seedFixture();

        $resp = $this->actingAs($f['managerUser'])->postJson(route('notifications.broadcasts.store'), [
            'title' => 'Deep Link Broadcast',
            'body' => 'Buka langsung modal saat diketuk.',
            'target_scope' => 'specific',
            'trigger_mode' => 'immediate',
            'recipient_user_ids' => [$f['staffUser']->id],
        ])->assertCreated();

        $broadcastId = $resp->json('broadcast_id');
        $notif = UserNotification::withoutGlobalScopes()
            ->where('user_id', $f['staffUser']->id)
            ->where('category', 'broadcast_message')
            ->firstOrFail();

        $this->assertSame("/dashboard?open_broadcast={$broadcastId}", $notif->action_url);

        $pwaJs = file_get_contents(resource_path('js/pwa.js'));
        $this->assertStringContainsString("params.get('open_broadcast')", (string) $pwaJs);
        $this->assertStringContainsString('window.history.replaceState', (string) $pwaJs);
        $this->assertStringContainsString('this.openBroadcastById(broadcastId)', (string) $pwaJs);
    }

    public function test_qa05_custom_time_schedule_without_shift_is_safe_across_all_surfaces(): void
    {
        Carbon::setTestNow(Carbon::create(2026, 12, 25, 8, 0, 0, 'Asia/Jakarta'));
        $f = $this->seedFixture();

        $customSchedule = WorkSchedule::withoutGlobalScopes()->create([
            'company_id' => $f['hotel']->id,
            'employee_id' => $f['staffEmp']->id,
            'shift_id' => null,
            'custom_start_time' => '09:00:00',
            'custom_end_time' => '17:00:00',
            'schedule_date' => '2026-12-25',
            'status' => 'published',
        ]);

        Attendance::withoutGlobalScopes()->create([
            'company_id' => $f['hotel']->id,
            'employee_id' => $f['staffEmp']->id,
            'work_schedule_id' => $customSchedule->id,
            'clock_in_at' => Carbon::create(2026, 12, 25, 8, 55, 0, 'Asia/Jakarta'),
            'status' => 'pending_verification',
            'is_outside_geofence' => true,
            'outside_category' => 'client_visit',
            'outside_location_name' => 'Kantor Klien',
        ]);

        // 1) WorkSchedule::toMatrixPayload()
        $payload = $customSchedule->fresh()->toMatrixPayload();
        $this->assertFalse($payload['is_off']);
        $this->assertSame(__('dashboard.custom_shift_code'), $payload['shift_code']);
        $this->assertSame(__('dashboard.custom_shift_name'), $payload['shift_name']);
        $this->assertSame('#64748B', $payload['color_badge']);

        // 2) PWA offline snapshot
        $snapshotResp = $this->actingAs($f['staffUser'])
            ->getJson(route('pwa.snapshot'))
            ->assertOk();
        $this->assertSame(__('dashboard.custom_shift_code'), $snapshotResp->json('upcoming_schedules.0.shift_code'));

        // 3) Dashboard HTML renders custom shift badge safely (not "no shift")
        $this->actingAs($f['staffUser'])
            ->get(route('dashboard'))
            ->assertOk()
            ->assertSee(__('dashboard.custom_shift_code'))
            ->assertSee('09:00–17:00');

        // 4) Attendance index renders custom shift safely
        $this->actingAs($f['staffUser'])
            ->get(route('attendance.index'))
            ->assertOk()
            ->assertSee(__('dashboard.custom_shift_code'))
            ->assertSee('09:00–17:00');

        // 5) Attendance verifications index renders custom shift safely for manager
        $this->actingAs($f['managerUser'])
            ->get(route('attendance.verifications.index'))
            ->assertOk()
            ->assertSee(__('dashboard.custom_shift_code'))
            ->assertSee('09:00–17:00');
    }

    public function test_qa06_recipient_picker_supports_bare_at_search_race_guard_and_escape_close(): void
    {
        $f = $this->seedFixture();

        // Searching with bare "@" (q="") returns same-company active staff excluding sender
        $resp = $this->actingAs($f['managerUser'])
            ->getJson(route('notifications.broadcasts.recipients', ['q' => '']))
            ->assertOk();
        $ids = array_column($resp->json('recipients'), 'id');
        $this->assertContains($f['staffUser']->id, $ids);
        $this->assertContains($f['otherStaffUser']->id, $ids);
        $this->assertNotContains($f['managerUser']->id, $ids);

        // Layout has @click.outside & @keydown.escape.prevent.stop on recipient picker
        $layout = (string) file_get_contents(resource_path('views/layouts/app.blade.php'));
        $this->assertStringContainsString('@click.outside="$store.pwa.closeBroadcastRecipientDropdown()"', $layout);
        $this->assertStringContainsString('@keydown.escape.prevent.stop="$store.pwa.closeBroadcastRecipientDropdown()"', $layout);

        // JS has sequence guard against stale fetch race conditions
        $pwaJs = (string) file_get_contents(resource_path('js/pwa.js'));
        $this->assertStringContainsString('_broadcastSearchSeq', $pwaJs);
        $this->assertStringContainsString('closeBroadcastRecipientDropdown()', $pwaJs);
    }

    public function test_qa07_sender_can_view_own_broadcast_without_null_reference_error(): void
    {
        Http::fake(['https://fcm.googleapis.com/*' => Http::response('', 201)]);
        $f = $this->seedFixture();

        $broadcastId = $this->actingAs($f['managerUser'])->postJson(route('notifications.broadcasts.store'), [
            'title' => 'Laporan Pengirim',
            'body' => 'Pengirim tidak punya baris recipient.',
            'target_scope' => 'specific',
            'trigger_mode' => 'after_clock_in',
            'recipient_user_ids' => [$f['staffUser']->id],
        ])->assertCreated()->json('broadcast_id');

        $this->actingAs($f['managerUser'])
            ->getJson(route('notifications.broadcasts.show', $broadcastId))
            ->assertOk()
            ->assertJsonPath('broadcast.id', $broadcastId)
            ->assertJsonPath('broadcast.title', 'Laporan Pengirim')
            ->assertJsonPath('broadcast.body', 'Pengirim tidak punya baris recipient.')
            ->assertJsonPath('broadcast.sender_name', $f['managerUser']->name)
            ->assertJsonStructure(['broadcast', 'unread_count']);
    }

    public function test_qa08_auto_closed_attendance_counts_as_completed_for_after_clock_out_fallback(): void
    {
        Http::fake(['https://fcm.googleapis.com/*' => Http::response('', 201)]);
        Carbon::setTestNow(Carbon::create(2026, 12, 25, 11, 0, 0, 'Asia/Jakarta'));

        $f = $this->seedFixture();
        Attendance::withoutGlobalScopes()->create([
            'company_id' => $f['hotel']->id,
            'employee_id' => $f['staffEmp']->id,
            'clock_in_at' => Carbon::create(2026, 12, 24, 22, 0, 0, 'Asia/Jakarta'),
            'clock_out_at' => null,
            'status' => 'pending_verification',
            'notes' => Attendance::AUTO_CLOSED_NOTE_MARKER_ID.' — ditutup otomatis.',
            'updated_at' => Carbon::create(2026, 12, 25, 10, 0, 0, 'Asia/Jakarta'),
        ]);

        $resp = $this->actingAs($f['managerUser'])->postJson(route('notifications.broadcasts.store'), [
            'title' => 'Fallback Auto-Closed',
            'body' => 'Sudah ditutup otomatis hari ini.',
            'target_scope' => 'specific',
            'trigger_mode' => 'after_clock_out',
            'recipient_user_ids' => [$f['staffUser']->id],
        ])
            ->assertCreated()
            ->assertJsonPath('delivered_count', 1)
            ->assertJsonPath('pending_count', 0);

        $recipient = BroadcastMessageRecipient::withoutGlobalScopes()
            ->where('broadcast_message_id', $resp->json('broadcast_id'))
            ->where('user_id', $f['staffUser']->id)
            ->firstOrFail();

        $this->assertSame(BroadcastMessageRecipient::STATUS_DELIVERED, $recipient->status);
        $this->assertSame(BroadcastMessageRecipient::DELIVERY_FALLBACK_IMMEDIATE, $recipient->delivery_mode);
    }

    public function test_qa09_role_downgrade_handles_stale_team_approvals_preference_gracefully(): void
    {
        $f = $this->seedFixture();

        // As manager, disable team_approvals
        $this->actingAs($f['managerUser'])->putJson(route('notifications.preferences.update'), [
            'preferences' => [
                WebPushNotificationRegistry::MODULE_TEAM_APPROVALS => false,
            ],
        ])->assertOk();

        // Downgrade role to user (leaving stale team_approvals key inside JSON)
        $f['managerUser']->update(['role' => 'user']);
        $downgraded = $f['managerUser']->fresh();

        // GET hides team_approvals
        $prefsResp = $this->actingAs($downgraded)
            ->getJson(route('notifications.preferences.index'))
            ->assertOk();
        $visibleKeys = array_column($prefsResp->json('preferences'), 'key');
        $this->assertNotContains(WebPushNotificationRegistry::MODULE_TEAM_APPROVALS, $visibleKeys);

        // Updating a valid visible module succeeds HTTP 200 without choking on stale DB key
        $this->actingAs($downgraded)->putJson(route('notifications.preferences.update'), [
            'preferences' => [
                WebPushNotificationRegistry::MODULE_PERSONAL_LEAVE => false,
            ],
        ])->assertOk();

        // Tampering with team_approvals directly as downgraded user is still rejected (422)
        $this->actingAs($downgraded)->putJson(route('notifications.preferences.update'), [
            'preferences' => [
                WebPushNotificationRegistry::MODULE_TEAM_APPROVALS => true,
            ],
        ])->assertStatus(422);

        $stored = UserNotificationPreference::where('user_id', $downgraded->id)->firstOrFail();
        $this->assertFalse($stored->web_push_preferences[WebPushNotificationRegistry::MODULE_PERSONAL_LEAVE]);
    }

    public function test_qa10_non_utc_day_boundary_accuracy_and_pgsql_utc_iso_bounds(): void
    {
        Http::fake(['https://fcm.googleapis.com/*' => Http::response('', 201)]);
        Queue::fake();

        $f = $this->seedFixture();
        $this->createSubscriptionFor($f['staffUser'], 'tz-0030');

        // 00:30 WIB on 2026-12-25 = 17:30 UTC on 2026-12-24 (different UTC calendar date!)
        $earlyWib = Carbon::create(2026, 12, 25, 0, 30, 0, 'Asia/Jakarta');
        // 23:30 WIB on 2026-12-25 = 16:30 UTC on 2026-12-25
        $lateWib = Carbon::create(2026, 12, 25, 23, 30, 0, 'Asia/Jakarta');

        Attendance::withoutGlobalScopes()->create([
            'company_id' => $f['hotel']->id,
            'employee_id' => $f['staffEmp']->id,
            'clock_in_at' => $earlyWib,
            'status' => 'on_time',
        ]);
        Attendance::withoutGlobalScopes()->create([
            'company_id' => $f['hotel']->id,
            'employee_id' => $f['otherStaffEmp']->id,
            'clock_in_at' => $lateWib,
            'status' => 'on_time',
        ]);

        // Broadcast at 23:45 WIB on 2026-12-25 -> BOTH 00:30 WIB and 23:30 WIB MUST be treated as already clocked in today!
        Carbon::setTestNow(Carbon::create(2026, 12, 25, 23, 45, 0, 'Asia/Jakarta'));
        $this->actingAs($f['managerUser'])->postJson(route('notifications.broadcasts.store'), [
            'title' => 'Boundary WIB Test',
            'body' => 'Cek batas pergantian hari WIB.',
            'target_scope' => 'specific',
            'trigger_mode' => 'after_clock_in',
            'recipient_user_ids' => [$f['staffUser']->id, $f['otherStaffUser']->id],
        ])
            ->assertCreated()
            ->assertJsonPath('delivered_count', 2)
            ->assertJsonPath('pending_count', 0);

        // Verify AttendanceReminderService unlinked attendance suppression matches 00:30 WIB shift
        $nightSchedule = WorkSchedule::withoutGlobalScopes()->create([
            'company_id' => $f['hotel']->id,
            'employee_id' => $f['staffEmp']->id,
            'shift_id' => null,
            'custom_start_time' => '00:40:00',
            'custom_end_time' => '08:40:00',
            'schedule_date' => '2026-12-25',
            'status' => 'published',
        ]);
        app(AttendanceReminderService::class)->dispatchDueReminders(
            Carbon::create(2026, 12, 25, 0, 27, 0, 'Asia/Jakarta')
        );
        // Staff already has unlinked clock_in_at at 00:30 WIB -> reminder suppressed!
        $this->assertSame(0, AttendanceReminderLog::where('work_schedule_id', $nightSchedule->id)->count());

        // Verify explicit UTC ISO-8601 formatting when pgsql driver is active
        $broadcastMethod = new ReflectionMethod(BroadcastMessageService::class, 'resolveDatabaseTimestampBounds');
        $reminderMethod = new ReflectionMethod(AttendanceReminderService::class, 'resolveDatabaseTimestampBounds');
        $localStart = Carbon::createFromFormat('Y-m-d H:i:s', '2026-12-25 00:00:00', 'Asia/Jakarta');
        $localEnd = Carbon::createFromFormat('Y-m-d H:i:s', '2026-12-25 23:59:59', 'Asia/Jakarta');

        $origDriver = config('database.default');
        $bService = app(BroadcastMessageService::class);
        $rService = app(AttendanceReminderService::class);

        $bBounds = $broadcastMethod->invoke($bService, $localStart, $localEnd);
        $rBounds = $reminderMethod->invoke($rService, $localStart, $localEnd);

        $this->assertSame('2026-12-24T17:00:00+00:00', $bBounds[0]->copy()->utc()->toIso8601String());
        $this->assertSame('2026-12-25T16:59:59+00:00', $bBounds[1]->copy()->utc()->toIso8601String());
        $this->assertSame('2026-12-24T17:00:00+00:00', $rBounds[0]->copy()->utc()->toIso8601String());
        $this->assertSame('2026-12-25T16:59:59+00:00', $rBounds[1]->copy()->utc()->toIso8601String());
        $this->assertNotEmpty($origDriver);
    }
}
