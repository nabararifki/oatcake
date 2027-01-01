<?php

namespace App\Services;

use App\Models\Company;
use App\Models\Employee;
use App\Models\LeaveLedgerAllocation;
use App\Models\LeaveLedgerEntry;
use App\Models\LeaveRequest;
use App\Models\LeaveType;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use RuntimeException;
use Throwable;

class LeaveLedgerService
{
    /**
     * Resolve a LeaveType instance from a model or code string.
     */
    public function resolveLeaveType(LeaveType|string $leaveType, ?int $companyId = null): LeaveType
    {
        if ($leaveType instanceof LeaveType) {
            return $leaveType;
        }

        $resolved = LeaveType::findByCode($leaveType, $companyId);

        if ($resolved === null) {
            throw new InvalidArgumentException("Leave type [{$leaveType}] was not found.");
        }

        return $resolved;
    }

    /**
     * Normalize a leave balance number to integer when whole, otherwise 2-decimal float without drift.
     */
    public static function normalizeBalanceNumber(float $value): int|float
    {
        return abs($value - round($value)) < 0.0001
            ? (int) round($value)
            : round($value, 2);
    }

    /**
     * Resolve the company timezone for expiry boundary calculations (defaults to Asia/Jakarta).
     */
    protected function resolveCompanyTimezone(Employee $employee): string
    {
        $tz = $employee->relationLoaded('company')
            ? $employee->company?->timezone
            : Company::withoutGlobalScopes()->whereKey($employee->company_id)->value('timezone');

        return is_string($tz) && trim($tz) !== '' ? trim($tz) : 'Asia/Jakarta';
    }

    /**
     * Compute active balances for one or more leave types in a single PostgreSQL-safe grouped query.
     * Includes non-expired positive entitlement buckets AND any negative deficit remaining_amount rows.
     *
     * @param  list<int>  $leaveTypeIds
     * @return array<int, int|float>
     */
    public function getActiveBalancesByLeaveType(
        Employee $employee,
        array $leaveTypeIds,
        ?Carbon $referenceDate = null
    ): array {
        $uniqueIds = array_values(array_unique(array_map('intval', $leaveTypeIds)));
        if ($uniqueIds === []) {
            return [];
        }

        $companyTz = $this->resolveCompanyTimezone($employee);
        $todayStr = ($referenceDate ?? Carbon::now($companyTz))
            ->copy()
            ->timezone($companyTz)
            ->toDateString();

        $rows = LeaveLedgerEntry::withoutGlobalScopes()
            ->where('company_id', $employee->company_id)
            ->where('employee_id', $employee->id)
            ->whereIn('leave_type_id', $uniqueIds)
            ->where(function ($query) use ($todayStr): void {
                $query->where(function ($positive): void {
                    $positive->whereIn('transaction_type', [
                        LeaveLedgerEntry::TYPE_ACCRUAL,
                        LeaveLedgerEntry::TYPE_CREDIT,
                        LeaveLedgerEntry::TYPE_ADJUSTMENT,
                    ])
                        ->where('remaining_amount', '>', 0);
                })->orWhere('remaining_amount', '<', 0);
            })
            ->where(function ($query) use ($todayStr): void {
                $query->whereNull('expires_at')
                    ->orWhere('expires_at', '>=', $todayStr);
            })
            ->selectRaw('leave_type_id, COALESCE(SUM(remaining_amount), 0) as balance_sum')
            ->groupBy('leave_type_id')
            ->pluck('balance_sum', 'leave_type_id')
            ->all();

        $balances = [];
        foreach ($uniqueIds as $typeId) {
            $balances[$typeId] = self::normalizeBalanceNumber((float) ($rows[$typeId] ?? 0));
        }

        return $balances;
    }

    /**
     * Get the current active non-expired leave balance for an employee and leave type.
     */
    public function getBalance(Employee $employee, LeaveType|string $leaveType): int|float
    {
        $type = $this->resolveLeaveType($leaveType, (int) $employee->company_id);
        $balances = $this->getActiveBalancesByLeaveType($employee, [(int) $type->id]);

        return $balances[(int) $type->id] ?? 0;
    }

