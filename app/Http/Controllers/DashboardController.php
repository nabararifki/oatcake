<?php

namespace App\Http\Controllers;

use App\Models\Company;
use App\Models\Department;
use App\Models\Employee;
use App\Models\PublicHoliday;
use App\Models\User;
use App\Models\WorkSchedule;
use App\Services\AttendanceGeofenceService;
use App\Services\LeaveLedgerService;
use App\Services\UserQrPayloadResolver;
use Carbon\Carbon;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\View\View;

class DashboardController extends Controller
{
    public function __construct(
        private readonly AttendanceGeofenceService $geofenceService,
        private readonly LeaveLedgerService $leaveLedgerService
    ) {}
    /**
     * Resolve deterministic shift filter metadata for a work schedule (template or custom without shift_id).
     *
     * @return array{
     *     shift_filter_key: string,
     *     shift_id: ?int,
     *     shift_code: string,
     *     shift_name: string,
     *     start_time: string,
     *     end_time: string,
     *     color_badge: string,
     *     is_custom: bool
     * }
     */
    protected function resolveShiftFilterMeta(WorkSchedule $ws): array
    {
        $effectiveStart = $ws->getEffectiveStartTime();
        $effectiveEnd = $ws->getEffectiveEndTime();
        $effectiveStartShort = $effectiveStart !== '' ? substr($effectiveStart, 0, 5) : '-';
        $effectiveEndShort = $effectiveEnd !== '' ? substr($effectiveEnd, 0, 5) : '-';

        if ($ws->shift_id !== null && $ws->shift !== null) {
            $tplStart = ! empty($ws->shift->start_time) ? substr((string) $ws->shift->start_time, 0, 5) : $effectiveStartShort;
            $tplEnd = ! empty($ws->shift->end_time) ? substr((string) $ws->shift->end_time, 0, 5) : $effectiveEndShort;

            return [
                'shift_filter_key' => 'shift:' . $ws->shift_id,
                'shift_id' => (int) $ws->shift_id,
                'shift_code' => (string) $ws->shift->code,
                'shift_name' => (string) $ws->shift->name,
                'start_time' => $tplStart,
                'end_time' => $tplEnd,
                'color_badge' => (string) ($ws->shift->color_badge ?: '#64748B'),
                'is_custom' => false,
            ];
        }

        return [
            'shift_filter_key' => sprintf('custom:%s-%s', $effectiveStartShort, $effectiveEndShort),
            'shift_id' => null,
            'shift_code' => __('dashboard.custom_shift_code'),
            'shift_name' => __('dashboard.custom_shift_name'),
            'start_time' => $effectiveStartShort,
            'end_time' => $effectiveEndShort,
            'color_badge' => '#64748B',
            'is_custom' => true,
        ];
    }

