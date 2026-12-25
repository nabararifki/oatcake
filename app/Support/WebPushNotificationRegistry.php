<?php

namespace App\Support;

use App\Models\User;
use App\Models\UserNotificationPreference;

class WebPushNotificationRegistry
{
    public const MODULE_PERSONAL_LEAVE = 'personal_leave';

    public const MODULE_ROSTER_SCHEDULE = 'roster_schedule';

    public const MODULE_PERSONAL_ATTENDANCE = 'personal_attendance';

    public const MODULE_TEAM_APPROVALS = 'team_approvals';

    public const MODULE_BROADCAST_MESSAGE = 'broadcast_message';

    /**
     * Managerial/HR roles allowed to see and manage team approval notifications.
     *
     * @var list<string>
     */
    private const TEAM_APPROVAL_ROLES = [
        'admin_staff',
        'manager',
        'admin_hr',
        'super_user',
        'super_admin',
    ];

    /**
     * Explicit category-to-module fallback mapping for existing notification events.
     *
     * @var array<string, ?string>
     */
    private const CATEGORY_MODULE_MAP = [
        'roster_published' => self::MODULE_ROSTER_SCHEDULE,
        'leave_submitted' => self::MODULE_TEAM_APPROVALS,
        'leave_tier1_approved' => self::MODULE_PERSONAL_LEAVE,
        'leave_approved' => self::MODULE_PERSONAL_LEAVE,
        'leave_rejected' => self::MODULE_PERSONAL_LEAVE,
        'attendance_outside_pending' => self::MODULE_TEAM_APPROVALS,
        'attendance_verified' => self::MODULE_PERSONAL_ATTENDANCE,
        'broadcast_message' => self::MODULE_BROADCAST_MESSAGE,
        'broadcast' => self::MODULE_BROADCAST_MESSAGE,
        'push_test' => null,
    ];

    /**
     * Single source of truth for all concise WebPush notification modules.
     *
     * @return array<string, array{
     *     key: string,
     *     label_key: string,
     *     description_key: string,
     *     default_enabled: bool,
     *     always_on: bool,
     *     roles: ?list<string>
     * }>
     */
    public static function all(): array
    {
        return [
            self::MODULE_PERSONAL_LEAVE => [
                'key' => self::MODULE_PERSONAL_LEAVE,
                'label_key' => 'pwa.pref_module_personal_leave_label',
                'description_key' => 'pwa.pref_module_personal_leave_desc',
                'default_enabled' => true,
                'always_on' => false,
                'roles' => null,
            ],
            self::MODULE_ROSTER_SCHEDULE => [
                'key' => self::MODULE_ROSTER_SCHEDULE,
                'label_key' => 'pwa.pref_module_roster_schedule_label',
                'description_key' => 'pwa.pref_module_roster_schedule_desc',
                'default_enabled' => true,
                'always_on' => false,
                'roles' => null,
            ],
            self::MODULE_PERSONAL_ATTENDANCE => [
                'key' => self::MODULE_PERSONAL_ATTENDANCE,
                'label_key' => 'pwa.pref_module_personal_attendance_label',
                'description_key' => 'pwa.pref_module_personal_attendance_desc',
                'default_enabled' => true,
                'always_on' => false,
                'roles' => null,
            ],
            self::MODULE_TEAM_APPROVALS => [
                'key' => self::MODULE_TEAM_APPROVALS,
                'label_key' => 'pwa.pref_module_team_approvals_label',
                'description_key' => 'pwa.pref_module_team_approvals_desc',
                'default_enabled' => true,
                'always_on' => false,
                'roles' => self::TEAM_APPROVAL_ROLES,
            ],
            self::MODULE_BROADCAST_MESSAGE => [
                'key' => self::MODULE_BROADCAST_MESSAGE,
                'label_key' => 'pwa.pref_module_broadcast_message_label',
                'description_key' => 'pwa.pref_module_broadcast_message_desc',
                'default_enabled' => true,
                'always_on' => true,
                'roles' => null,
            ],
        ];
    }

    /**
     * Retrieve a single module definition by key.
     *
     * @return array{
     *     key: string,
     *     label_key: string,
     *     description_key: string,
     *     default_enabled: bool,
     *     always_on: bool,
     *     roles: ?list<string>
     * }|null
     */
    public static function get(string $moduleKey): ?array
    {
        return self::all()[$moduleKey] ?? null;
    }