    /**
     * Record a positive annual/periodic leave accrual entry.
     *
     * @param  array<string, mixed>  $meta
     */
    public function recordAccrual(
        Employee $employee,
        LeaveType|string $leaveType = 'AL',
        int|float|null $amount = null,
        array $meta = []
    ): LeaveLedgerEntry {
        $type = $this->resolveLeaveType($leaveType, (int) $employee->company_id);
        $effectiveQuota = $type->getEffectiveAnnualQuota((int) $employee->company_id);
        $quotaAmount = $amount !== null ? (int) round(abs((float) $amount)) : (int) ($effectiveQuota ?? 12);

        if ($quotaAmount <= 0) {
            throw new InvalidArgumentException('Accrual amount must be greater than zero.');
        }

        return DB::transaction(function () use ($employee, $type, $quotaAmount, $meta): LeaveLedgerEntry {
            $lockedEmployee = Employee::withoutGlobalScopes()
                ->whereKey($employee->id)
                ->lockForUpdate()
                ->firstOrFail();

            $accrualYear = isset($meta['accrual_year']) ? (int) $meta['accrual_year'] : null;
            $referenceType = $meta['reference_type'] ?? 'annual_accrual';

            if ($accrualYear !== null) {
                $existingAccrual = LeaveLedgerEntry::withoutGlobalScopes()
                    ->where('company_id', $lockedEmployee->company_id)
                    ->where('employee_id', $lockedEmployee->id)
                    ->where('leave_type_id', $type->id)
                    ->where('transaction_type', LeaveLedgerEntry::TYPE_ACCRUAL)
                    ->where('accrual_year', $accrualYear)
                    ->where('reference_type', $referenceType)
                    ->first();

                if ($existingAccrual !== null) {
                    return $existingAccrual;
                }
            }

            $currentBalance = $this->getBalance($lockedEmployee, $type);
            $balanceAfter = (int) ($currentBalance + $quotaAmount);

            $effectiveValidityMonths = $type->getEffectiveValidityMonths((int) $lockedEmployee->company_id);

            if (array_key_exists('expires_at', $meta)) {
                $expiresAt = $meta['expires_at'] !== null
                    ? Carbon::parse($meta['expires_at'], 'Asia/Jakarta')->toDateString()
                    : null;
            } elseif ($effectiveValidityMonths === null) {
                $expiresAt = null;
            } elseif ($accrualYear !== null && $effectiveValidityMonths === 12) {
                $expiresAt = sprintf('%04d-12-31', $accrualYear);
            } else {
                $expiresAt = Carbon::now('Asia/Jakarta')
                    ->addMonths($effectiveValidityMonths)
                    ->toDateString();
            }

            return LeaveLedgerEntry::withoutGlobalScopes()->create([
                'company_id' => $lockedEmployee->company_id,
                'employee_id' => $lockedEmployee->id,
                'leave_type_id' => $type->id,
                'transaction_type' => LeaveLedgerEntry::TYPE_ACCRUAL,
                'amount' => $quotaAmount,
                'remaining_amount' => $quotaAmount,
                'balance_after' => $balanceAfter,
                'source_entry_id' => $meta['source_entry_id'] ?? null,
                'reference_type' => $referenceType,
                'reference_id' => $meta['reference_id'] ?? null,
                'accrual_year' => $accrualYear,
                'expires_at' => $expiresAt,
                'notes' => $meta['notes'] ?? null,
                'created_by' => $meta['created_by'] ?? auth()->id(),
            ]);
        }, 3);
    }

    /**
     * Record a positive credit entry (e.g., DP earned from public holiday attendance).
     *
     * @param  array<string, mixed>  $meta
     */
    public function recordCredit(
        Employee $employee,
        LeaveType|string $leaveType = 'DP',
        int|float $amount = 1,
        array $meta = []
    ): LeaveLedgerEntry {
        $type = $this->resolveLeaveType($leaveType, (int) $employee->company_id);
        $creditAmount = (int) round(abs((float) $amount));

        if ($creditAmount <= 0) {
            throw new InvalidArgumentException('Credit amount must be greater than zero.');
        }

        return DB::transaction(function () use ($employee, $type, $creditAmount, $meta): LeaveLedgerEntry {
            $lockedEmployee = Employee::withoutGlobalScopes()
                ->whereKey($employee->id)
                ->lockForUpdate()
                ->firstOrFail();

            $currentBalance = $this->getBalance($lockedEmployee, $type);

            $sourceBucket = ! empty($meta['source_entry_id'])
                ? $this->resolveSourceBucket((int) $meta['source_entry_id'])
                : null;

            if (array_key_exists('expires_at', $meta)) {
                $expiresAt = $meta['expires_at'] !== null
                    ? Carbon::parse($meta['expires_at'], 'Asia/Jakarta')->toDateString()
                    : null;
            } elseif ($sourceBucket !== null) {
                $expiresAt = $sourceBucket->expires_at !== null
                    ? Carbon::parse($sourceBucket->expires_at, 'Asia/Jakarta')->toDateString()
                    : null;
            } else {
                $expiresAt = $type->resolveDefaultExpiresAt((int) $lockedEmployee->company_id);
            }

            $todayStr = Carbon::today('Asia/Jakarta')->toDateString();
            $isExpired = $expiresAt !== null && $expiresAt < $todayStr;
            $balanceAfter = $isExpired ? $currentBalance : (int) ($currentBalance + $creditAmount);

            return LeaveLedgerEntry::withoutGlobalScopes()->create([
                'company_id' => $lockedEmployee->company_id,
                'employee_id' => $lockedEmployee->id,
                'leave_type_id' => $type->id,
                'transaction_type' => LeaveLedgerEntry::TYPE_CREDIT,
                'amount' => $creditAmount,
                'remaining_amount' => $isExpired ? 0 : $creditAmount,
                'balance_after' => $balanceAfter,
                'source_entry_id' => $meta['source_entry_id'] ?? null,
                'reference_type' => $meta['reference_type'] ?? null,
                'reference_id' => $meta['reference_id'] ?? null,
                'accrual_year' => $meta['accrual_year'] ?? null,
                'expires_at' => $expiresAt,
                'notes' => $meta['notes'] ?? null,
                'created_by' => $meta['created_by'] ?? auth()->id(),
            ]);
        }, 3);
    }