    /**
     * Resolve today's cross-department work schedules for the active tenant company.
     * Regular users (role: user) only see 'published' schedules; Managers/Admins also see 'draft'.
     *
     * @return array<string, mixed>
     */
    protected function resolveTodaySchedulesData(User $user, ?Company $activeCompany): array
    {
        $scheduleCompany = $activeCompany ?? ($user->isSuperAdmin() ? Company::orderBy('id')->first() : $user->company);
        $today = Carbon::today('Asia/Jakarta');
        $todayDate = $today->toDateString();
        $todayFormatted = $today->translatedFormat('d F Y');
        $todayOriginFormatted = $today->translatedFormat('d M Y');
        $yesterday = $today->copy()->subDay();
        $yesterdayDate = $yesterday->toDateString();
        $yesterdayFormatted = $yesterday->translatedFormat('d M Y');

        if (! $scheduleCompany) {
            return [
                'todayDate' => $todayDate,
                'todayFormatted' => $todayFormatted,
                'todaySchedules' => collect(),
                'todaySchedulesByDepartment' => collect(),
                'todayMods' => collect(),
                'todaySchedulesPayload' => [],
                'todayAvailableShifts' => [],
                'todayUniqueStaffCount' => 0,
            ];
        }

        $scheduleRelations = [
            'employee' => fn ($q) => $q->withoutGlobalScopes()->with([
                'user',
                'department' => fn ($dq) => $dq->withoutGlobalScopes(),
                'tags' => fn ($tq) => $tq->withoutGlobalScopes(),
            ]),
            'shift' => fn ($q) => $q->withoutGlobalScopes()->withTrashed(),
            'dutyTag' => fn ($q) => $q->withoutGlobalScopes(),
        ];

        $activeWorkingShiftFilter = function ($query): void {
            $query->where(function ($q): void {
                $q->whereNotNull('shift_id')
                    ->whereHas('shift', fn ($sq) => $sq->withoutGlobalScopes()->withTrashed()->whereRaw('UPPER(code) != ?', ['OFF']));
            })->orWhere(function ($q): void {
                $q->whereNull('shift_id')
                    ->whereNotNull('custom_start_time')
                    ->whereNotNull('custom_end_time');
            });
        };

        $todayOnlySchedules = WorkSchedule::withoutGlobalScopes()
            ->where('company_id', $scheduleCompany->id)
            ->where('schedule_date', $todayDate)
            ->where('status', '!=', 'pending_delete')
            ->where($activeWorkingShiftFilter)
            ->where(fn ($q) => $q->whereNull('notes')->orWhere('notes', 'not like', 'LEAVE:%'))
            ->when($user->isUser(), fn ($q) => $q->published())
            ->with($scheduleRelations)
            ->orderBy('id')
            ->get()
            ->reject(fn (WorkSchedule $ws) => $ws->isOff())
            ->map(function (WorkSchedule $ws) use ($todayOriginFormatted): WorkSchedule {
                $ws->setAttribute('is_overnight_from_yesterday', false);
                $ws->setAttribute('origin_date_formatted', $todayOriginFormatted);

                return $ws;
            })
            ->values();

        // Sertakan shift overnight terpublikasi yang dimulai kemarin agar tetap terlihat sepanjang hari ini.
        $yesterdayOvernightSchedules = WorkSchedule::withoutGlobalScopes()
            ->where('company_id', $scheduleCompany->id)
            ->where('schedule_date', $yesterdayDate)
            ->where('status', 'published')
            ->where($activeWorkingShiftFilter)
            ->where(fn ($q) => $q->whereNull('notes')->orWhere('notes', 'not like', 'LEAVE:%'))
            ->with($scheduleRelations)
            ->orderBy('id')
            ->get()
            ->filter(fn (WorkSchedule $ws) => $ws->isOvernightShift())
            ->map(function (WorkSchedule $ws) use ($yesterdayFormatted): WorkSchedule {
                $ws->setAttribute('is_overnight_from_yesterday', true);
                $ws->setAttribute('origin_date_formatted', $yesterdayFormatted);

                return $ws;
            })
            ->values();

        // Gabungkan berurutan (tanpa key employee_id) agar shift malam kemarin + hari ini tidak saling menimpa.
        $todaySchedules = $yesterdayOvernightSchedules->concat($todayOnlySchedules)
            ->map(function (WorkSchedule $ws): WorkSchedule {
                $meta = $this->resolveShiftFilterMeta($ws);
                $ws->setAttribute('shift_filter_key', $meta['shift_filter_key']);
                $ws->setAttribute('shift_display_code', $meta['shift_code']);
                $ws->setAttribute('shift_display_name', $meta['shift_name']);
                $ws->setAttribute('shift_display_color', $meta['color_badge']);

                return $ws;
            })
            ->values();

        $todaySchedulesByDepartment = $todaySchedules->groupBy(
            fn (WorkSchedule $ws) => $ws->employee?->department?->name ?? '-'
        );

        $todayMods = $todaySchedules->filter(function (WorkSchedule $ws): bool {
            if ($ws->isOff()) {
                return false;
            }

            return $ws->shift?->code === 'MOD'
                || $ws->dutyTag?->code === 'MOD_ELIGIBLE'
                || $ws->dutyTag?->system_code === 'MOD_ELIGIBLE'
                || ($ws->employee?->hasTag('MOD_ELIGIBLE') ?? false);
        })->values();

        $todayAvailableShiftsMap = [];
        foreach ($todaySchedules as $ws) {
            $meta = $this->resolveShiftFilterMeta($ws);
            $key = $meta['shift_filter_key'];

            if (! isset($todayAvailableShiftsMap[$key])) {
                $todayAvailableShiftsMap[$key] = [
                    'shift_filter_key' => $key,
                    'shift_id' => $meta['shift_id'],
                    'shift_code' => $meta['shift_code'],
                    'shift_name' => $meta['shift_name'],
                    'start_time' => $meta['start_time'],
                    'end_time' => $meta['end_time'],
                    'color_badge' => $meta['color_badge'],
                    'is_custom' => $meta['is_custom'],
                    'employee_ids' => [],
                ];
            }

            if ($ws->employee_id !== null) {
                $todayAvailableShiftsMap[$key]['employee_ids'][(int) $ws->employee_id] = true;
            }
        }

        $todayAvailableShifts = array_values(array_map(function (array $item): array {
            $staffCount = count($item['employee_ids']);
            unset($item['employee_ids']);
            $item['staff_count'] = $staffCount;

            return $item;
        }, $todayAvailableShiftsMap));

        usort($todayAvailableShifts, function (array $a, array $b): int {
            $startCmp = strcmp((string) $a['start_time'], (string) $b['start_time']);
            if ($startCmp !== 0) {
                return $startCmp;
            }

            $nameCmp = strcmp(mb_strtolower((string) $a['shift_name']), mb_strtolower((string) $b['shift_name']));
            if ($nameCmp !== 0) {
                return $nameCmp;
            }

            return strcmp((string) $a['shift_filter_key'], (string) $b['shift_filter_key']);
        });

        $todayUniqueStaffCount = $todaySchedules->pluck('employee_id')->filter()->unique()->count();

        $todaySchedulesPayload = $todaySchedules->map(function (WorkSchedule $ws) use ($todayDate, $todayOriginFormatted, $yesterdayDate, $yesterdayFormatted): array {
            $meta = $this->resolveShiftFilterMeta($ws);
            $startStr = $ws->getEffectiveStartTime();
            $endStr = $ws->getEffectiveEndTime();
            $isFromYesterday = (bool) $ws->getAttribute('is_overnight_from_yesterday');
            $isMod = ! $ws->isOff() && (
                $ws->shift?->code === 'MOD'
                || $ws->dutyTag?->code === 'MOD_ELIGIBLE'
                || $ws->dutyTag?->system_code === 'MOD_ELIGIBLE'
                || ($ws->employee?->hasTag('MOD_ELIGIBLE') ?? false)
            );

            return [
                'id' => $ws->id,
                'uuid' => $ws->uuid,
                'company_id' => $ws->company_id,
                'employee_id' => $ws->employee_id,
                'employee_name' => $ws->employee?->user?->name ?? '-',
                'avatar_url' => $ws->employee?->user?->avatar_src,
                'position' => $ws->employee?->position ?? '-',
                'department_id' => $ws->employee?->department_id,
                'department_code' => $ws->employee?->department?->code ?? '-',
                'department_name' => $ws->employee?->department?->name ?? '-',
                'shift_id' => $ws->shift_id,
                'shift_filter_key' => $meta['shift_filter_key'],
                'is_custom_shift' => $meta['is_custom'],
                'shift_code' => $meta['shift_code'],
                'shift_name' => $meta['shift_name'],
                'color_badge' => $meta['color_badge'],
                'start_time' => $startStr !== '' ? substr($startStr, 0, 5) : '-',
                'end_time' => $endStr !== '' ? substr($endStr, 0, 5) : '-',
                'effective_start_time' => $startStr,
                'effective_end_time' => $endStr,
                'duration_hours' => $ws->getDurationInHours(),
                'is_off' => $ws->isOff(),
                'status' => $ws->status,
                'duty_tag_code' => $ws->dutyTag?->code,
                'is_mod' => $isMod,
                'schedule_date' => $ws->schedule_date instanceof Carbon ? $ws->schedule_date->toDateString() : (string) $ws->schedule_date,
                'is_overnight' => $ws->isOvernightShift(),
                'is_overnight_from_yesterday' => $isFromYesterday,
                'origin_date' => $isFromYesterday ? $yesterdayDate : $todayDate,
                'origin_date_formatted' => (string) ($ws->getAttribute('origin_date_formatted') ?: ($isFromYesterday ? $yesterdayFormatted : $todayOriginFormatted)),
            ];
        })->values()->all();

        return [
            'todayDate' => $todayDate,
            'todayFormatted' => $todayFormatted,
            'todaySchedules' => $todaySchedules,
            'todaySchedulesByDepartment' => $todaySchedulesByDepartment,
            'todayMods' => $todayMods,
            'todaySchedulesPayload' => $todaySchedulesPayload,
            'todayAvailableShifts' => $todayAvailableShifts,
            'todayUniqueStaffCount' => $todayUniqueStaffCount,
        ];
    }

