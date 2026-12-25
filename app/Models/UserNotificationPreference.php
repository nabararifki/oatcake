<?php

namespace App\Models;

use App\Support\WebPushNotificationRegistry;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class UserNotificationPreference extends Model
{
    use HasFactory;

    public const DEFAULT_CLOCK_IN_REMINDER_ENABLED = true;

    public const DEFAULT_CLOCK_IN_REMINDER_OFFSET_MINUTES = -15;

    public const DEFAULT_CLOCK_OUT_REMINDER_ENABLED = false;

    public const DEFAULT_CLOCK_OUT_REMINDER_OFFSET_MINUTES = 0;

    public const REMINDER_OFFSET_MIN = -120;

    public const REMINDER_OFFSET_MAX = 120;

    /**
     * The attributes that are mass assignable.
     *
     * @var list<string>
     */
    protected $fillable = [
        'user_id',
        'web_push_preferences',
        'clock_in_reminder_enabled',
        'clock_in_reminder_offset_minutes',
        'clock_out_reminder_enabled',
        'clock_out_reminder_offset_minutes',
    ];

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'web_push_preferences' => 'array',
            'clock_in_reminder_enabled' => 'boolean',
            'clock_in_reminder_offset_minutes' => 'integer',
            'clock_out_reminder_enabled' => 'boolean',
            'clock_out_reminder_offset_minutes' => 'integer',
        ];
    }

    /**
     * Return the default attendance reminder settings for users without a preference row.
     *
     * @return array{
     *     clock_in_reminder_enabled: bool,
     *     clock_in_reminder_offset_minutes: int,
     *     clock_out_reminder_enabled: bool,
     *     clock_out_reminder_offset_minutes: int
     * }
     */
    public static function defaultReminderSettings(): array
    {
        return [
            'clock_in_reminder_enabled' => self::DEFAULT_CLOCK_IN_REMINDER_ENABLED,
            'clock_in_reminder_offset_minutes' => self::DEFAULT_CLOCK_IN_REMINDER_OFFSET_MINUTES,
            'clock_out_reminder_enabled' => self::DEFAULT_CLOCK_OUT_REMINDER_ENABLED,
            'clock_out_reminder_offset_minutes' => self::DEFAULT_CLOCK_OUT_REMINDER_OFFSET_MINUTES,
        ];
    }

    /**
     * Clamp a reminder offset strictly within [-120, 120] minutes.
     */
    public static function clampReminderOffset(int $offset): int
    {
        return max(self::REMINDER_OFFSET_MIN, min(self::REMINDER_OFFSET_MAX, $offset));
    }

    /**
     * Resolve effective attendance reminder settings for an optional preference model.
     *
     * @return array{
     *     clock_in_reminder_enabled: bool,
     *     clock_in_reminder_offset_minutes: int,
     *     clock_out_reminder_enabled: bool,
     *     clock_out_reminder_offset_minutes: int
     * }
     */
    public static function resolveReminderSettings(?self $preference): array
    {
        if ($preference === null) {
            return self::defaultReminderSettings();
        }

        return [
            'clock_in_reminder_enabled' => $preference->clock_in_reminder_enabled !== null
                ? (bool) $preference->clock_in_reminder_enabled
                : self::DEFAULT_CLOCK_IN_REMINDER_ENABLED,
            'clock_in_reminder_offset_minutes' => $preference->clock_in_reminder_offset_minutes !== null
                ? self::clampReminderOffset((int) $preference->clock_in_reminder_offset_minutes)
                : self::DEFAULT_CLOCK_IN_REMINDER_OFFSET_MINUTES,
            'clock_out_reminder_enabled' => $preference->clock_out_reminder_enabled !== null
                ? (bool) $preference->clock_out_reminder_enabled
                : self::DEFAULT_CLOCK_OUT_REMINDER_ENABLED,
            'clock_out_reminder_offset_minutes' => $preference->clock_out_reminder_offset_minutes !== null
                ? self::clampReminderOffset((int) $preference->clock_out_reminder_offset_minutes)
                : self::DEFAULT_CLOCK_OUT_REMINDER_OFFSET_MINUTES,
        ];
    }

    /**
     * Get the user that owns these notification preferences.
     */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /**
     * Determine whether WebPush delivery is enabled for the given module key.
     * Always-on modules cannot be disabled regardless of stored payload.
     */
    public function allowsWebPush(string $moduleKey): bool
    {
        if (WebPushNotificationRegistry::isAlwaysOn($moduleKey)) {
            return true;
        }

        $stored = is_array($this->web_push_preferences) ? $this->web_push_preferences : [];

        if (array_key_exists($moduleKey, $stored)) {
            return (bool) $stored[$moduleKey];
        }

        return WebPushNotificationRegistry::defaultEnabledFor($moduleKey);
    }

    /**
     * Batch-resolve WebPush allow flags for multiple user IDs in at most ONE query.
     *
     * @param  list<int>  $userIds
     * @return array<int, bool>
     */
    public static function resolveAllowedMapForUserIds(array $userIds, string $moduleKey): array
    {
        $uniqueIds = array_values(array_unique(array_filter(
            array_map('intval', $userIds),
            static fn (int $id): bool => $id > 0
        )));

        if ($uniqueIds === []) {
            return [];
        }

        if (WebPushNotificationRegistry::isAlwaysOn($moduleKey)) {
            return array_fill_keys($uniqueIds, true);
        }

        $defaultEnabled = WebPushNotificationRegistry::defaultEnabledFor($moduleKey);
        $records = self::query()
            ->whereIn('user_id', $uniqueIds)
            ->get(['user_id', 'web_push_preferences'])
            ->keyBy('user_id');

        $allowedMap = [];
        foreach ($uniqueIds as $userId) {
            /** @var self|null $record */
            $record = $records->get($userId);
            $allowedMap[$userId] = $record !== null
                ? $record->allowsWebPush($moduleKey)
                : $defaultEnabled;
        }

        return $allowedMap;
    }
}
