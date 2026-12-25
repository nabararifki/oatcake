<?php

namespace App\Console\Commands;

use App\Models\Company;
use App\Models\Employee;
use App\Models\LeaveLedgerEntry;
use App\Models\LeaveType;
use App\Services\LeaveLedgerService;
use Carbon\Carbon;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;
use Throwable;

class AccrueAnniversaryLeaveCommand extends Command
{
    /**
     * The name and signature of the console command.
     *
     * @var string
     */
    protected $signature = 'leave:accrue-anniversary {--date= : Tanggal referensi (YYYY-MM-DD), default hari ini WIB}';

    /**
     * The console command description.
     *
     * @var string
     */
    protected $description = 'Automatically accrue annual leave (AL) quota on employee work anniversaries with 18-month validity idempotently';

    /**
     * Execute the console command.
     */
    public function handle(LeaveLedgerService $ledgerService): int
    {
        $dateOption = $this->option('date');
        $today = $dateOption !== null && trim((string) $dateOption) !== ''
            ? Carbon::parse((string) $dateOption, 'Asia/Jakarta')->startOfDay()
            : Carbon::today('Asia/Jakarta');

        $year = (int) $today->year;
        $month = (int) $today->month;
        $day = (int) $today->day;
        $includeLeapDayFallback = ! $today->isLeapYear() && (($month === 2 && $day === 28) || ($month === 3 && $day === 1));

        $accruedCount = 0;
        $skippedCount = 0;

        Company::query()
            ->where('is_active', true)
            ->orderBy('id')
            ->chunkById(50, function ($companies) use ($ledgerService, $today, $year, $month, $day, $includeLeapDayFallback, &$accruedCount, &$skippedCount): void {
                foreach ($companies as $company) {
                    try {
                        $alType = LeaveType::findByCode('AL', (int) $company->id);
                        if ($alType === null || ! $alType->is_active) {
                            continue;
                        }

                        $quota = (int) ($alType->getEffectiveAnnualQuota((int) $company->id) ?? 12);
                        if ($quota <= 0) {
                            Log::warning('Skipping anniversary leave accrual for company with non-positive AL quota.', [
                                'company_id' => $company->id,
                                'quota' => $quota,
                            ]);
                            continue;
                        }

                        $effectiveValidityMonths = $alType->getEffectiveValidityMonths((int) $company->id);
                        $entryExpiresAt = $effectiveValidityMonths !== null
                            ? $today->copy()->addMonthsNoOverflow($effectiveValidityMonths)->toDateString()
                            : null;

                        Employee::withoutGlobalScopes()
                            ->where('company_id', $company->id)
                            ->active()
                            ->whereNotNull('join_date')
                            ->whereDate('join_date', '<', $today->toDateString())
                            ->where(function ($query) use ($month, $day, $includeLeapDayFallback): void {
                                $query->where(function ($exact) use ($month, $day): void {
                                    $exact->whereMonth('join_date', $month)
                                        ->whereDay('join_date', $day);
                                });

                                if ($includeLeapDayFallback) {
                                    $query->orWhere(function ($leap): void {
                                        $leap->whereMonth('join_date', 2)
                                            ->whereDay('join_date', 29);
                                    });
                                }
                            })
                            ->orderBy('id')
                            ->chunkById(100, function ($employees) use (
                                $company,
                                $alType,
                                $quota,
                                $entryExpiresAt,
                                $year,
                                $ledgerService,
                                &$accruedCount,
                                &$skippedCount
                            ): void {
                                $employeeIds = $employees->pluck('id')->all();
                                $alreadyAccruedIds = LeaveLedgerEntry::withoutGlobalScopes()
                                    ->where('company_id', $company->id)
                                    ->whereIn('employee_id', $employeeIds)
                                    ->where('leave_type_id', $alType->id)
                                    ->where('transaction_type', LeaveLedgerEntry::TYPE_ACCRUAL)
                                    ->where('accrual_year', $year)
                                    ->where('reference_type', 'anniversary_accrual')
                                    ->pluck('employee_id')
                                    ->flip()
                                    ->all();

                                foreach ($employees as $employee) {
                                    if (isset($alreadyAccruedIds[$employee->id])) {
                                        $skippedCount++;
                                        continue;
                                    }

                                    try {
                                        $ledgerService->recordAccrual($employee, $alType, $quota, [
                                            'accrual_year' => $year,
                                            'expires_at' => $entryExpiresAt,
                                            'reference_type' => 'anniversary_accrual',
                                            'notes' => '[SISTEM] Pemberian cuti tahunan (Anniversary/Ulang Tahun Pekerjaan).',
                                        ]);

                                        $accruedCount++;
                                    } catch (Throwable $e) {
                                        $skippedCount++;
                                        Log::warning('Failed anniversary leave accrual for employee.', [
                                            'company_id' => $company->id,
                                            'employee_id' => $employee->id,
                                            'error' => $e->getMessage(),
                                        ]);
                                    }
                                }
                            });
                    } catch (Throwable $e) {
                        Log::warning('Failed anniversary leave accrual batch for company.', [
                            'company_id' => $company->id,
                            'error' => $e->getMessage(),
                        ]);
                    }
                }
            });

        $this->info("Anniversary leave accrual ({$today->toDateString()}): {$accruedCount} accrued, {$skippedCount} skipped.");

        return self::SUCCESS;
    }
}