    /**
     * Display the role-aware multi-tier dashboard.
     */
    public function index(Request $request): View|JsonResponse
    {
        $user = User::with([
            'company',
            'employee.company',
            'employee.department',
            'employee.tags',
            'employee.manager.user',
        ])->findOrFail($request->user()->id);

        $isSuperAdmin = $user->isSuperAdmin();
        $employee = $user->employee;

        $activeCompany = $isSuperAdmin && session('active_company_id')
            ? Company::find(session('active_company_id'))
            : $user->company;

        $company = $activeCompany ?? $employee?->company ?? $user->company;
        $companyId = $company?->id;

        $todayWib = today('Asia/Jakarta');
        $nowWib = Carbon::now('Asia/Jakarta');
        $isHoliday = PublicHoliday::isHoliday($todayWib, $companyId);

        $todayAttendance = null;
        $todaySchedule = null;
        $todaySessionsState = null;
        $isTodayAttendanceClosedWithoutClockOut = false;
        $annualLeaveBalance = 0;
        $dpBalance = 0;
        $eoBalance = 0;

        if ($employee) {
            $annualLeaveBalance = (int) $this->leaveLedgerService->getBalance($employee, 'AL');
            $dpBalance = (int) $this->leaveLedgerService->getBalance($employee, 'DP');
            $eoBalance = (int) $this->leaveLedgerService->getBalance($employee, 'EO');
        }

        if (! $isSuperAdmin && $employee) {
            $this->geofenceService->resolveHangingAttendances((int) $employee->id, $nowWib, $company?->timezone);
            $todaySchedule = $this->geofenceService->resolveTodaySchedule($employee, $nowWib, false);
            $todaySessionsState = $this->geofenceService->resolveTodaySessionsState($employee, $nowWib);
            $todayAttendance = $this->geofenceService->resolveTodayAttendance($employee, $nowWib, $todaySchedule);
            $isTodayAttendanceClosedWithoutClockOut = $todayAttendance !== null
                && $this->geofenceService->isClosedWithoutClockOut($todayAttendance, $nowWib, $company?->timezone);
        }

        $hasActiveScheduleToday = $employee !== null
            && (
                ($todaySessionsState['working_schedules'] ?? collect())->isNotEmpty()
                || ($todaySchedule !== null && ! $todaySchedule->isOff())
            )
            && ! $this->geofenceService->isEmployeeOnApprovedLeave($employee, $nowWib);
        $autoAssignShiftEnabled = (bool) ($company?->auto_assign_shift_on_clock_in ?? true);
        $isClockInBlockedByUnscheduledPolicy = ! $isSuperAdmin
            && $employee !== null
            && ! $hasActiveScheduleToday
            && ! $autoAssignShiftEnabled
            && ! $todayAttendance;

        $managerStats = null;
        $subordinates = collect();
        $corporateStats = null;
        $departmentBreakdown = collect();
        $platformStats = null;
        $tenants = collect();

        // Tier: Manager (Department-level metrics & subordinates)
        if ($user->isManager()) {
            $department = $user->employee?->department;
            $deptId = $department?->id ?? 0;

            $departmentTeam = Employee::with(['user', 'department', 'tags'])
                ->active()
                ->where('department_id', $deptId)
                ->orderBy('id')
                ->get();

            $directSubordinates = $user->employee
                ? Employee::with(['user', 'department', 'tags'])
                    ->active()
                    ->where('company_id', $user->employee->company_id)
                    ->where('manager_id', $user->employee->id)
                    ->orderBy('id')
                    ->get()
                : collect();

            $subordinates = $directSubordinates->isNotEmpty()
                ? $directSubordinates
                : $departmentTeam->where('id', '!=', $user->employee?->id)->values();

            $managerStats = [
                'department_name' => $department?->name ?? '-',
                'department_code' => $department?->code ?? '-',
                'total_team_members' => $departmentTeam->count(),
                'is_operational' => (bool) ($department?->is_operational ?? false),
                'operational_label' => ($department?->is_operational ?? false)
                    ? __('common.operational_24h')
                    : __('common.regular_office_hours'),
                'min_staff_per_shift' => $department?->min_staff_per_shift ?? 1,
            ];
        }

        // Tier: Admin & Super User (Corporate-wide metrics & geofence)
        if ($user->isAdmin() || $user->isSuperUser() || ($user->isSuperAdmin() && $activeCompany)) {
            $departmentBreakdown = Department::withCount([
                'employees as active_employees_count' => fn ($query) => $query->active(),
            ])
                ->orderBy('code')
                ->get();

            $operationalCount = $departmentBreakdown->where('is_operational', true)->count();
            $backOfficeCount = $departmentBreakdown->where('is_operational', false)->count();

            $corporateStats = [
                'total_active_employees' => Employee::active()->count(),
                'total_departments' => $departmentBreakdown->count(),
                'operational_departments' => $operationalCount,
                'back_office_departments' => $backOfficeCount,
                'ratio_label' => __('common.ratio_summary', [
                    'operational' => $operationalCount,
                    'back_office' => $backOfficeCount,
                ]),
                'geofence_lat' => $activeCompany?->latitude,
                'geofence_lng' => $activeCompany?->longitude,
                'geofence_radius' => $activeCompany?->geofence_radius_meters,
            ];
        }

        // Tier: Super Admin (Platform-wide overview & context switcher)
        if ($user->isSuperAdmin()) {
            $tenants = Company::orderBy('name')->get();

            $platformStats = [
                'total_companies' => $tenants->count(),
                'total_users_global' => User::count(),
                'active_company' => $activeCompany,
            ];
        }

        $todayData = $this->resolveTodaySchedulesData($user, $activeCompany);
        $todayDate = $todayData['todayDate'];
        $todayFormatted = $todayData['todayFormatted'];
        $todaySchedules = $todayData['todaySchedules'];
        $todaySchedulesByDepartment = $todayData['todaySchedulesByDepartment'];
        $todayMods = $todayData['todayMods'];
        $todaySchedulesPayload = $todayData['todaySchedulesPayload'];
        $todayAvailableShifts = $todayData['todayAvailableShifts'];
        $todayUniqueStaffCount = $todayData['todayUniqueStaffCount'];

        if ($request->wantsJson()) {
            return response()->json([
                'date' => $todayDate,
                'formatted_date' => $todayFormatted,
                'total_scheduled' => $todaySchedules->count(),
                'total_unique_staff' => $todayUniqueStaffCount,
                'available_shifts' => $todayAvailableShifts,
                'schedules' => $todaySchedulesPayload,
                'mods' => array_values(array_filter($todaySchedulesPayload, fn (array $item) => $item['is_mod'])),
            ]);
        }

        return view('dashboard', compact(
            'user',
            'isSuperAdmin',
            'employee',
            'company',
            'activeCompany',
            'todayAttendance',
            'todaySchedule',
            'todaySessionsState',
            'isTodayAttendanceClosedWithoutClockOut',
            'hasActiveScheduleToday',
            'autoAssignShiftEnabled',
            'isClockInBlockedByUnscheduledPolicy',
            'annualLeaveBalance',
            'dpBalance',
            'eoBalance',
            'isHoliday',
            'managerStats',
            'subordinates',
            'corporateStats',
            'departmentBreakdown',
            'platformStats',
            'tenants',
            'todayDate',
            'todayFormatted',
            'todaySchedules',
            'todaySchedulesByDepartment',
            'todayMods',
            'todaySchedulesPayload',
            'todayAvailableShifts',
            'todayUniqueStaffCount'
        ));
    }