    /**
     * Determine whether a module key exists in the registry.
     */
    public static function hasModule(string $moduleKey): bool
    {
        return self::get($moduleKey) !== null;
    }

    /**
     * Determine whether a module is locked as always-on.
     */
    public static function isAlwaysOn(string $moduleKey): bool
    {
        return (bool) (self::get($moduleKey)['always_on'] ?? false);
    }

    /**
     * Resolve the default enabled state for a module when no user preference is saved.
     */
    public static function defaultEnabledFor(string $moduleKey): bool
    {
        $definition = self::get($moduleKey);

        if ($definition === null) {
            return true;
        }

        return $definition['always_on'] ? true : (bool) $definition['default_enabled'];
    }

    /**
     * Determine whether a given module is visible for the provided user's role.
     */
    public static function visibleFor(User $user, string $moduleKey): bool
    {
        $definition = self::get($moduleKey);

        if ($definition === null) {
            return false;
        }

        if ($definition['roles'] === null) {
            return true;
        }

        return in_array($user->role, $definition['roles'], true);
    }

    /**
     * Return all module definitions visible to the given user (pure in-memory, 0 DB queries).
     *
     * @return list<array{
     *     key: string,
     *     label_key: string,
     *     description_key: string,
     *     default_enabled: bool,
     *     always_on: bool,
     *     roles: ?list<string>
     * }>
     */
    public static function modulesForUser(User $user): array
    {
        $visible = [];

        foreach (self::all() as $key => $definition) {
            if (self::visibleFor($user, $key)) {
                $visible[] = $definition;
            }
        }

        return $visible;
    }

    /**
     * Serialize visible module definitions for initial Blade rendering without querying the DB.
     *
     * @return list<array{
     *     key: string,
     *     label: string,
     *     description: string,
     *     default_enabled: bool,
     *     always_on: bool,
     *     enabled: bool
     * }>
     */
    public static function serializeDefinitionsForUser(User $user): array
    {
        $serialized = [];

        foreach (self::modulesForUser($user) as $definition) {
            $default = $definition['always_on'] ? true : (bool) $definition['default_enabled'];
            $serialized[] = [
                'key' => $definition['key'],
                'label' => __($definition['label_key']),
                'description' => __($definition['description_key']),
                'default_enabled' => $default,
                'always_on' => $definition['always_on'],
                'enabled' => $default,
            ];
        }

        return $serialized;
    }

    /**
     * Serialize visible modules merged with the user's persisted preferences.
     * Always-on modules are strictly forced to enabled = true.
     *
     * @return list<array{
     *     key: string,
     *     label: string,
     *     description: string,
     *     default_enabled: bool,
     *     always_on: bool,
     *     enabled: bool
     * }>
     */
    public static function serializeForUser(User $user, ?UserNotificationPreference $preference = null): array
    {
        $stored = is_array($preference?->web_push_preferences) ? $preference->web_push_preferences : [];
        $serialized = [];

        foreach (self::modulesForUser($user) as $definition) {
            $key = $definition['key'];
            $default = $definition['always_on'] ? true : (bool) $definition['default_enabled'];
            $enabled = $definition['always_on']
                ? true
                : (array_key_exists($key, $stored) ? (bool) $stored[$key] : $default);

            $serialized[] = [
                'key' => $key,
                'label' => __($definition['label_key']),
                'description' => __($definition['description_key']),
                'default_enabled' => $default,
                'always_on' => $definition['always_on'],
                'enabled' => $enabled,
            ];
        }

        return $serialized;
    }

    /**
     * Build a simple module_key => bool map for the user's visible modules.
     *
     * @return array<string, bool>
     */
    public static function valuesMapForUser(User $user, ?UserNotificationPreference $preference = null): array
    {
        $map = [];

        foreach (self::serializeForUser($user, $preference) as $item) {
            $map[$item['key']] = (bool) $item['enabled'];
        }

        return $map;
    }

    /**
     * Resolve the effective module key for a notification category and optional explicit module override.
     * Returns null for diagnostic events (such as manual push_test) that bypass preference filtering.
     */
    public static function resolveModuleKey(string $category, ?string $explicitModuleKey = null): ?string
    {
        if ($explicitModuleKey !== null && self::hasModule($explicitModuleKey)) {
            return $explicitModuleKey;
        }

        if (array_key_exists($category, self::CATEGORY_MODULE_MAP)) {
            return self::CATEGORY_MODULE_MAP[$category];
        }

        if (self::hasModule($category)) {
            return $category;
        }

        return null;
    }
}
