<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class LeaveLedgerAllocation extends Model
{
    use HasFactory;

    /**
     * The attributes that are mass assignable.
     *
     * @var list<string>
     */
    protected $fillable = [
        'debit_entry_id',
        'source_entry_id',
        'allocated_amount',
    ];

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'debit_entry_id' => 'integer',
            'source_entry_id' => 'integer',
            'allocated_amount' => 'integer',
        ];
    }

    /**
     * Get the debit ledger entry that consumed the allocated quota.
     */
    public function debitEntry(): BelongsTo
    {
        return $this->belongsTo(LeaveLedgerEntry::class, 'debit_entry_id');
    }

    /**
     * Get the source entitlement bucket ledger entry that supplied the quota.
     */
    public function sourceEntry(): BelongsTo
    {
        return $this->belongsTo(LeaveLedgerEntry::class, 'source_entry_id');
    }
}