    /**
     * Switch the active tenant context for Super Admin.
     */
    public function switchCompany(Request $request): RedirectResponse
    {
        Gate::authorize('viewAny', Company::class);

        $companyId = $request->input('company_id');

        if (empty($companyId)) {
            session()->forget('active_company_id');
        } else {
            $company = Company::findOrFail($companyId);
            session(['active_company_id' => $company->id]);
        }

        return redirect()
            ->route('dashboard')
            ->with('status', __('company.context_switched_successfully'));
    }

    /**
     * Lazy-load the authenticated user's resolved QR modal payload.
     */
    public function showQr(Request $request): JsonResponse
    {
        $user = $request->user();
        abort_unless($user !== null && $user->is_active, 403);

        $company = $this->resolveQrCompany($user);
        if ($company === null || ! $company->qr_enabled) {
            abort(403);
        }

        return response()->json(
            app(UserQrPayloadResolver::class)->resolveForUser($user, $company)
        );
    }

    /**
     * Save or reset the authenticated user's custom QR static string when permitted by company policy.
     */
    public function updateCustomQr(Request $request): JsonResponse
    {
        $user = $request->user();
        abort_unless($user !== null && $user->is_active, 403);

        $company = $this->resolveQrCompany($user);
        if ($company === null || ! $company->qr_enabled || ! $company->qr_allow_user_custom) {
            abort(403);
        }

        $validated = $request->validate([
            'custom_qr_value' => ['nullable', 'string', 'max:255'],
        ]);

        $rawValue = $validated['custom_qr_value'] ?? null;
        $cleaned = is_string($rawValue) && trim($rawValue) !== '' ? trim($rawValue) : null;

        $user->forceFill(['custom_qr_value' => $cleaned])->save();

        $payload = app(UserQrPayloadResolver::class)->resolveForUser($user->fresh(), $company);

        return response()->json(array_merge(
            [
                'success' => true,
                'message' => $cleaned !== null ? __('dashboard.qr_custom_saved') : __('dashboard.qr_custom_reset'),
            ],
            $payload
        ));
    }

    /**
     * Resolve the active tenant company for Dashboard QR endpoints.
     */
    protected function resolveQrCompany(User $user): ?Company
    {
        if ($user->isSuperAdmin() && session('active_company_id')) {
            return Company::find(session('active_company_id'));
        }

        return $user->company ?? $user->employee?->company;
    }
}