    /**
     * Record a debit entry and deplete active buckets using FIFO (First-Expiring, First-Out).
     *
     * @param  array<string, mixed>  $meta
     */
    public function recordDebit(
        Employee $employee,
        LeaveType|string $leaveType,
        int|float $amount,
        array $meta = []
    ): LeaveLedgerEntry {
        $type = $this->resolveLeaveType($leaveType, (int) $employee->company_id);
        $debitAmount = (int) round(abs((float) $amount));

        if ($debitAmount <= 0) {
            throw new InvalidArgumentException('Debit amount must be greater than zero.');
        }

        return DB::transaction(function () use ($employee, $type, $debitAmount, $meta): LeaveLedgerEntry {
            $lockedEmployee = Employee::withoutGlobalScopes()
                ->whereKey($employee->id)
                ->lockForUpdate()
                ->firstOrFail();

            $currentBalance = $this->getBalance($lockedEmployee, $type);

            if ($currentBalance < $debitAmount) {
                throw new RuntimeException(
                    "Insufficient leave balance for {$type->code}. Available: {$currentBalance}, requested: {$debitAmount}."
                );
            }

            $todayStr = Carbon::today('Asia/Jakarta')->toDateString();

            $buckets = LeaveLedgerEntry::withoutGlobalScopes()
                ->where('company_id', $lockedEmployee->company_id)
                ->where('employee_id', $lockedEmployee->id)
                ->where('leave_type_id', $type->id)
                ->whereIn('transaction_type', [
                    LeaveLedgerEntry::TYPE_ACCRUAL,
                    LeaveLedgerEntry::TYPE_CREDIT,
                    LeaveLedgerEntry::TYPE_ADJUSTMENT,
                ])
                ->where('remaining_amount', '>', 0)
                ->where(function ($query) use ($todayStr): void {
                    $query->whereNull('expires_at')
                        ->orWhereDate('expires_at', '>=', $todayStr);
                })
                ->orderByRaw('CASE WHEN expires_at IS NULL THEN 1 ELSE 0 END ASC')
                ->orderBy('expires_at', 'asc')
                ->orderBy('id', 'asc')
                ->lockForUpdate()
                ->get();

            $availableQuota = (int) round((float) $buckets->sum('remaining_amount'));
            if ($availableQuota < $debitAmount) {
                throw new RuntimeException(
                    "Insufficient non-expired leave quota for {$type->code}. Active available: {$availableQuota}, requested: {$debitAmount}."
                );
            }

            $remainingToDeplete = $debitAmount;
            $firstSourceBucketId = null;
            $allocations = [];

            foreach ($buckets as $bucket) {
                if ($remainingToDeplete <= 0) {
                    break;
                }

                $bucketAvailable = (int) round((float) $bucket->remaining_amount);
                if ($bucketAvailable <= 0) {
                    continue;
                }

                if ($firstSourceBucketId === null) {
                    $firstSourceBucketId = $bucket->id;
                }

                $deduct = min($bucketAvailable, $remainingToDeplete);
                $bucket->remaining_amount = (int) ($bucketAvailable - $deduct);
                $bucket->save();

                $allocations[] = [
                    'source_entry_id' => $bucket->id,
                    'allocated_amount' => $deduct,
                ];

                $remainingToDeplete = (int) ($remainingToDeplete - $deduct);
            }

            $balanceAfter = (int) ($currentBalance - $debitAmount);

            $debitEntry = LeaveLedgerEntry::withoutGlobalScopes()->create([
                'company_id' => $lockedEmployee->company_id,
                'employee_id' => $lockedEmployee->id,
                'leave_type_id' => $type->id,
                'transaction_type' => LeaveLedgerEntry::TYPE_DEBIT,
                'amount' => -$debitAmount,
                'remaining_amount' => 0,
                'balance_after' => $balanceAfter,
                'source_entry_id' => $meta['source_entry_id'] ?? $firstSourceBucketId,
                'reference_type' => $meta['reference_type'] ?? 'leave_request',
                'reference_id' => $meta['reference_id'] ?? null,
                'accrual_year' => null,
                'expires_at' => null,
                'notes' => $meta['notes'] ?? null,
                'created_by' => $meta['created_by'] ?? auth()->id(),
            ]);

            foreach ($allocations as $allocation) {
                LeaveLedgerAllocation::create([
                    'debit_entry_id' => $debitEntry->id,
                    'source_entry_id' => $allocation['source_entry_id'],
                    'allocated_amount' => $allocation['allocated_amount'],
                ]);
            }

            return $debitEntry;
        }, 3);
    }

