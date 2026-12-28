<?php

namespace App\Models;

// use Illuminate\Contracts\Auth\MustVerifyEmail;
use Database\Factories\UserFactory;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;

class User extends Authenticatable
{
    /** @use HasFactory<UserFactory> */
    use HasFactory, HasUuids, Notifiable;

    /**
     * Hierarchical privilege ranks from lowest (user) to highest (super_admin).
     *
     * @var array<string, int>
     */
    public const ROLE_RANKS = [
        'user' => 1,
        'admin_staff' => 2,
        'manager' => 3,
        'admin_hr' => 4,
        'super_user' => 5,
        'super_admin' => 6,
    ];

    /**
     * Resolve the numeric privilege rank for a given role name.
     */
    public static function rankForRole(?string $role): int
    {
        return self::ROLE_RANKS[$role ?? ''] ?? 0;
    }

    /**
     * Get the authenticated user's hierarchical privilege rank.
     */
    public function roleRank(): int
    {
        return self::rankForRole($this->role);
    }

    /**
     * The attributes that are mass assignable.
     *
     * @var list<string>
     */
    protected $fillable = [
        'uuid',
        'company_id',
        'name',
        'username',
        'email',
        'password',
        'role',
        'google_id',
        'avatar_url',
        'avatar_path',
        'signature_path',
        'is_active',
        'theme',
        'theme_color',
        'locale',
        'custom_qr_value',
    ];

    /**
     * The model's default values for attributes.
     *
     * @var array<string, mixed>
     */
    protected $attributes = [
        'theme' => 'system',
        'locale' => 'id',
    ];

    /**
     * The attributes that should be hidden for serialization.
     *
     * @var list<string>
     */
    protected $hidden = [
        'password',
        'remember_token',
    ];

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'email_verified_at' => 'datetime',
            'password' => 'hashed',
            'is_active' => 'boolean',
        ];
    }

    /**
     * Get the columns that should receive a unique identifier.
     *
     * @return array<int, string>
     */
    public function uniqueIds(): array
    {
        return ['uuid'];
    }

    /**
     * Get the route key for the model.
     */
    public function getRouteKeyName(): string
    {
        return 'uuid';
    }

    /**
     * Get the company that the user belongs to.
     */
    public function company(): BelongsTo
    {
        return $this->belongsTo(Company::class);
    }

    /**
     * Get the employee profile associated with the user.
     */
    public function employee(): HasOne
    {
        return $this->hasOne(Employee::class);
    }

    /**
     * Get the Web Push subscriptions registered by this user.
     */
    public function pushSubscriptions(): HasMany
    {
        return $this->hasMany(PushSubscription::class);
    }

    /**
     * Get the in-app and Web Push notifications for this user.
     */
    public function userNotifications(): HasMany
    {
        return $this->hasMany(UserNotification::class);
    }

    /**
     * Get the per-module Web Push notification preferences for this user.
     */
    public function notificationPreference(): HasOne
    {
        return $this->hasOne(UserNotificationPreference::class);
    }

    /**
     * Determine whether Web Push delivery is enabled for the given registry module.
     * Missing preference rows or unset keys fall back cleanly to registry defaults.
     */
    public function allowsWebPush(string $moduleKey): bool
    {
        if (\App\Support\WebPushNotificationRegistry::isAlwaysOn($moduleKey)) {
            return true;
        }

        $preference = $this->relationLoaded('notificationPreference')
            ? $this->getRelation('notificationPreference')
            : $this->notificationPreference()->first();

        if ($preference instanceof UserNotificationPreference) {
            return $preference->allowsWebPush($moduleKey);
        }

        return \App\Support\WebPushNotificationRegistry::defaultEnabledFor($moduleKey);
    }

    /**
     * Resolve effective attendance reminder settings without requiring a backfill row.
     *
     * @return array{
     *     clock_in_reminder_enabled: bool,
     *     clock_in_reminder_offset_minutes: int,
     *     clock_out_reminder_enabled: bool,
     *     clock_out_reminder_offset_minutes: int
     * }
     */
    public function getAttendanceReminderSettings(): array
    {
        $preference = $this->relationLoaded('notificationPreference')
            ? $this->getRelation('notificationPreference')
            : $this->notificationPreference()->first();

        return UserNotificationPreference::resolveReminderSettings(
            $preference instanceof UserNotificationPreference ? $preference : null
        );
    }

    /**
     * Resolve the public URL for the user's profile avatar.
     */
    public function getAvatarSrcAttribute(): ?string
    {
        if (! empty($this->avatar_path)) {
            return asset('storage/'.ltrim($this->avatar_path, '/'));
        }

        return $this->avatar_url ?: null;
    }

    /**
     * Resolve the public URL for the user's transparent PNG digital signature.
     */
    public function getSignatureSrcAttribute(): ?string
    {
        if (! empty($this->signature_path)) {
            return asset('storage/'.ltrim($this->signature_path, '/'));
        }

        return null;
    }

    /**
     * Determine if the user has the super_admin role.
     */
    public function isSuperAdmin(): bool
    {
        return $this->role === 'super_admin';
    }

    /**
     * Determine if the user has the super_user role.
     */
    public function isSuperUser(): bool
    {
        return $this->role === 'super_user';
    }

    /**
     * Determine if the user has the admin_hr role.
     */
    public function isAdminHr(): bool
    {
        return $this->role === 'admin_hr';
    }

    /**
     * Determine if the user has the admin_hr role (legacy alias).
     */
    public function isAdmin(): bool
    {
        return $this->role === 'admin_hr';
    }

    /**
     * Determine if the user has the admin_staff role (Supervisor / Duty Manager).
     */
    public function isAdminStaff(): bool
    {
        return $this->role === 'admin_staff';
    }

    /**
     * Determine if the user has the manager role.
     */
    public function isManager(): bool
    {
        return $this->role === 'manager';
    }

    /**
     * Determine if the user has a department-scoped supervisor or manager role.
     */
    public function isSupervisorOrManager(): bool
    {
        return in_array($this->role, ['manager', 'admin_staff'], true);
    }

    /**
     * Determine if the user has the user role.
     */
    public function isUser(): bool
    {
        return $this->role === 'user';
    }

    /**
     * Determine if the user holds an administrative role (admin_hr, super_user, super_admin).
     */
    public function isAdminOrAbove(): bool
    {
        return in_array($this->role, ['super_admin', 'super_user', 'admin_hr'], true);
    }

    /**
     * Determine if the user holds a managerial or administrative role.
     */
    public function isManagerOrAbove(): bool
    {
        return in_array($this->role, ['super_admin', 'super_user', 'admin_hr', 'manager'], true);
    }

    /**
     * Determine if the user holds a supervisor, managerial, or administrative role.
     */
    public function isSupervisorOrAbove(): bool
    {
        return in_array($this->role, ['super_admin', 'super_user', 'admin_hr', 'manager', 'admin_staff'], true);
    }
}
