<?php

namespace App\Services;

use App\Models\Attendance;
use App\Models\Company;
use App\Models\Department;
use App\Models\Employee;
use App\Models\LeaveRequest;
use App\Models\User;
use App\Models\WorkSchedule;
use Carbon\Carbon;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class AttendanceExportService
{
    public const MAX_MERGE_RANGE_DAYS = 366;
    public const MAX_PDF_ROWS = 500;

    /**
     * Strict DomPDF security and rendering options shared across PDF exports.
     *
     * @var array<string, mixed>
     */
    public const PDF_OPTIONS = [
        'defaultFont' => 'DejaVu Sans',
        'isHtml5ParserEnabled' => true,
        'isRemoteEnabled' => false,
        'isPhpEnabled' => false,
    ];

    /**
     * Valid attendance status filters.
     *
     * @var list<string>
     */
    public const VALID_STATUSES = [
        'on_time',
        'late',
        'early_leave',
        'pending_verification',
        'rejected',
    ];

    /**
     * Neutralize potential spreadsheet formula injection characters in CSV free-text cells.
     */
    public static function sanitizeCsvCell(string|int|float|null $value): string
    {
        if ($value === null) {
            return '';
        }

        $str = (string) $value;
        if ($str === '' || $str === '-') {
            return $str;
        }

        if (preg_match('/^[\t\r\n]/', $str) === 1 || preg_match('/^\s*[=+\-@]/u', $str) === 1) {
            return "'".$str;
        }

        return $str;
    }

    /**
     * Localized CSV / PDF table column headers.
     *
     * @return list<string>
     */
    public function getCsvHeaders(): array
    {
        return [
            __('attendance.csv_header_payroll_code'),
            __('attendance.csv_header_full_name'),
            __('attendance.csv_header_department'),
            __('attendance.csv_header_attendance_date'),
            __('attendance.csv_header_shift_code'),
            __('attendance.csv_header_clock_in'),
            __('attendance.csv_header_clock_out'),
            __('attendance.csv_header_late_minutes'),
            __('attendance.csv_header_early_leave_minutes'),
            __('attendance.csv_header_status'),
            __('attendance.csv_header_notes'),
        ];
    }

    /**
     * Resolve the active company context for attendance viewing and exports.
     */
    public function resolveAttendanceCompany(User $actor, ?Employee $employee): ?Company
    {
        return $employee?->company
            ?? $actor->company
            ?? ($actor->isSuperAdmin() && session('active_company_id')
                ? Company::find(session('active_company_id'))
                : Company::first());
    }

    /**
     * Build the centralized, RBAC-scoped, chronologically sorted dataset shared by CSV & PDF exports.
     *
     * @param  array<string, mixed>  $filters
     * @return array{
     *     company: ?Company,
     *     timezone: string,
     *     date_from: ?string,
     *     date_to: ?string,
     *     used_current_month_fallback: bool,
     *     department_label: string,
     *     status_label: string,
     *     search: string,
     *     include_day_off: bool,
     *     include_leave: bool,
     *     headers: list<string>,
     *     rows: list<array<string, mixed>>,
     *     printed_at: Carbon
     * }
     *
     * @throws ValidationException
     */
    public function buildExportDataset(
        User $actor,
        array $filters,
        bool $includeDayOff = false,
        bool $includeLeave = false
    ): array {
        $actorEmployee = $actor->employee?->loadMissing(['department', 'company', 'tags']);
        $company = $this->resolveAttendanceCompany($actor, $actorEmployee);

        $timezone = is_string($company?->timezone) && trim($company->timezone) !== ''
            ? trim($company->timezone)
            : (string) config('app.timezone', 'Asia/Jakarta');

        $nowLocal = Carbon::now($timezone);
        $mergeActive = $includeDayOff || $includeLeave;

        $rawFrom = trim((string) ($filters['date_from'] ?? $filters['start_date'] ?? ''));
        $rawTo = trim((string) ($filters['date_to'] ?? $filters['end_date'] ?? ''));

        $startDate = null;
        $endDate = null;
        $usedCurrentMonthFallback = false;

        if ($mergeActive) {
            if ($rawFrom === '' || $rawTo === '') {
                $startDate = $nowLocal->copy()->startOfMonth()->startOfDay();
                $endDate = $nowLocal->copy()->endOfMonth()->startOfDay();
                $usedCurrentMonthFallback = true;
            } else {
                $startDate = Carbon::parse($rawFrom, $timezone)->startOfDay();
                $endDate = Carbon::parse($rawTo, $timezone)->startOfDay();
            }

            if ($startDate->greaterThan($endDate)) {
                throw ValidationException::withMessages([
                    'date_to' => [__('attendance.err_export_invalid_date_range')],
                ]);
            }

            if (($startDate->diffInDays($endDate) + 1) > self::MAX_MERGE_RANGE_DAYS) {
                throw ValidationException::withMessages([
                    'date_to' => [__('attendance.err_export_date_range_too_large', ['days' => self::MAX_MERGE_RANGE_DAYS])],
                ]);
            }
        } else {
            if ($rawFrom !== '') {
                $startDate = Carbon::parse($rawFrom, $timezone)->startOfDay();
            }
            if ($rawTo !== '') {
                $endDate = Carbon::parse($rawTo, $timezone)->startOfDay();
            }
            if ($startDate !== null && $endDate !== null && $startDate->greaterThan($endDate)) {
                throw ValidationException::withMessages([
                    'date_to' => [__('attendance.err_export_invalid_date_range')],
                ]);
            }
        }

        $dateFromStr = $startDate?->toDateString();
        $dateToStr = $endDate?->toDateString();

        $isAdminTier = $actor->isSuperAdmin() || $actor->isSuperUser() || $actor->isAdmin();
        $isManagerTier = $actor->isSupervisorOrManager();
        $hasViewAllAttendances = $actorEmployee !== null && $actorEmployee->hasTag('VIEW_ALL_ATTENDANCES');
        $canViewAllDepartments = $isAdminTier || $hasViewAllAttendances;
        $canSearchStaff = $canViewAllDepartments || $isManagerTier;

        $scopedCompanyId = $canViewAllDepartments
            ? ($company?->id ?? $actorEmployee?->company_id)
            : $actorEmployee?->company_id;

        $departmentIdFilter = ($canViewAllDepartments && isset($filters['department_id']) && $filters['department_id'] !== '' && $filters['department_id'] !== null)
            ? (int) $filters['department_id']
            : null;

        $filterStatus = (string) ($filters['status'] ?? 'all');
        $filterSearch = $canSearchStaff ? trim((string) ($filters['search'] ?? '')) : '';

        // Metadata labels for PDF header summary
        $departmentLabel = __('attendance.filter_all_departments');
        if ($departmentIdFilter !== null && $scopedCompanyId !== null) {
            $deptModel = Department::withoutGlobalScopes()
                ->where('company_id', $scopedCompanyId)
                ->find($departmentIdFilter);
            $departmentLabel = $deptModel !== null
                ? "{$deptModel->code} — {$deptModel->name}"
                : $departmentLabel;
        } elseif (! $canViewAllDepartments && $isManagerTier && $actorEmployee?->department !== null) {
            $departmentLabel = "{$actorEmployee->department->code} — {$actorEmployee->department->name}";
        } elseif (! $canViewAllDepartments && $actorEmployee?->department !== null) {
            $departmentLabel = "{$actorEmployee->department->code} — {$actorEmployee->department->name}";
        }

        $statusLabelSummary = match ($filterStatus) {
            'on_time' => __('attendance.status_on_time'),
            'late' => __('attendance.status_late'),
            'early_leave' => __('attendance.status_early_leave'),
            'pending_verification' => __('attendance.status_pending_verification'),
            'rejected' => __('attendance.status_rejected'),
            default => __('attendance.filter_all_statuses'),
        };

        // Batch Query 1: Target Employees strictly scoped by RBAC, tenant, department, and search
        $employeesQuery = Employee::withoutGlobalScopes()
            ->with([
                'user',
                'department' => fn ($dq) => $dq->withoutGlobalScopes(),
            ]);

        if ($canViewAllDepartments) {
            if ($scopedCompanyId !== null) {
                $employeesQuery->where('company_id', $scopedCompanyId);
            }
            if ($departmentIdFilter !== null) {
                $employeesQuery->where('department_id', $departmentIdFilter);
            }
        } elseif ($isManagerTier && $actorEmployee !== null) {
            $employeesQuery->where('company_id', $actorEmployee->company_id)
                ->where(function ($sub) use ($actorEmployee): void {
                    $sub->where('manager_id', $actorEmployee->id)
                        ->orWhere('id', $actorEmployee->id);
                    if ($actorEmployee->department_id !== null) {
                        $sub->orWhere('department_id', $actorEmployee->department_id);
                    }
                });
        } elseif ($actorEmployee !== null) {
            $employeesQuery->where('company_id', $actorEmployee->company_id)
                ->where('id', $actorEmployee->id);
        } else {
            $employeesQuery->whereRaw('1 = 0');
        }

        if ($canSearchStaff && $filterSearch !== '') {
            $likeOperator = DB::connection()->getDriverName() === 'pgsql' ? 'ilike' : 'like';
            $pattern = "%{$filterSearch}%";

            $employeesQuery->where(function ($sub) use ($likeOperator, $pattern): void {
                $sub->where('position', $likeOperator, $pattern)
                    ->orWhereHas('user', function ($uq) use ($likeOperator, $pattern): void {
                        $uq->where('name', $likeOperator, $pattern)
                            ->orWhere('username', $likeOperator, $pattern);
                    });
            });
        }

        $targetEmployees = $employeesQuery->orderBy('id')->get();
        $employeesById = $targetEmployees->keyBy('id');
        $targetEmployeeIds = $targetEmployees->pluck('id')->map(fn ($id): int => (int) $id)->all();

        $rows = [];

        if ($targetEmployeeIds !== []) {
            $startBound = $startDate !== null ? $this->formatTimestampBoundForDb($startDate->copy()->startOfDay()) : null;
            $endExclusiveBound = $endDate !== null ? $this->formatTimestampBoundForDb($endDate->copy()->addDay()->startOfDay()) : null;

            // Batch Query 2: Actual Attendance records matching all active filters (including status)
            $attendanceQuery = Attendance::withoutGlobalScopes()
                ->with([
                    'workSchedule' => fn ($wq) => $wq->withoutGlobalScopes()->with([
                        'shift' => fn ($sq) => $sq->withoutGlobalScopes()->withTrashed(),
                    ]),
                ])
                ->whereIn('employee_id', $targetEmployeeIds);

            if ($scopedCompanyId !== null) {
                $attendanceQuery->where('company_id', $scopedCompanyId);
            }

            if ($startBound !== null) {
                $attendanceQuery->where('clock_in_at', '>=', $startBound);
            }
            if ($endExclusiveBound !== null) {
                $attendanceQuery->where('clock_in_at', '<', $endExclusiveBound);
            }

            if ($filterStatus !== 'all' && in_array($filterStatus, self::VALID_STATUSES, true)) {
                $attendanceQuery->where('status', $filterStatus);
            }

            $attendances = $attendanceQuery
                ->orderBy('clock_in_at')
                ->orderBy('id')
                ->get();

            foreach ($attendances as $attendance) {
                $emp = $employeesById->get($attendance->employee_id);
                $clockInLocal = $attendance->clock_in_at?->copy()->timezone($timezone);
                $clockOutLocal = $attendance->clock_out_at?->copy()->timezone($timezone);

                $wsDate = $attendance->workSchedule?->schedule_date;
                $wsDateStr = $wsDate instanceof CarbonInterface
                    ? $wsDate->toDateString()
                    : ($wsDate ? Carbon::parse($wsDate, $timezone)->toDateString() : null);

                $attendanceDate = $clockInLocal?->toDateString() ?? ($wsDateStr ?? '-');
                $shiftCode = $attendance->workSchedule?->shift?->code
                    ?? ($attendance->workSchedule !== null && ! $attendance->workSchedule->isOff()
                        ? __('dashboard.custom_shift_code')
                        : '-');

                $statusKey = 'attendance.status_'.$attendance->status;
                $statusLabel = __($statusKey) !== $statusKey ? __($statusKey) : (string) $attendance->status;
                $cleanNotes = $this->normalizeSingleLineText($attendance->notes);

                $rows[] = [
                    'row_type' => 'attendance',
                    'row_order' => 1,
                    'date' => $attendanceDate,
                    'employee_id' => (int) $attendance->employee_id,
                    'payroll_code' => (string) ($emp?->getAttribute('payroll_code') ?: ($emp?->id ?? $attendance->employee_id ?? '')),
                    'employee_name' => (string) ($emp?->user?->name ?? '-'),
                    'department_name' => (string) ($emp?->department?->name ?? '-'),
                    'shift_code' => (string) $shiftCode,
                    'clock_in' => $clockInLocal?->format('H:i:s') ?? '-',
                    'clock_out' => $clockOutLocal?->format('H:i:s') ?? '-',
                    'clock_in_sort' => $clockInLocal?->format('Y-m-d H:i:s') ?? '9999-12-31 23:59:59',
                    'late_minutes' => (string) (int) ($attendance->late_minutes ?? 0),
                    'early_leave_minutes' => (string) (int) ($attendance->early_leave_minutes ?? 0),
                    'status_label' => $statusLabel,
                    'notes' => $cleanNotes,
                ];
            }

            // Merge Day Off and/or Approved Leave rows when at least one option is enabled
            if ($mergeActive && $dateFromStr !== null && $dateToStr !== null) {
                // Batch Query 3: Unfiltered non-rejected attendance presence set for precedence guard
                $presenceQuery = DB::table('attendances')
                    ->select(['employee_id', 'clock_in_at'])
                    ->whereIn('employee_id', $targetEmployeeIds)
                    ->where('status', '!=', 'rejected')
                    ->whereNotNull('clock_in_at')
                    ->where('clock_in_at', '>=', $startBound)
                    ->where('clock_in_at', '<', $endExclusiveBound);

                if ($scopedCompanyId !== null) {
                    $presenceQuery->where('company_id', $scopedCompanyId);
                }

                $appTz = (string) config('app.timezone', 'Asia/Jakarta');
                $presentKeys = [];
                foreach ($presenceQuery->get() as $attRow) {
                    $localDate = Carbon::parse($attRow->clock_in_at, $appTz)->timezone($timezone)->toDateString();
                    $presentKeys[((int) $attRow->employee_id).'|'.$localDate] = true;
                }

                // Batch Query 4: Published work schedules within active date range
                $schedulesQuery = WorkSchedule::withoutGlobalScopes()
                    ->with(['shift' => fn ($sq) => $sq->withoutGlobalScopes()->withTrashed()])
                    ->whereIn('employee_id', $targetEmployeeIds)
                    ->where('status', 'published')
                    ->whereDate('schedule_date', '>=', $dateFromStr)
                    ->whereDate('schedule_date', '<=', $dateToStr);

                if ($scopedCompanyId !== null) {
                    $schedulesQuery->where('company_id', $scopedCompanyId);
                }

                $schedulesGrouped = $schedulesQuery->get()->groupBy(function (WorkSchedule $ws) use ($timezone): string {
                    $dStr = $ws->schedule_date instanceof CarbonInterface
                        ? $ws->schedule_date->toDateString()
                        : Carbon::parse($ws->schedule_date, $timezone)->toDateString();

                    return ((int) $ws->employee_id).'|'.$dStr;
                });

                $lockedLeaveScheduleByKey = [];
                $regularDayOffKeys = [];
                $referencedLeaveIds = [];

                foreach ($schedulesGrouped as $key => $daySchedules) {
                    $lockedRow = $daySchedules->first(fn (WorkSchedule $ws): bool => $ws->isLockedLeave());
                    if ($lockedRow !== null) {
                        $meta = $lockedRow->parseLeaveMetadata();
                        $lockedLeaveScheduleByKey[$key] = $meta;
                        if (isset($meta['leave_request_id']) && is_numeric($meta['leave_request_id'])) {
                            $referencedLeaveIds[] = (int) $meta['leave_request_id'];
                        }

                        continue;
                    }

                    $allRegularOff = $daySchedules->isNotEmpty()
                        && $daySchedules->every(fn (WorkSchedule $ws): bool => $ws->isOff());

                    if ($allRegularOff) {
                        $regularDayOffKeys[$key] = true;
                    }
                }

                $referencedLeaveIds = array_values(array_unique($referencedLeaveIds));

                // Batch Query 5: Approved leave requests overlapping active range OR referenced by LEAVE: roster notes
                $leavesQuery = LeaveRequest::withoutGlobalScopes()
                    ->with(['leaveType' => fn ($lq) => $lq->withoutGlobalScopes()])
                    ->whereIn('employee_id', $targetEmployeeIds)
                    ->where('status', LeaveRequest::STATUS_APPROVED)
                    ->where(function ($q) use ($dateFromStr, $dateToStr, $referencedLeaveIds): void {
                        $q->where(function ($overlap) use ($dateFromStr, $dateToStr): void {
                            $overlap->whereDate('start_date', '<=', $dateToStr)
                                ->whereDate('end_date', '>=', $dateFromStr);
                        });
                        if ($referencedLeaveIds !== []) {
                            $q->orWhereIn('id', $referencedLeaveIds);
                        }
                    });

                if ($scopedCompanyId !== null) {
                    $leavesQuery->where('company_id', $scopedCompanyId);
                }

                $approvedLeaves = $leavesQuery->get();
                $approvedLeavesById = $approvedLeaves->keyBy('id');
                $approvedLeaveByKey = [];

                $rangeStart = Carbon::parse($dateFromStr, $timezone)->startOfDay();
                $rangeEnd = Carbon::parse($dateToStr, $timezone)->startOfDay();

                foreach ($approvedLeaves as $leaveReq) {
                    $lStart = Carbon::parse($leaveReq->start_date, $timezone)->startOfDay()->max($rangeStart);
                    $lEnd = Carbon::parse($leaveReq->end_date, $timezone)->startOfDay()->min($rangeEnd);

                    $cursor = $lStart->copy();
                    while ($cursor->lessThanOrEqualTo($lEnd)) {
                        $k = ((int) $leaveReq->employee_id).'|'.$cursor->toDateString();
                        if (! isset($approvedLeaveByKey[$k])) {
                            $approvedLeaveByKey[$k] = $leaveReq;
                        }
                        $cursor->addDay();
                    }
                }

                // Union all candidate keys and apply strict precedence:
                // 1) Actual Attendance (non-rejected)  2) Approved Leave  3) Regular Weekly Day Off
                $candidateKeys = array_unique(array_merge(
                    array_keys($lockedLeaveScheduleByKey),
                    array_keys($approvedLeaveByKey),
                    array_keys($regularDayOffKeys)
                ));

                foreach ($candidateKeys as $key) {
                    if (isset($presentKeys[$key])) {
                        continue;
                    }

                    [$empIdStr, $dateStr] = explode('|', $key, 2);
                    $empId = (int) $empIdStr;
                    $emp = $employeesById->get($empId);
                    if ($emp === null) {
                        continue;
                    }

                    $isLeaveDate = isset($lockedLeaveScheduleByKey[$key])
                        || (isset($approvedLeaveByKey[$key]) && ! isset($regularDayOffKeys[$key]));

                    if ($isLeaveDate) {
                        if ($includeLeave) {
                            $meta = $lockedLeaveScheduleByKey[$key] ?? null;
                            $leaveReq = ($meta !== null && isset($meta['leave_request_id']))
                                ? ($approvedLeavesById->get((int) $meta['leave_request_id']) ?? $approvedLeaveByKey[$key] ?? null)
                                : ($approvedLeaveByKey[$key] ?? null);

                            $notes = $this->formatLeaveNotes($leaveReq, $meta);

                            $rows[] = [
                                'row_type' => 'leave',
                                'row_order' => 2,
                                'date' => $dateStr,
                                'employee_id' => $empId,
                                'payroll_code' => (string) ($emp->getAttribute('payroll_code') ?: $emp->id),
                                'employee_name' => (string) ($emp->user?->name ?? '-'),
                                'department_name' => (string) ($emp->department?->name ?? '-'),
                                'shift_code' => 'OFF',
                                'clock_in' => '',
                                'clock_out' => '',
                                'clock_in_sort' => '9999-12-31 23:59:59',
                                'late_minutes' => '',
                                'early_leave_minutes' => '',
                                'status_label' => __('attendance.export_status_leave'),
                                'notes' => $notes,
                            ];
                        }

                        continue;
                    }

                    if ($includeDayOff && isset($regularDayOffKeys[$key])) {
                        $rows[] = [
                            'row_type' => 'day_off',
                            'row_order' => 3,
                            'date' => $dateStr,
                            'employee_id' => $empId,
                            'payroll_code' => (string) ($emp->getAttribute('payroll_code') ?: $emp->id),
                            'employee_name' => (string) ($emp->user?->name ?? '-'),
                            'department_name' => (string) ($emp->department?->name ?? '-'),
                            'shift_code' => 'OFF',
                            'clock_in' => '',
                            'clock_out' => '',
                            'clock_in_sort' => '9999-12-31 23:59:59',
                            'late_minutes' => '',
                            'early_leave_minutes' => '',
                            'status_label' => __('roster.day_off_label'),
                            'notes' => '',
                        ];
                    }
                }
            }
        }

        // Strict chronological daily ordering: date ASC, employee_name ASC (case-insensitive), row type, clock_in ASC
        usort($rows, static function (array $a, array $b): int {
            $dateCmp = strcmp((string) $a['date'], (string) $b['date']);
            if ($dateCmp !== 0) {
                return $dateCmp;
            }

            $nameCmp = strcmp(
                mb_strtolower((string) $a['employee_name'], 'UTF-8'),
                mb_strtolower((string) $b['employee_name'], 'UTF-8')
            );
            if ($nameCmp !== 0) {
                return $nameCmp;
            }

            $typeCmp = ((int) $a['row_order']) <=> ((int) $b['row_order']);
            if ($typeCmp !== 0) {
                return $typeCmp;
            }

            return strcmp((string) $a['clock_in_sort'], (string) $b['clock_in_sort']);
        });

        return [
            'company' => $company,
            'timezone' => $timezone,
            'date_from' => $dateFromStr,
            'date_to' => $dateToStr,
            'used_current_month_fallback' => $usedCurrentMonthFallback,
            'department_label' => $departmentLabel,
            'status_label' => $statusLabelSummary,
            'search' => $filterSearch,
            'include_day_off' => $includeDayOff,
            'include_leave' => $includeLeave,
            'headers' => $this->getCsvHeaders(),
            'rows' => $rows,
            'printed_at' => $nowLocal,
        ];
    }

    /**
     * Format the Leave notes column as "{Leave Type Name} — {reason}", or "{Leave Type Name}" when reason is blank.
     *
     * @param  array{code: string, leave_request_id: ?int, label: string, remarks: string}|null  $meta
     */
    private function formatLeaveNotes(?LeaveRequest $leaveReq, ?array $meta): string
    {
        if ($leaveReq !== null) {
            $leaveTypeName = trim((string) ($leaveReq->leaveType?->name ?? $leaveReq->leaveType?->code ?? __('attendance.export_status_leave')));
            $reason = $this->normalizeSingleLineText($leaveReq->reason);

            return $reason !== '' ? "{$leaveTypeName} — {$reason}" : $leaveTypeName;
        }

        if ($meta !== null) {
            $remarks = $this->normalizeSingleLineText($meta['remarks'] ?? '');
            if ($remarks !== '' && str_contains($remarks, ':')) {
                [$typePart, $reasonPart] = array_map('trim', explode(':', $remarks, 2));
                if ($typePart !== '') {
                    return $reasonPart !== '' ? "{$typePart} — {$reasonPart}" : $typePart;
                }
            }

            return $remarks !== '' ? $remarks : (string) ($meta['code'] ?? __('attendance.export_status_leave'));
        }

        return __('attendance.export_status_leave');
    }

    /**
     * Collapse newlines and trim surrounding whitespace for clean CSV/PDF table cells.
     */
    private function normalizeSingleLineText(?string $value): string
    {
        if ($value === null) {
            return '';
        }

        $collapsed = preg_replace('/\s+/u', ' ', str_replace(["\r", "\n"], ' ', $value));

        return trim((string) $collapsed);
    }

    /**
     * Convert a local company-timezone Carbon bound into a driver-safe database timestamp value
     * (explicit UTC ISO-8601 on PostgreSQL timestampTz, app-timezone naive datetime on SQLite).
     */
    public function formatTimestampBoundForDb(Carbon $localDt, ?string $driver = null): string
    {
        $resolvedDriver = $driver ?? DB::connection()->getDriverName();

        if ($resolvedDriver === 'pgsql') {
            return $localDt->copy()->utc()->toIso8601String();
        }

        $appTz = (string) config('app.timezone', 'Asia/Jakarta');

        return $localDt->copy()->utc()->timezone($appTz)->format('Y-m-d H:i:s');
    }
}