    /**
     * Record a positive or negative administrative adjustment entry.
     *
     * @param  array<string, mixed>  $meta
     */
    public function recordAdjustment(
        Employee $employee,
        LeaveType|string $leaveType,
        int|float $amount,
        array $meta = []
    ): LeaveLedgerEntry {
        $type = $this->resolveLeaveType($leaveType, (int) $employee->company_id);
        $signedAmount = (int) round((float) $amount);

        if ($signedAmount === 0) {
            throw new InvalidArgumentException('Adjustment amount cannot be zero.');
        }

        return DB::transaction(function () use ($employee, $type, $signedAmount, $meta): LeaveLedgerEntry {
            $lockedEmployee = Employee::withoutGlobalScopes()
                ->whereKey($employee->id)
                ->lockForUpdate()
                ->firstOrFail();

            $currentBalance = $this->getBalance($lockedEmployee, $type);
            $balanceAfter = (int) ($currentBalance + $signedAmount);

            if ($balanceAfter < 0) {
                throw new RuntimeException(
                    "Adjustment of {$signedAmount} would result in a negative balance ({$balanceAfter}) for {$type->code}."
                );
            }

            $remainingAmount = 0;
            $expiresAt = null;
            $firstSourceBucketId = null;

            if ($signedAmount > 0) {
                if (! empty($meta['expires_at'])) {
                    try {
                        $expiresAt = Carbon::parse((string) $meta['expires_at'], 'Asia/Jakarta')->toDateString();
                    } catch (Throwable $e) {
                        throw new InvalidArgumentException('Invalid expires_at date format.');
                    }
                } else {
                    $expiresAt = $type->resolveDefaultExpiresAt((int) $lockedEmployee->company_id);
                }

                $todayStr = Carbon::today('Asia/Jakarta')->toDateString();
                $isExpired = $expiresAt !== null && $expiresAt < $todayStr;
                $remainingAmount = $isExpired ? 0 : $signedAmount;
                $balanceAfter = $isExpired ? $currentBalance : (int) ($currentBalance + $signedAmount);
            } else {
                // Deplete active buckets FIFO for negative adjustment
                $toDeplete = abs($signedAmount);
                $todayStr = Carbon::today('Asia/Jakarta')->toDateString();

                $buckets = LeaveLedgerEntry::withoutGlobalScopes()
                    ->where('company_id', $lockedEmployee->company_id)
                    ->where('employee_id', $lockedEmployee->id)
                    ->where('leave_type_id', $type->id)
                    ->whereIn('transaction_type', [
                        LeaveLedgerEntry::TYPE_ACCRUAL,
                        LeaveLedgerEntry::TYPE_CREDIT,
                        LeaveLedgerEntry::TYPE_ADJUSTMENT,
                    ])
                    ->where('remaining_amount', '>', 0)
                    ->where(function ($query) use ($todayStr): void {
                        $query->whereNull('expires_at')
                            ->orWhereDate('expires_at', '>=', $todayStr);
                    })
                    ->orderByRaw('CASE WHEN expires_at IS NULL THEN 1 ELSE 0 END ASC')
                    ->orderBy('expires_at', 'asc')
                    ->orderBy('id', 'asc')
                    ->lockForUpdate()
                    ->get();

                $availableQuota = (int) round((float) $buckets->sum('remaining_amount'));
                if ($availableQuota < $toDeplete) {
                    throw new RuntimeException(
                        "Insufficient non-expired leave quota for negative adjustment ({$signedAmount}) on {$type->code}. Active available: {$availableQuota}."
                    );
                }

                foreach ($buckets as $bucket) {
                    if ($toDeplete <= 0) {
                        break;
                    }

                    $bucketAvailable = (int) round((float) $bucket->remaining_amount);
                    if ($bucketAvailable <= 0) {
                        continue;
                    }

                    if ($firstSourceBucketId === null) {
                        $firstSourceBucketId = $bucket->id;
                    }

                    $deduct = min($bucketAvailable, $toDeplete);
                    $bucket->remaining_amount = (int) ($bucketAvailable - $deduct);
                    $bucket->save();

                    $toDeplete = (int) ($toDeplete - $deduct);
                }
            }

            return LeaveLedgerEntry::withoutGlobalScopes()->create([
                'company_id' => $lockedEmployee->company_id,
                'employee_id' => $lockedEmployee->id,
                'leave_type_id' => $type->id,
                'transaction_type' => LeaveLedgerEntry::TYPE_ADJUSTMENT,
                'amount' => $signedAmount,
                'remaining_amount' => $remainingAmount,
                'balance_after' => $balanceAfter,
                'source_entry_id' => $meta['source_entry_id'] ?? $firstSourceBucketId,
                'reference_type' => $meta['reference_type'] ?? 'manual_adjustment',
                'reference_id' => $meta['reference_id'] ?? null,
                'accrual_year' => null,
                'expires_at' => $expiresAt,
                'notes' => $meta['notes'] ?? null,
                'created_by' => $meta['created_by'] ?? auth()->id(),
            ]);
        }, 3);
    }

