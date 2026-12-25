<?php

namespace App\Http\Controllers;

use App\Models\PushSubscription;
use App\Models\UserNotification;
use App\Models\UserNotificationPreference;
use App\Services\WebPushService;
use App\Support\WebPushNotificationRegistry;
use Carbon\Carbon;
use Closure;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

class PushSubscriptionController extends Controller
{
    public function __construct(
        private readonly WebPushService $webPushService
    ) {}

    /**
     * Return the authenticated user's latest 20 notifications, unread count, and VAPID public key.
     */
    public function index(Request $request): JsonResponse
    {
        $user = $request->user();

        $notifications = UserNotification::withoutGlobalScopes()
            ->where('company_id', $user->company_id)
            ->where('user_id', $user->id)
            ->orderByDesc('id')
            ->limit(20)
            ->get()
            ->map(fn (UserNotification $item): array => $this->formatNotification($item))
            ->values()
            ->all();

        $unreadCount = UserNotification::withoutGlobalScopes()
            ->where('company_id', $user->company_id)
            ->where('user_id', $user->id)
            ->unread()
            ->count();

        return response()->json([
            'notifications' => $notifications,
            'unread_count' => $unreadCount,
            'vapid_public_key' => $this->webPushService->getVapidPublicKey(),
        ])->header('Cache-Control', 'private, no-cache');
    }

    /**
     * Return the authenticated user's role-filtered Web Push module preferences and attendance reminder settings.
     */
    public function preferences(Request $request): JsonResponse
    {
        $user = $request->user();
        $preference = $user->notificationPreference()->first();

        return response()->json([
            'preferences' => WebPushNotificationRegistry::serializeForUser($user, $preference),
            'values' => WebPushNotificationRegistry::valuesMapForUser($user, $preference),
            'reminders' => UserNotificationPreference::resolveReminderSettings($preference),
            'reminder_bounds' => [
                'min_offset_minutes' => UserNotificationPreference::REMINDER_OFFSET_MIN,
                'max_offset_minutes' => UserNotificationPreference::REMINDER_OFFSET_MAX,
            ],
        ])->header('Cache-Control', 'private, no-cache');
    }

