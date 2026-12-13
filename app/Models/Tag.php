<?php

namespace App\Models;

use App\Traits\BelongsToCompany;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;

class Tag extends Model
{
    use BelongsToCompany, HasFactory, HasUuids;

    public const SYSTEM_CODE_VIEW_ALL_LEAVES = 'VIEW_ALL_LEAVES';

    /**
     * Operational employment classification tags assignable by managers & supervisors.
     * Still protected from deletion in Company Settings via isSystemTag().
     *
     * @var list<string>
     */
    public const OPERATIONAL_SYSTEM_CODES = [
        'CAS',
        'DW',
        'OJT',
    ];

    /**
     * Privileged system tags restricted exclusively to admin_hr and above.
     *
     * @var list<string>
     */
    public const RESTRICTED_SYSTEM_CODES = [
        'HOD',
        'MOD_ELIGIBLE',
        'VIEW_ALL_SCHEDULES',
        'VIEW_ALL_ATTENDANCES',
        self::SYSTEM_CODE_VIEW_ALL_LEAVES,
    ];

    /**
     * The attributes that are mass assignable.
     *
     * @var list<string>
     */
    protected $fillable = [
        'uuid',
        'company_id',
        'code',
        'system_code',
        'name',
        'badge_color',
    ];

    /**
     * Determine whether this tag is a protected system tag.
     */
    public function isSystemTag(): bool
    {
        return $this->system_code !== null && trim($this->system_code) !== '';
    }

    /**
     * Determine whether this tag is a privileged system tag restricted to admin_hr+.
     */
    public function isRestrictedSystemTag(): bool
    {
        if (! $this->isSystemTag()) {
            return false;
        }

        return in_array(strtoupper(trim((string) $this->system_code)), self::RESTRICTED_SYSTEM_CODES, true);
    }

    /**
     * Scope query to protected system tags only.
     */
    public function scopeSystem(Builder $query): Builder
    {
        return $query->whereNotNull('system_code')->where('system_code', '!=', '');
    }

    /**
     * Scope query to privileged system tags restricted to admin_hr and above.
     */
    public function scopeRestrictedSystem(Builder $query): Builder
    {
        return $query->whereIn('system_code', self::RESTRICTED_SYSTEM_CODES);
    }

    /**
     * Scope query to regular (non-system) tags only.
     */
    public function scopeRegular(Builder $query): Builder
    {
        return $query->where(function (Builder $sub): void {
            $sub->whereNull('system_code')->orWhere('system_code', '');
        });
    }

    /**
     * Scope query to tags assignable by managers & supervisors (regular tags + CAS/DW/OJT).
     */
    public function scopeAssignableByManager(Builder $query): Builder
    {
        return $query->where(function (Builder $sub): void {
            $sub->whereNull('system_code')
                ->orWhere('system_code', '')
                ->orWhereNotIn('system_code', self::RESTRICTED_SYSTEM_CODES);
        });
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
     * Resolve route model binding without global scopes so controllers can enforce
     * explicit tenant isolation (HTTP 403).
     */
    public function resolveRouteBinding($value, $field = null)
    {
        if ($field !== null) {
            return static::withoutGlobalScopes()->where($field, $value)->first();
        }

        return static::withoutGlobalScopes()
            ->where(fn (Builder $q) => is_numeric($value) ? $q->where('id', (int) $value) : $q->where('uuid', (string) $value))
            ->first();
    }

    /**
     * Get the company that owns the tag.
     */
    public function company(): BelongsTo
    {
        return $this->belongsTo(Company::class);
    }

    /**
     * Get the employees assigned to the tag.
     */
    public function employees(): BelongsToMany
    {
        return $this->belongsToMany(Employee::class, 'employee_tags');
    }
}