    /**
     * Restore debited quota back to its exact original source buckets using multi-bucket allocations
     * and append a refund audit entry (remaining_amount = 0) without altering historical debit rows.
     */
    public function recordCancellationRefund(
        Employee $employee,
        LeaveType|string $leaveType,
        int|float $amount,
        LeaveRequest $leaveRequest,
        ?User $actor = null,
        ?string $notes = null
    ): LeaveLedgerEntry {
        $type = $this->resolveLeaveType($leaveType, (int) $employee->company_id);
        $refundAmount = (int) round(abs((float) $amount));

        if ($refundAmount <= 0) {
            throw new InvalidArgumentException('Refund amount must be greater than zero.');
        }

        return DB::transaction(function () use (
            $employee,
            $type,
            $refundAmount,
            $leaveRequest,
            $actor,
            $notes
        ): LeaveLedgerEntry {
            $lockedEmployee = Employee::withoutGlobalScopes()
                ->whereKey($employee->id)
                ->lockForUpdate()
                ->firstOrFail();

            $debitEntry = $leaveRequest->ledger_entry_id !== null
                ? LeaveLedgerEntry::withoutGlobalScopes()
                    ->with('allocations')
                    ->find($leaveRequest->ledger_entry_id)
                : null;

            $earliestExpiresAt = null;

            if ($debitEntry !== null && $debitEntry->allocations->isNotEmpty()) {
                foreach ($debitEntry->allocations as $allocation) {
                    $lockedSource = LeaveLedgerEntry::withoutGlobalScopes()
                        ->whereKey($allocation->source_entry_id)
                        ->lockForUpdate()
                        ->first();

                    if ($lockedSource === null) {
                        continue;
                    }

                    $lockedSource->remaining_amount = (int) $lockedSource->remaining_amount + (int) $allocation->allocated_amount;
                    $lockedSource->save();

                    if ($lockedSource->expires_at !== null) {
                        $expStr = Carbon::parse($lockedSource->expires_at, 'Asia/Jakarta')->toDateString();
                        if ($earliestExpiresAt === null || $expStr < $earliestExpiresAt) {
                            $earliestExpiresAt = $expStr;
                        }
                    }
                }
            } else {
                $sourceBucket = $this->resolveSourceBucket($leaveRequest->ledger_entry_id);

                if ($sourceBucket !== null) {
                    $lockedSource = LeaveLedgerEntry::withoutGlobalScopes()
                        ->whereKey($sourceBucket->id)
                        ->lockForUpdate()
                        ->first();

                    if ($lockedSource !== null) {
                        $lockedSource->remaining_amount = (int) $lockedSource->remaining_amount + $refundAmount;
                        $lockedSource->save();

                        if ($lockedSource->expires_at !== null) {
                            $earliestExpiresAt = Carbon::parse($lockedSource->expires_at, 'Asia/Jakarta')->toDateString();
                        }
                    }
                }
            }

            $balanceAfter = $this->getBalance($lockedEmployee, $type);

            return LeaveLedgerEntry::withoutGlobalScopes()->create([
                'company_id' => $lockedEmployee->company_id,
                'employee_id' => $lockedEmployee->id,
                'leave_type_id' => $type->id,
                'transaction_type' => LeaveLedgerEntry::TYPE_REFUND,
                'amount' => $refundAmount,
                'remaining_amount' => 0,
                'balance_after' => $balanceAfter,
                'source_entry_id' => $leaveRequest->ledger_entry_id,
                'reference_type' => 'leave_cancellation',
                'reference_id' => $leaveRequest->id,
                'accrual_year' => null,
                'expires_at' => $earliestExpiresAt,
                'notes' => $notes ?? "Refund pembatalan/perubahan cuti #{$leaveRequest->id}",
                'created_by' => $actor?->id ?? auth()->id(),
            ]);
        }, 3);
    }

