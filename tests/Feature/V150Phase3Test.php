<?php

namespace Tests\Feature;

use App\Models\Attendance;
use App\Models\AttendanceReminderLog;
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
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request as HttpClientRequest;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class V150Phase3Test extends TestCase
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
        $endpoint = "https://fcm.googleapis.com/fcm/send/v150-p3-{$suffix}-{$user->id}";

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
     *     foDeptB: Department,
     *     shiftMO: Shift,
     *     shiftNI: Shift,
     *     shiftEarly: Shift,
     *     shiftLate: Shift,
     *     shiftOff: Shift,
     *     userA: User,
     *     empA: Employee,
     *     userB: User,
     *     empB: Employee,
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
        $hotelA->update(['timezone' => 'Asia/Jakarta']);

        $hotelB = Company::create([
            'code' => 'MERCURE-DPS',
            'name' => 'Mercure Bali',
            'latitude' => '-8.6500000',
            'longitude' => '115.2167000',
            'geofence_radius_meters' => 150,
            'accent_color' => '#7C3AED',
            'timezone' => 'Asia/Makassar',
            'is_active' => true,
        ]);

        $foDeptA = Department::withoutGlobalScopes()->where('company_id', $hotelA->id)->where('code', 'FO')->firstOrFail();
        $foDeptB = Department::withoutGlobalScopes()->create([
            'company_id' => $hotelB->id,
            'code' => 'FO',
            'name' => 'Front Office Bali',
            'is_operational' => true,
            'min_staff_per_shift' => 1,
            'is_executive_oversight' => false,
        ]);

        $shiftMO = Shift::withoutGlobalScopes()->where('company_id', $hotelA->id)->where('code', 'MO')->firstOrFail();
        $shiftNI = Shift::withoutGlobalScopes()->where('company_id', $hotelA->id)->where('code', 'NI')->firstOrFail();
        $shiftEarly = Shift::withoutGlobalScopes()->create([
            'company_id' => $hotelA->id,
            'code' => 'MDX',
            'name' => 'Midnight Start',
            'start_time' => '00:10:00',
            'end_time' => '08:10:00',
            'grace_period_minutes' => 15,
            'color_badge' => '#334155',
            'is_active' => true,
        ]);
        $shiftLate = Shift::withoutGlobalScopes()->create([
            'company_id' => $hotelA->id,
            'code' => 'LTX',
            'name' => 'Late End',
            'start_time' => '15:55:00',
            'end_time' => '23:55:00',
            'grace_period_minutes' => 15,
            'color_badge' => '#475569',
            'is_active' => true,
        ]);
        $shiftOff = Shift::withoutGlobalScopes()->create([
            'company_id' => $hotelA->id,
            'code' => 'OFF',
            'name' => 'Day Off',
            'start_time' => '00:00:00',
            'end_time' => '00:00:00',
            'grace_period_minutes' => 0,
            'color_badge' => '#71717A',
            'is_active' => true,
        ]);

        $makeStaff = function (Company $company, Department $dept, string $name, string $username, string $email): array {
            $user = User::create([
                'company_id' => $company->id,
                'name' => $name,
                'username' => $username,
                'email' => $email,
                'password' => Hash::make('Password123!'),
                'role' => 'user',
                'is_active' => true,
                'locale' => 'id',
            ]);
            $emp = Employee::withoutGlobalScopes()->create([
                'company_id' => $company->id,
                'user_id' => $user->id,
                'department_id' => $dept->id,
                'position' => 'GSA',
                'join_date' => '2025-01-01',
                'status' => 'active',
            ]);

            return [$user, $emp];
        };

        [$userA, $empA] = $makeStaff($hotelA, $foDeptA, 'Rina P3', 'rina_v150_p3', 'rina.p3@novotel-yia.com');
        [$userB, $empB] = $makeStaff($hotelA, $foDeptA, 'Bima P3', 'bima_v150_p3', 'bima.p3@novotel-yia.com');
        [$tenantBUser, $tenantBEmp] = $makeStaff($hotelB, $foDeptB, 'Sari Bali', 'sari_bali_p3', 'sari@mercure-bali.com');

        return compact(
            'hotelA',
            'hotelB',
            'foDeptA',
            'foDeptB',
            'shiftMO',
            'shiftNI',
            'shiftEarly',
            'shiftLate',
            'shiftOff',
            'userA',
            'empA',
            'userB',
            'empB',
            'tenantBUser',
            'tenantBEmp'
        );
    }

    public function test_default_reminder_settings_inherit_without_preference_row_and_endpoint_validates_bounds(): void
    {
        $f = $this->seedFixture();

        $this->assertDatabaseMissing('user_notification_preferences', ['user_id' => $f['userA']->id]);

        $defaults = $f['userA']->getAttendanceReminderSettings();
        $this->assertSame([
            'clock_in_reminder_enabled' => true,
            'clock_in_reminder_offset_minutes' => -15,
            'clock_out_reminder_enabled' => false,
            'clock_out_reminder_offset_minutes' => 0,
        ], $defaults);

        $this->actingAs($f['userA'])
            ->getJson(route('notifications.preferences.index'))
            ->assertOk()
            ->assertJsonPath('reminders.clock_in_reminder_enabled', true)
            ->assertJsonPath('reminders.clock_in_reminder_offset_minutes', -15)
            ->assertJsonPath('reminders.clock_out_reminder_enabled', false)
            ->assertJsonPath('reminders.clock_out_reminder_offset_minutes', 0)
            ->assertJsonPath('reminder_bounds.min_offset_minutes', -120)
            ->assertJsonPath('reminder_bounds.max_offset_minutes', 120);

        // Out-of-bounds rejected (-121 and 121)
        $this->actingAs($f['userA'])
            ->putJson(route('notifications.preferences.update'), [
                'reminders' => [
                    'clock_in_reminder_offset_minutes' => -121,
                ],
            ])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['reminders.clock_in_reminder_offset_minutes']);

        $this->actingAs($f['userA'])
            ->putJson(route('notifications.preferences.update'), [
                'reminders' => [
                    'clock_out_reminder_offset_minutes' => 121,
                ],
            ])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['reminders.clock_out_reminder_offset_minutes']);

        // Boundary values accepted (-120 and 120)
        $this->actingAs($f['userA'])
            ->putJson(route('notifications.preferences.update'), [
                'reminders' => [
                    'clock_in_reminder_enabled' => true,
                    'clock_in_reminder_offset_minutes' => -120,
                    'clock_out_reminder_enabled' => true,
                    'clock_out_reminder_offset_minutes' => 120,
                ],
            ])
            ->assertOk()
            ->assertJsonPath('reminders.clock_in_reminder_offset_minutes', -120)
            ->assertJsonPath('reminders.clock_out_reminder_enabled', true)
            ->assertJsonPath('reminders.clock_out_reminder_offset_minutes', 120);

        // Backward compatibility: updating only Phase 2 `preferences` preserves reminder settings
        $this->actingAs($f['userA'])
            ->putJson(route('notifications.preferences.update'), [
                'preferences' => [
                    WebPushNotificationRegistry::MODULE_ROSTER_SCHEDULE => false,
                ],
            ])
            ->assertOk()
            ->assertJsonPath('values.'.WebPushNotificationRegistry::MODULE_ROSTER_SCHEDULE, false)
            ->assertJsonPath('reminders.clock_in_reminder_offset_minutes', -120)
            ->assertJsonPath('reminders.clock_out_reminder_enabled', true)
            ->assertJsonPath('reminders.clock_out_reminder_offset_minutes', 120);

        // Updating only reminders preserves module preferences
        $this->actingAs($f['userA'])
            ->putJson(route('notifications.preferences.update'), [
                'reminders' => [
                    'clock_in_reminder_offset_minutes' => 0,
                ],
            ])
            ->assertOk()
            ->assertJsonPath('values.'.WebPushNotificationRegistry::MODULE_ROSTER_SCHEDULE, false)
            ->assertJsonPath('reminders.clock_in_reminder_offset_minutes', 0);
    }

    public function test_clock_in_offsets_and_push_only_delivery_create_zero_in_app_notifications(): void
    {
        $f = $this->seedFixture();
        Http::fake(['https://fcm.googleapis.com/*' => Http::response('', 201)]);

        // User A has NO preference row -> inherits default clock_in: true / -15
        $subA = $this->createSubscriptionFor($f['userA'], 'cin-a');
        $subB = $this->createSubscriptionFor($f['userB'], 'cin-b');

        // User B configures +10 minutes after shift start
        UserNotificationPreference::create([
            'user_id' => $f['userB']->id,
            'clock_in_reminder_enabled' => true,
            'clock_in_reminder_offset_minutes' => 10,
            'clock_out_reminder_enabled' => false,
            'clock_out_reminder_offset_minutes' => 0,
        ]);

        // MO shift: 07:00 - 15:00 on 2026-12-25
        WorkSchedule::withoutGlobalScopes()->create([
            'company_id' => $f['hotelA']->id,
            'employee_id' => $f['empA']->id,
            'shift_id' => $f['shiftMO']->id,
            'schedule_date' => '2026-12-25',
            'status' => 'published',
        ]);
        WorkSchedule::withoutGlobalScopes()->create([
            'company_id' => $f['hotelA']->id,
            'employee_id' => $f['empB']->id,
            'shift_id' => $f['shiftMO']->id,
            'schedule_date' => '2026-12-25',
            'status' => 'published',
        ]);

        // At 06:45 WIB: User A (-15m) fires; User B (+10m) does NOT
        Carbon::setTestNow(Carbon::create(2026, 12, 25, 6, 45, 0, 'Asia/Jakarta'));
        $this->artisan('attendance:send-reminders')->assertExitCode(0);

        Http::assertSentCount(1);
        Http::assertSent(fn (HttpClientRequest $req): bool => $req->url() === $subA->endpoint);
        $this->assertSame(0, UserNotification::withoutGlobalScopes()->count());

        // At 07:10 WIB: User B (+10m) fires; User A is already logged (idempotent)
        Carbon::setTestNow(Carbon::create(2026, 12, 25, 7, 10, 0, 'Asia/Jakarta'));
        $this->artisan('attendance:send-reminders')->assertExitCode(0);

        Http::assertSentCount(2);
        Http::assertSent(fn (HttpClientRequest $req): bool => $req->url() === $subB->endpoint);
        $this->assertSame(0, UserNotification::withoutGlobalScopes()->count());
        $this->assertSame(2, AttendanceReminderLog::count());

        // Exact 0-minute offset check on a custom-time schedule without shift_id
        Carbon::setTestNow(Carbon::create(2026, 12, 25, 9, 30, 0, 'Asia/Jakarta'));
        UserNotificationPreference::updateOrCreate(
            ['user_id' => $f['userA']->id],
            [
                'clock_in_reminder_enabled' => true,
                'clock_in_reminder_offset_minutes' => 0,
            ]
        );
        WorkSchedule::withoutGlobalScopes()->create([
            'company_id' => $f['hotelA']->id,
            'employee_id' => $f['empA']->id,
            'shift_id' => null,
            'custom_start_time' => '09:30:00',
            'custom_end_time' => '17:30:00',
            'schedule_date' => '2026-12-25',
            'status' => 'published',
        ]);
        $this->artisan('attendance:send-reminders')->assertExitCode(0);
        Http::assertSentCount(3);
        $this->assertSame(0, UserNotification::withoutGlobalScopes()->count());
    }

    public function test_smart_suppression_for_clock_in_and_clock_out_reminders(): void
    {
        $f = $this->seedFixture();
        Http::fake(['https://fcm.googleapis.com/*' => Http::response('', 201)]);

        $subA = $this->createSubscriptionFor($f['userA'], 'sup-a');
        $subB = $this->createSubscriptionFor($f['userB'], 'sup-b');

        UserNotificationPreference::create([
            'user_id' => $f['userA']->id,
            'clock_in_reminder_enabled' => true,
            'clock_in_reminder_offset_minutes' => 0,
            'clock_out_reminder_enabled' => true,
            'clock_out_reminder_offset_minutes' => 0,
        ]);
        UserNotificationPreference::create([
            'user_id' => $f['userB']->id,
            'clock_in_reminder_enabled' => true,
            'clock_in_reminder_offset_minutes' => 0,
            'clock_out_reminder_enabled' => true,
            'clock_out_reminder_offset_minutes' => 0,
        ]);

        $wsA = WorkSchedule::withoutGlobalScopes()->create([
            'company_id' => $f['hotelA']->id,
            'employee_id' => $f['empA']->id,
            'shift_id' => $f['shiftMO']->id,
            'schedule_date' => '2026-12-25',
            'status' => 'published',
        ]);
        $wsB = WorkSchedule::withoutGlobalScopes()->create([
            'company_id' => $f['hotelA']->id,
            'employee_id' => $f['empB']->id,
            'shift_id' => $f['shiftMO']->id,
            'schedule_date' => '2026-12-25',
            'status' => 'published',
        ]);

        // User A already clocked in (still open); User B has NOT clocked in
        $attA = Attendance::withoutGlobalScopes()->create([
            'company_id' => $f['hotelA']->id,
            'employee_id' => $f['empA']->id,
            'work_schedule_id' => $wsA->id,
            'clock_in_at' => Carbon::create(2026, 12, 25, 6, 55, 0, 'Asia/Jakarta'),
            'status' => 'on_time',
        ]);

        // At 07:00 WIB: User A Clock-In suppressed; User B Clock-In sent
        Carbon::setTestNow(Carbon::create(2026, 12, 25, 7, 0, 0, 'Asia/Jakarta'));
        $this->artisan('attendance:send-reminders')->assertExitCode(0);
        Http::assertSentCount(1);
        Http::assertNotSent(fn (HttpClientRequest $req): bool => $req->url() === $subA->endpoint);
        Http::assertSent(fn (HttpClientRequest $req): bool => $req->url() === $subB->endpoint);

        // At 15:00 WIB: User A has open Clock-In -> Clock-Out sent; User B never clocked in -> Clock-Out suppressed
        Carbon::setTestNow(Carbon::create(2026, 12, 25, 15, 0, 0, 'Asia/Jakarta'));
        $this->artisan('attendance:send-reminders')->assertExitCode(0);
        Http::assertSentCount(2);
        Http::assertSent(fn (HttpClientRequest $req): bool => $req->url() === $subA->endpoint);

        // Now mark a NEW shift where User A already clocked out -> Clock-Out MUST be suppressed
        $wsA2 = WorkSchedule::withoutGlobalScopes()->create([
            'company_id' => $f['hotelA']->id,
            'employee_id' => $f['empA']->id,
            'shift_id' => null,
            'custom_start_time' => '10:00:00',
            'custom_end_time' => '18:00:00',
            'schedule_date' => '2026-12-25',
            'status' => 'published',
        ]);
        Attendance::withoutGlobalScopes()->create([
            'company_id' => $f['hotelA']->id,
            'employee_id' => $f['empA']->id,
            'work_schedule_id' => $wsA2->id,
            'clock_in_at' => Carbon::create(2026, 12, 25, 10, 0, 0, 'Asia/Jakarta'),
            'clock_out_at' => Carbon::create(2026, 12, 25, 17, 58, 0, 'Asia/Jakarta'),
            'status' => 'on_time',
        ]);
        Carbon::setTestNow(Carbon::create(2026, 12, 25, 18, 0, 0, 'Asia/Jakarta'));
        $this->artisan('attendance:send-reminders')->assertExitCode(0);
        Http::assertSentCount(2);
        $this->assertNotNull($attA->fresh());
        $this->assertSame(0, UserNotification::withoutGlobalScopes()->count());
    }

    public function test_three_day_midnight_edge_cases_and_invalid_schedule_exclusions(): void
    {
        $f = $this->seedFixture();
        Http::fake(['https://fcm.googleapis.com/*' => Http::response('', 201)]);

        $subA = $this->createSubscriptionFor($f['userA'], 'mid-a');
        UserNotificationPreference::create([
            'user_id' => $f['userA']->id,
            'clock_in_reminder_enabled' => true,
            'clock_in_reminder_offset_minutes' => -15,
            'clock_out_reminder_enabled' => true,
            'clock_out_reminder_offset_minutes' => 0,
        ]);

        // Edge case 1: Tomorrow 00:10 shift with -15m offset triggers at 23:55 today
        WorkSchedule::withoutGlobalScopes()->create([
            'company_id' => $f['hotelA']->id,
            'employee_id' => $f['empA']->id,
            'shift_id' => $f['shiftEarly']->id,
            'schedule_date' => '2026-12-26',
            'status' => 'published',
        ]);

        // Invalid schedules that must NEVER trigger
        WorkSchedule::withoutGlobalScopes()->create([
            'company_id' => $f['hotelA']->id,
            'employee_id' => $f['empB']->id,
            'shift_id' => $f['shiftOff']->id,
            'schedule_date' => '2026-12-26',
            'status' => 'published',
        ]);
        WorkSchedule::withoutGlobalScopes()->create([
            'company_id' => $f['hotelA']->id,
            'employee_id' => $f['empB']->id,
            'shift_id' => $f['shiftEarly']->id,
            'schedule_date' => '2026-12-26',
            'status' => 'draft',
        ]);
        WorkSchedule::withoutGlobalScopes()->create([
            'company_id' => $f['hotelA']->id,
            'employee_id' => $f['empB']->id,
            'shift_id' => $f['shiftEarly']->id,
            'schedule_date' => '2026-12-26',
            'status' => 'published',
            'notes' => 'LEAVE:AL:1|On leave',
        ]);
        $this->createSubscriptionFor($f['userB'], 'mid-b');

        Carbon::setTestNow(Carbon::create(2026, 12, 25, 23, 55, 0, 'Asia/Jakarta'));
        $this->artisan('attendance:send-reminders')->assertExitCode(0);
        Http::assertSentCount(1);
        Http::assertSent(fn (HttpClientRequest $req): bool => $req->url() === $subA->endpoint);

        // Edge case 2: Yesterday overnight shift (23:00 - 07:00) triggers Clock-Out at 07:00 today
        $wsNight = WorkSchedule::withoutGlobalScopes()->create([
            'company_id' => $f['hotelA']->id,
            'employee_id' => $f['empA']->id,
            'shift_id' => $f['shiftNI']->id,
            'schedule_date' => '2026-12-24',
            'status' => 'published',
        ]);
        Attendance::withoutGlobalScopes()->create([
            'company_id' => $f['hotelA']->id,
            'employee_id' => $f['empA']->id,
            'work_schedule_id' => $wsNight->id,
            'clock_in_at' => Carbon::create(2026, 12, 24, 22, 55, 0, 'Asia/Jakarta'),
            'status' => 'on_time',
        ]);
        Carbon::setTestNow(Carbon::create(2026, 12, 25, 7, 0, 0, 'Asia/Jakarta'));
        $this->artisan('attendance:send-reminders')->assertExitCode(0);
        Http::assertSentCount(2);

        // Edge case 3: Yesterday shift ending 23:55 with +15m offset triggers Clock-Out at 00:10 today
        UserNotificationPreference::where('user_id', $f['userA']->id)
            ->update(['clock_out_reminder_offset_minutes' => 15]);
        $wsLate = WorkSchedule::withoutGlobalScopes()->create([
            'company_id' => $f['hotelA']->id,
            'employee_id' => $f['empA']->id,
            'shift_id' => $f['shiftLate']->id,
            'schedule_date' => '2026-12-24',
            'status' => 'published',
        ]);
        Attendance::withoutGlobalScopes()->create([
            'company_id' => $f['hotelA']->id,
            'employee_id' => $f['empA']->id,
            'work_schedule_id' => $wsLate->id,
            'clock_in_at' => Carbon::create(2026, 12, 24, 15, 50, 0, 'Asia/Jakarta'),
            'status' => 'on_time',
        ]);
        Carbon::setTestNow(Carbon::create(2026, 12, 25, 0, 10, 0, 'Asia/Jakarta'));
        $this->artisan('attendance:send-reminders')->assertExitCode(0);
        Http::assertSentCount(3);
    }

    public function test_idempotency_five_minute_tolerance_tenant_timezone_scheduler_and_ui(): void
    {
        $f = $this->seedFixture();
        Http::fake(['https://fcm.googleapis.com/*' => Http::response('', 201)]);

        $subA = $this->createSubscriptionFor($f['userA'], 'tol-a');
        $subBali = $this->createSubscriptionFor($f['tenantBUser'], 'tol-bali');

        WorkSchedule::withoutGlobalScopes()->create([
            'company_id' => $f['hotelA']->id,
            'employee_id' => $f['empA']->id,
            'shift_id' => $f['shiftMO']->id,
            'schedule_date' => '2026-12-25',
            'status' => 'published',
        ]);

        // Hotel B (WITA, UTC+8) schedule at 07:00 WITA = 06:00 WIB
        $shiftBali = Shift::withoutGlobalScopes()->create([
            'company_id' => $f['hotelB']->id,
            'code' => 'MO',
            'name' => 'Morning Bali',
            'start_time' => '07:00:00',
            'end_time' => '15:00:00',
            'grace_period_minutes' => 15,
            'color_badge' => '#7C3AED',
            'is_active' => true,
        ]);
        WorkSchedule::withoutGlobalScopes()->create([
            'company_id' => $f['hotelB']->id,
            'employee_id' => $f['tenantBEmp']->id,
            'shift_id' => $shiftBali->id,
            'schedule_date' => '2026-12-25',
            'status' => 'published',
        ]);

        // 06:45 WIB - 6 minutes late (06:51 WIB): Hotel A trigger was 06:45 WIB (>5m ago -> SKIPPED anti-stale!)
        Carbon::setTestNow(Carbon::create(2026, 12, 25, 6, 51, 0, 'Asia/Jakarta'));
        $this->artisan('attendance:send-reminders')->assertExitCode(0);
        Http::assertSentCount(0);

        // At 06:49 WIB (4m after 06:45 WIB trigger -> within 5m tolerance): Hotel A fires ONCE
        Carbon::setTestNow(Carbon::create(2026, 12, 25, 6, 49, 0, 'Asia/Jakarta'));
        $this->artisan('attendance:send-reminders')->assertExitCode(0);
        $this->artisan('attendance:send-reminders')->assertExitCode(0);
        Http::assertSentCount(1);
        Http::assertSent(fn (HttpClientRequest $req): bool => $req->url() === $subA->endpoint);

        // At 06:45 WITA (05:45 WIB): Hotel B fires strictly in its own Asia/Makassar timezone
        Carbon::setTestNow(Carbon::create(2026, 12, 25, 6, 45, 0, 'Asia/Makassar'));
        $this->artisan('attendance:send-reminders')->assertExitCode(0);
        Http::assertSentCount(2);
        Http::assertSent(fn (HttpClientRequest $req): bool => $req->url() === $subBali->endpoint);

        // Verify scheduler registration
        $schedule = app(Schedule::class);
        $event = collect($schedule->events())->first(
            fn ($e): bool => str_contains((string) $e->command, 'attendance:send-reminders')
        );
        $this->assertNotNull($event, 'attendance:send-reminders must be registered in routes/console.php.');
        $this->assertSame('* * * * *', $event->expression);
        $this->assertTrue($event->withoutOverlapping);

        // Verify UI rendered inside notifications-modal without bg-white
        $html = $this->actingAs($f['userA'])->get(route('dashboard'))->assertOk()->getContent();
        $modalStart = strpos($html, 'data-attendance-reminder-section');
        $this->assertNotFalse($modalStart);
        $sectionHtml = substr($html, $modalStart, strpos($html, '</dialog>', $modalStart) - $modalStart);
        $this->assertStringContainsString('data-attendance-reminder-section', $sectionHtml);
        $this->assertStringContainsString('data-reminder-block="clock_in"', $sectionHtml);
        $this->assertStringContainsString('data-reminder-block="clock_out"', $sectionHtml);
        $this->assertStringContainsString('data-reminder-save-btn', $sectionHtml);
        $this->assertStringNotContainsString('bg-white', $sectionHtml);
    }
}