    /**
     * Update the authenticated user's per-module Web Push preferences and/or attendance reminder settings.
     * Supports backward-compatible Phase 2 payloads containing only `preferences`.
     */
    public function updatePreferences(Request $request): JsonResponse
    {
        $user = $request->user();

        $validated = $request->validate([
            'preferences' => ['sometimes', 'array'],
            'preferences.*' => ['boolean'],
            'reminders' => ['sometimes', 'array'],
            'reminders.clock_in_reminder_enabled' => ['sometimes', 'boolean'],
            'reminders.clock_in_reminder_offset_minutes' => ['sometimes', 'integer', 'between:-120,120'],
            'reminders.clock_out_reminder_enabled' => ['sometimes', 'boolean'],
            'reminders.clock_out_reminder_offset_minutes' => ['sometimes', 'integer', 'between:-120,120'],
            'clock_in_reminder_enabled' => ['sometimes', 'boolean'],
            'clock_in_reminder_offset_minutes' => ['sometimes', 'integer', 'between:-120,120'],
            'clock_out_reminder_enabled' => ['sometimes', 'boolean'],
            'clock_out_reminder_offset_minutes' => ['sometimes', 'integer', 'between:-120,120'],
        ]);

        $reminderKeys = [
            'clock_in_reminder_enabled',
            'clock_in_reminder_offset_minutes',
            'clock_out_reminder_enabled',
            'clock_out_reminder_offset_minutes',
        ];

        $reminderUpdates = [];
        if (isset($validated['reminders']) && is_array($validated['reminders'])) {
            foreach ($reminderKeys as $rKey) {
                if (array_key_exists($rKey, $validated['reminders'])) {
                    $reminderUpdates[$rKey] = str_ends_with($rKey, '_enabled')
                        ? (bool) $validated['reminders'][$rKey]
                        : (int) $validated['reminders'][$rKey];
                }
            }
        }
        foreach ($reminderKeys as $rKey) {
            if (array_key_exists($rKey, $validated)) {
                $reminderUpdates[$rKey] = str_ends_with($rKey, '_enabled')
                    ? (bool) $validated[$rKey]
                    : (int) $validated[$rKey];
            }
        }

        $hasPreferencesPayload = array_key_exists('preferences', $validated);
        if (! $hasPreferencesPayload && $reminderUpdates === []) {
            throw ValidationException::withMessages([
                'preferences' => [__('pwa.pref_save_error')],
            ]);
        }

        $errors = [];
        $sanitizedUpdates = [];

        if ($hasPreferencesPayload) {
            foreach ($validated['preferences'] as $moduleKey => $rawValue) {
                $key = (string) $moduleKey;

                if (! WebPushNotificationRegistry::hasModule($key)) {
                    $errors["preferences.{$key}"] = [__('pwa.pref_err_invalid_module')];
                    continue;
                }

                if (WebPushNotificationRegistry::isAlwaysOn($key)) {
                    if (! (bool) $rawValue) {
                        $errors["preferences.{$key}"] = [__('pwa.pref_err_always_on_locked')];
                    }
                    continue;
                }

                if (! WebPushNotificationRegistry::visibleFor($user, $key)) {
                    $errors["preferences.{$key}"] = [__('pwa.pref_err_module_unavailable')];
                    continue;
                }

                $sanitizedUpdates[$key] = (bool) $rawValue;
            }
        }

        if ($errors !== []) {
            throw ValidationException::withMessages($errors);
        }

        $existingPreference = UserNotificationPreference::query()
            ->where('user_id', $user->id)
            ->first();

        $existingMap = is_array($existingPreference?->web_push_preferences)
            ? $existingPreference->web_push_preferences
            : [];

        $merged = [];
        foreach ($existingMap as $key => $val) {
            $keyStr = (string) $key;
            if (WebPushNotificationRegistry::hasModule($keyStr) && ! WebPushNotificationRegistry::isAlwaysOn($keyStr)) {
                $merged[$keyStr] = (bool) $val;
            }
        }

        foreach ($sanitizedUpdates as $key => $val) {
            $merged[$key] = (bool) $val;
        }

        $currentReminders = UserNotificationPreference::resolveReminderSettings($existingPreference);
        $mergedReminders = array_merge($currentReminders, $reminderUpdates);

        $savedPreference = UserNotificationPreference::query()->updateOrCreate(
            ['user_id' => $user->id],
            [
                'web_push_preferences' => $merged,
                'clock_in_reminder_enabled' => $mergedReminders['clock_in_reminder_enabled'],
                'clock_in_reminder_offset_minutes' => $mergedReminders['clock_in_reminder_offset_minutes'],
                'clock_out_reminder_enabled' => $mergedReminders['clock_out_reminder_enabled'],
                'clock_out_reminder_offset_minutes' => $mergedReminders['clock_out_reminder_offset_minutes'],
            ]
        );

        $isReminderOnly = ! $hasPreferencesPayload && $reminderUpdates !== [];

        return response()->json([
            'success' => true,
            'message' => $isReminderOnly ? __('pwa.reminder_saved_feedback') : __('pwa.pref_saved_feedback'),
            'preferences' => WebPushNotificationRegistry::serializeForUser($user, $savedPreference),
            'values' => WebPushNotificationRegistry::valuesMapForUser($user, $savedPreference),
            'reminders' => UserNotificationPreference::resolveReminderSettings($savedPreference),
            'reminder_bounds' => [
                'min_offset_minutes' => UserNotificationPreference::REMINDER_OFFSET_MIN,
                'max_offset_minutes' => UserNotificationPreference::REMINDER_OFFSET_MAX,
            ],
        ]);
    }