    /**
     * Restore debited quota during an approval rollback (approved -> pending_hr) back to non-expired source buckets only.
     * Expired source buckets are NOT revived (remaining_amount stays untouched), preventing phantom balances
     * and ensuring getBalance(), balance_after, and leave:prune-expired remain strictly consistent.
     *
     * @return array{
     *     entry: LeaveLedgerEntry,
     *     restored_active_days: int,
     *     expired_forfeited_days: int
     * }
     */
    public function recordApprovalRollbackRefund(
        Employee $employee,
        LeaveType|string $leaveType,
        int|float $amount,
        LeaveRequest $leaveRequest,
        ?User $actor = null,
        ?string $notes = null
    ): array {
        $type = $this->resolveLeaveType($leaveType, (int) $employee->company_id);
        $requestedRefund = (int) round(abs((float) $amount));

        if ($requestedRefund <= 0) {
            throw new InvalidArgumentException('Refund amount must be greater than zero.');
        }

        return DB::transaction(function () use (
            $employee,
            $type,
            $requestedRefund,
            $leaveRequest,
            $actor,
            $notes
        ): array {
            $lockedEmployee = Employee::withoutGlobalScopes()
                ->whereKey($employee->id)
                ->lockForUpdate()
                ->firstOrFail();

            $debitEntry = $leaveRequest->ledger_entry_id !== null
                ? LeaveLedgerEntry::withoutGlobalScopes()
                    ->with('allocations')
                    ->find($leaveRequest->ledger_entry_id)
                : null;

            $todayStr = Carbon::today('Asia/Jakarta')->toDateString();
            $restoredActiveDays = 0;
            $expiredForfeitedDays = 0;
            $earliestActiveExpiresAt = null;

            $applyBucketRestoration = function (LeaveLedgerEntry $lockedSource, int $restoreQty) use (
                $todayStr,
                &$restoredActiveDays,
                &$expiredForfeitedDays,
                &$earliestActiveExpiresAt
            ): void {
                $sourceExpStr = $lockedSource->expires_at !== null
                    ? Carbon::parse($lockedSource->expires_at, 'Asia/Jakarta')->toDateString()
                    : null;

                $isExpired = $sourceExpStr !== null && $sourceExpStr < $todayStr;

                if ($isExpired) {
                    $expiredForfeitedDays += $restoreQty;

                    return;
                }

                $lockedSource->remaining_amount = (int) $lockedSource->remaining_amount + $restoreQty;
                $lockedSource->save();

                $restoredActiveDays += $restoreQty;

                if ($sourceExpStr !== null && ($earliestActiveExpiresAt === null || $sourceExpStr < $earliestActiveExpiresAt)) {
                    $earliestActiveExpiresAt = $sourceExpStr;
                }
            };

            if ($debitEntry !== null && $debitEntry->allocations->isNotEmpty()) {
                foreach ($debitEntry->allocations as $allocation) {
                    $lockedSource = LeaveLedgerEntry::withoutGlobalScopes()
                        ->whereKey($allocation->source_entry_id)
                        ->lockForUpdate()
                        ->first();

                    if ($lockedSource === null) {
                        continue;
                    }

                    $applyBucketRestoration($lockedSource, (int) $allocation->allocated_amount);
                }
            } else {
                $sourceBucket = $this->resolveSourceBucket($leaveRequest->ledger_entry_id);

                if ($sourceBucket !== null) {
                    $lockedSource = LeaveLedgerEntry::withoutGlobalScopes()
                        ->whereKey($sourceBucket->id)
                        ->lockForUpdate()
                        ->first();

                    if ($lockedSource !== null) {
                        $applyBucketRestoration($lockedSource, $requestedRefund);
                    }
                }
            }

            $balanceAfter = $this->getBalance($lockedEmployee, $type);
            $baseNote = ($notes !== null && trim($notes) !== '')
                ? trim($notes)
                : "Rollback persetujuan cuti #{$leaveRequest->id}";

            $auditNotes = $expiredForfeitedDays > 0
                ? "{$baseNote} ({$restoredActiveDays} hari dipulihkan ke bucket aktif; {$expiredForfeitedDays} hari berasal dari bucket kedaluwarsa)"
                : $baseNote;

            $refundEntry = LeaveLedgerEntry::withoutGlobalScopes()->create([
                'company_id' => $lockedEmployee->company_id,
                'employee_id' => $lockedEmployee->id,
                'leave_type_id' => $type->id,
                'transaction_type' => LeaveLedgerEntry::TYPE_REFUND,
                'amount' => $restoredActiveDays,
                'remaining_amount' => 0,
                'balance_after' => $balanceAfter,
                'source_entry_id' => $leaveRequest->ledger_entry_id,
                'reference_type' => 'leave_approval_rollback',
                'reference_id' => $leaveRequest->id,
                'accrual_year' => null,
                'expires_at' => $earliestActiveExpiresAt,
                'notes' => $auditNotes,
                'created_by' => $actor?->id ?? auth()->id(),
            ]);

            return [
                'entry' => $refundEntry,
                'restored_active_days' => $restoredActiveDays,
                'expired_forfeited_days' => $expiredForfeitedDays,
            ];
        }, 3);
    }

