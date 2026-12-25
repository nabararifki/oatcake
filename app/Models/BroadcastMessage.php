<?php

namespace App\Models;

use App\Traits\BelongsToCompany;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class BroadcastMessage extends Model
{
    use BelongsToCompany, HasFactory;

    public const SCOPE_DEPARTMENT = 'department';

    public const SCOPE_COMPANY = 'company';

    public const SCOPE_SPECIFIC = 'specific';

    public const TRIGGER_IMMEDIATE = 'immediate';

    public const TRIGGER_AFTER_CLOCK_IN = 'after_clock_in';

    public const TRIGGER_AFTER_CLOCK_OUT = 'after_clock_out';

    /**
     * The attributes that are mass assignable.
     *
     * @var list<string>
     */
    protected $fillable = [
        'company_id',
        'sender_user_id',
        'title',
        'body',
        'target_scope',
        'department_id',
        'trigger_mode',
        'valid_date',
    ];

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'valid_date' => 'date',
        ];
    }

    /**
     * Resolve route model binding without global scopes so controllers can enforce HTTP 403 cross-tenant/anti-leak checks.
     */
    public function resolveRouteBinding($value, $field = null)
    {
        $column = $field ?? $this->getRouteKeyName();

        return static::withoutGlobalScopes()->where($column, $value)->first();
    }

    /**
     * Resolve display title, falling back to localized default broadcast title when omitted.
     */
    public function resolvedTitle(?string $locale = null): string
    {
        $trimmed = trim((string) ($this->title ?? ''));

        if ($trimmed !== '') {
            return $trimmed;
        }

        return __('pwa.broadcast_default_title', [], $locale);
    }

    /**
     * Get the company that owns this broadcast message.
     */
    public function company(): BelongsTo
    {
        return $this->belongsTo(Company::class);
    }

    /**
     * Get the user who sent this broadcast message.
     */
    public function sender(): BelongsTo
    {
        return $this->belongsTo(User::class, 'sender_user_id');
    }

    /**
     * Get the target department when target_scope is department.
     */
    public function department(): BelongsTo
    {
        return $this->belongsTo(Department::class);
    }

    /**
     * Get all recipient delivery records for this broadcast message.
     */
    public function recipients(): HasMany
    {
        return $this->hasMany(BroadcastMessageRecipient::class);
    }
}