    /**
     * Register or idempotently update a Web Push subscription for the authenticated user.
     */
    public function store(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'endpoint' => [
                'required',
                'string',
                'url:https',
                'starts_with:https://',
                'max:2000',
                function (string $attribute, mixed $value, Closure $fail): void {
                    $parsed = parse_url((string) $value);
                    $scheme = strtolower((string) ($parsed['scheme'] ?? ''));
                    $host = strtolower(trim((string) ($parsed['host'] ?? ''), '[]'));

                    if ($scheme !== 'https' || $host === '') {
                        $fail('The :attribute must use a valid public HTTPS endpoint.');

                        return;
                    }

                    if (
                        $host === 'localhost'
                        || str_ends_with($host, '.localhost')
                        || str_ends_with($host, '.local')
                        || str_ends_with($host, '.internal')
                    ) {
                        $fail('The :attribute host is not allowed.');

                        return;
                    }

                    if (filter_var($host, FILTER_VALIDATE_IP) !== false) {
                        $isPublicIp = filter_var(
                            $host,
                            FILTER_VALIDATE_IP,
                            FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE
                        ) !== false;

                        if (! $isPublicIp) {
                            $fail('The :attribute must not target a private or loopback IP address.');
                        }
                    }
                },
            ],
            'keys.p256dh' => ['required', 'string', 'max:255'],
            'keys.auth' => ['required', 'string', 'max:255'],
            'content_encoding' => ['nullable', 'string', 'in:aes128gcm,aesgcm'],
        ]);

        $user = $request->user();
        $endpoint = (string) $validated['endpoint'];
        $endpointHash = hash('sha256', $endpoint);

        $subscription = PushSubscription::withoutGlobalScopes()->updateOrCreate(
            ['endpoint_hash' => $endpointHash],
            [
                'company_id' => $user->company_id,
                'user_id' => $user->id,
                'endpoint' => $endpoint,
                'public_key' => (string) $validated['keys']['p256dh'],
                'auth_token' => (string) $validated['keys']['auth'],
                'content_encoding' => (string) ($validated['content_encoding'] ?? 'aes128gcm'),
                'user_agent' => substr((string) $request->userAgent(), 0, 500) ?: null,
                'last_used_at' => Carbon::now('Asia/Jakarta'),
            ]
        );

        return response()->json([
            'success' => true,
            'subscription_uuid' => $subscription->uuid,
        ], $subscription->wasRecentlyCreated ? 201 : 200);
    }

    /**
     * Unsubscribe / remove a Web Push endpoint owned by the authenticated user.
     */
    public function destroy(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'endpoint' => ['required', 'string'],
        ]);

        $user = $request->user();
        $endpointHash = hash('sha256', (string) $validated['endpoint']);

        $deleted = PushSubscription::withoutGlobalScopes()
            ->where('user_id', $user->id)
            ->where('endpoint_hash', $endpointHash)
            ->delete();

        return response()->json([
            'success' => true,
            'deleted' => $deleted,
        ]);
    }

    /**
     * Dispatch a test Web Push & in-app notification to the authenticated user.
     */
    public function testPush(Request $request): JsonResponse
    {
        $user = $request->user();

        $notification = $this->webPushService->notifyUser(
            $user,
            'push_test',
            __('pwa.push_test_title'),
            __('pwa.push_test_body'),
            route('dashboard', [], false),
            ['source' => 'manual_test']
        );

        return response()->json([
            'success' => true,
            'notification' => $this->formatNotification($notification),
        ]);
    }

    /**
     * Mark a single notification as read after verifying ownership & tenant isolation.
     */
    public function markRead(Request $request, UserNotification $userNotification): JsonResponse
    {
        $user = $request->user();

        if ((int) $userNotification->user_id !== (int) $user->id || (int) $userNotification->company_id !== (int) $user->company_id) {
            abort(403);
        }

        if ($userNotification->read_at === null) {
            $userNotification->update([
                'read_at' => Carbon::now('Asia/Jakarta'),
            ]);
        }

        $unreadCount = UserNotification::withoutGlobalScopes()
            ->where('company_id', $user->company_id)
            ->where('user_id', $user->id)
            ->unread()
            ->count();

        return response()->json([
            'success' => true,
            'unread_count' => $unreadCount,
            'notification' => $this->formatNotification($userNotification->fresh()),
        ]);
    }

    /**
     * Mark all unread notifications for the authenticated user as read.
     */
    public function markAllRead(Request $request): JsonResponse
    {
        $user = $request->user();

        UserNotification::withoutGlobalScopes()
            ->where('company_id', $user->company_id)
            ->where('user_id', $user->id)
            ->unread()
            ->update([
                'read_at' => Carbon::now('Asia/Jakarta'),
            ]);

        return response()->json([
            'success' => true,
            'unread_count' => 0,
        ]);
    }

    /**
     * Serialize a UserNotification safely without exposing internal sensitive identifiers.
     *
     * @return array<string, mixed>
     */
    private function formatNotification(UserNotification $item): array
    {
        $createdWib = $item->created_at?->timezone('Asia/Jakarta');

        return [
            'id' => $item->id,
            'uuid' => $item->uuid,
            'category' => $item->category,
            'broadcast_message_id' => isset($item->meta['broadcast_message_id']) ? (int) $item->meta['broadcast_message_id'] : null,
            'title' => $item->title,
            'body' => $item->body,
            'action_url' => $item->action_url,
            'meta' => $item->meta,
            'read_at' => $item->read_at?->timezone('Asia/Jakarta')->toIso8601String(),
            'pushed_at' => $item->pushed_at?->timezone('Asia/Jakarta')->toIso8601String(),
            'created_at' => $createdWib?->toIso8601String(),
            'created_at_formatted' => $createdWib?->locale(app()->getLocale())->translatedFormat('d M Y, H:i').' WIB',
        ];
    }
}