    /**
     * Resolve the underlying positive source bucket entry for a debit or credit source pointer.
     */
    private function resolveSourceBucket(?int $sourceEntryId): ?LeaveLedgerEntry
    {
        if ($sourceEntryId === null || $sourceEntryId <= 0) {
            return null;
        }

        $entry = LeaveLedgerEntry::withoutGlobalScopes()->find($sourceEntryId);
        if ($entry === null) {
            return null;
        }

        if ($entry->transaction_type === LeaveLedgerEntry::TYPE_DEBIT && $entry->source_entry_id !== null) {
            return LeaveLedgerEntry::withoutGlobalScopes()->find($entry->source_entry_id) ?? $entry;
        }

        return $entry;
    }

    /**
     * Build a FEFO-reconciled balance & expiry breakdown per active lot plus pending reservation summary
     * for the given employee and leave type. Always mathematically matches getBalance().
     *
     * @return array{
     *     has_employee: bool,
     *     active_balance: int|float,
     *     pending_balance: int|float,
     *     pending_count: int,
     *     available_balance: int|float,
     *     deficit_amount: int|float,
     *     lots: list<array<string, mixed>>
     * }
     */
    public function getEmployeeBalanceBreakdown(
        Employee $employee,
        LeaveType $leaveType,
        ?Carbon $referenceDate = null
    ): array {
        $companyTz = $this->resolveCompanyTimezone($employee);

        $today = ($referenceDate ?? Carbon::now($companyTz))
            ->copy()
            ->timezone($companyTz)
            ->startOfDay();
        $todayStr = $today->toDateString();

        // Query 1: single query fetching all ledger entries in deterministic FEFO order (no N+1)
        $entries = LeaveLedgerEntry::withoutGlobalScopes()
            ->where('company_id', $employee->company_id)
            ->where('employee_id', $employee->id)
            ->where('leave_type_id', $leaveType->id)
            ->orderByRaw('CASE WHEN expires_at IS NULL THEN 1 ELSE 0 END ASC')
            ->orderBy('expires_at', 'asc')
            ->orderBy('created_at', 'asc')
            ->orderBy('id', 'asc')
            ->get();

        $normalizeNum = static fn (float $value): int|float => self::normalizeBalanceNumber($value);

        $entitlementTypes = [
            LeaveLedgerEntry::TYPE_ACCRUAL,
            LeaveLedgerEntry::TYPE_CREDIT,
            LeaveLedgerEntry::TYPE_ADJUSTMENT,
        ];

        $activeBuckets = [];
        $deficitToApply = 0.0;

        foreach ($entries as $entry) {
            $rawRem = $entry->getRawOriginal('remaining_amount');
            $rem = (float) ($rawRem !== null ? $rawRem : $entry->remaining_amount);

            if ($rem < -0.0001) {
                $deficitToApply = round($deficitToApply + abs($rem), 2);
                continue;
            }

            if ($rem <= 0.0001 || ! in_array($entry->transaction_type, $entitlementTypes, true)) {
                continue;
            }

            $expiresCarbon = null;
            $expiresStr = null;

            if ($entry->expires_at !== null) {
                $expiresCarbon = Carbon::parse($entry->expires_at, $companyTz)->startOfDay();
                $expiresStr = $expiresCarbon->toDateString();

                if ($expiresStr < $todayStr) {
                    continue;
                }
            }

            $activeBuckets[] = [
                'entry' => $entry,
                'remaining' => $rem,
                'expires_carbon' => $expiresCarbon,
                'expires_str' => $expiresStr,
            ];
        }

        // Apply any negative-remaining deficit in FEFO order
        $survivingLots = [];
        $sumRemaining = 0.0;

        foreach ($activeBuckets as $bucket) {
            $lotRemaining = $bucket['remaining'];

            if ($deficitToApply > 0.0001) {
                $offset = min($lotRemaining, $deficitToApply);
                $lotRemaining = round($lotRemaining - $offset, 2);
                $deficitToApply = round($deficitToApply - $offset, 2);
            }

            if ($lotRemaining <= 0.0001) {
                continue;
            }

            /** @var LeaveLedgerEntry $entry */
            $entry = $bucket['entry'];
            /** @var ?Carbon $expiresCarbon */
            $expiresCarbon = $bucket['expires_carbon'];
            $expiresStr = $bucket['expires_str'];

            $rawNotes = trim((string) ($entry->notes ?? ''));
            $description = $rawNotes !== ''
                ? $rawNotes
                : match ($entry->transaction_type) {
                    LeaveLedgerEntry::TYPE_ACCRUAL => __('leave.breakdown_source_accrual'),
                    LeaveLedgerEntry::TYPE_CREDIT => __('leave.breakdown_source_credit'),
                    LeaveLedgerEntry::TYPE_ADJUSTMENT => __('leave.breakdown_source_adjustment'),
                    default => __('leave.breakdown_source_default'),
                };

            $rawOriginalAmount = $entry->getRawOriginal('amount');
            $originalAmount = (float) ($rawOriginalAmount !== null ? $rawOriginalAmount : $entry->amount);
            $daysUntilExpiry = $expiresCarbon !== null
                ? (int) $today->diffInDays($expiresCarbon, false)
                : null;

            $survivingLots[] = [
                'id' => (int) $entry->id,
                'description' => $description,
                'transaction_type' => (string) $entry->transaction_type,
                'earned_at' => $entry->created_at?->copy()->timezone($companyTz)->toDateString(),
                'original_amount' => $normalizeNum($originalAmount),
                'remaining_amount' => $normalizeNum($lotRemaining),
                'is_partially_used' => $lotRemaining < ($originalAmount - 0.0001),
                'expires_at' => $expiresStr,
                'expires_at_formatted' => $expiresCarbon?->translatedFormat('d M Y'),
                'days_until_expiry' => $daysUntilExpiry,
                'is_expiring_soon' => $daysUntilExpiry !== null && $daysUntilExpiry <= 30,
            ];

            $sumRemaining = round($sumRemaining + $lotRemaining, 2);
        }

        if ($deficitToApply > 0.0001) {
            $activeBalance = $normalizeNum(-$deficitToApply);
            $deficitAmount = $normalizeNum($deficitToApply);
            $survivingLots = [];
        } else {
            $activeBalance = $normalizeNum($sumRemaining);
            $deficitAmount = 0;
        }

        // Query 2: single aggregate query for pending (non-final) leave requests
        $pendingRow = LeaveRequest::withoutGlobalScopes()
            ->where('company_id', $employee->company_id)
            ->where('employee_id', $employee->id)
            ->where('leave_type_id', $leaveType->id)
            ->whereIn('status', [
                LeaveRequest::STATUS_PENDING_MANAGER,
                LeaveRequest::STATUS_PENDING_HR,
            ])
            ->selectRaw('COUNT(*) as pending_count, COALESCE(SUM(total_days), 0) as pending_sum')
            ->first();

        $pendingCount = (int) ($pendingRow->pending_count ?? 0);
        $pendingBalance = $normalizeNum((float) ($pendingRow->pending_sum ?? 0));
        $availableBalance = $normalizeNum((float) $activeBalance - (float) $pendingBalance);

        return [
            'has_employee' => true,
            'active_balance' => $activeBalance,
            'pending_balance' => $pendingBalance,
            'pending_count' => $pendingCount,
            'available_balance' => $availableBalance,
            'deficit_amount' => $deficitAmount,
            'lots' => $survivingLots,
        ];
    }
}
