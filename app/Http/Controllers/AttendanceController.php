<?php

namespace App\Http\Controllers;

use App\Jobs\SendWebPushNotificationJob;
use App\Models\Attendance;
use App\Models\Company;
use App\Models\Department;
use App\Models\Employee;
use App\Models\PublicHoliday;
use App\Models\User;
use App\Models\WorkSchedule;
use App\Models\BroadcastMessage;
use App\Services\AttendanceExportService;
use App\Services\AttendanceGeofenceService;
use App\Services\AttendancePhotoService;
use App\Services\BroadcastMessageService;
use App\Services\DpCommitService;
use App\Services\WebPushService;
use App\Support\WebPushNotificationRegistry;
use Barryvdh\DomPDF\Facade\Pdf;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Throwable;

class AttendanceController extends Controller
{
    public function __construct(
        private readonly AttendanceGeofenceService $geofenceService,
        private readonly AttendancePhotoService $photoService,
        private readonly DpCommitService $dpCommitService,
        private readonly ?WebPushService $webPushService = null,
        private readonly ?BroadcastMessageService $broadcastMessageService = null,
        private readonly ?AttendanceExportService $exportService = null
    ) {}

    /**
     * Display the centralized RBAC-scoped attendance history and audit log.
     */
    public function index(Request $request): View
    {
        $user = $request->user();
        $employee = $user->employee?->load(['department', 'company', 'tags']);
        $company = $this->resolveAttendanceCompany($user, $employee);

        $nowWib = Carbon::now('Asia/Jakarta');
        $todayDate = $nowWib->toDateString();

        if ($employee !== null) {
            $this->geofenceService->resolveHangingAttendances((int) $employee->id, $nowWib, $company?->timezone);
        }

        $todaySchedule = $employee
            ? $this->geofenceService->resolveTodaySchedule($employee, $nowWib, false)
            : null;

        $todayHoliday = PublicHoliday::findHolidayForDate($todayDate, $company?->id);

        $isAdminTier = $user->isSuperAdmin() || $user->isSuperUser() || $user->isAdmin();
        $isManagerTier = $user->isSupervisorOrManager();
        $hasViewAllAttendances = $employee !== null && $employee->hasTag('VIEW_ALL_ATTENDANCES');
        $canViewAllDepartments = $isAdminTier || $hasViewAllAttendances;
        $canFilterDepartment = $canViewAllDepartments;
        $canSearchStaff = $canViewAllDepartments || $isManagerTier;
        $showEmployeeColumn = $canViewAllDepartments || $isManagerTier;

        $departments = collect();
        if ($canFilterDepartment && $company !== null) {
            $departments = Department::withoutGlobalScopes()
                ->where('company_id', $company->id)
                ->orderBy('code')
                ->get();
        } elseif ($isManagerTier && $employee?->department) {
            $departments = collect([$employee->department]);
        }

        $query = $this->buildScopedAttendanceQuery($request, $user, $employee, $company, true);

        $filterDateFrom = (string) $request->input('date_from', $request->input('start_date', $nowWib->copy()->subDays(30)->toDateString()));
        $filterDateTo = (string) $request->input('date_to', $request->input('end_date', $todayDate));
        $filterStatus = (string) $request->input('status', 'all');
        $filterSearch = trim((string) $request->input('search', ''));

        $attendances = $query
            ->orderByDesc('clock_in_at')
            ->paginate(25)
            ->withQueryString();

        return view('attendance.index', [
            'currentCompany' => $company,
            'employee' => $employee,
            'todaySchedule' => $todaySchedule,
            'todayHoliday' => $todayHoliday,
            'attendances' => $attendances,
            'recentAttendances' => $attendances,
            'departments' => $departments,
            'canFilterDepartment' => $canFilterDepartment,
            'canSearchStaff' => $canSearchStaff,
            'showEmployeeColumn' => $showEmployeeColumn,
            'canManageAttendance' => $user->isAdminOrAbove(),
            'isManagerTier' => $isManagerTier,
            'filterDateFrom' => $filterDateFrom,
            'filterDateTo' => $filterDateTo,
            'filterDepartmentId' => $canFilterDepartment ? $request->input('department_id', '') : ($employee?->department_id ?? ''),
            'filterStatus' => $filterStatus,
            'filterSearch' => $filterSearch,
        ]);
    }

    /**
     * Export filtered attendance records as CSV (streamed, formula-safe, UTF-8 BOM) or A4 Landscape PDF,
     * optionally merging weekly Day Off and approved Leave rows in chronological daily order.
     */
    public function export(Request $request): StreamedResponse|Response
    {
        $user = $request->user();
        abort_unless($user !== null, 403);

        $validated = $request->validate([
            'format' => ['nullable', 'string', 'in:csv,pdf'],
            'include_day_off' => ['nullable', 'boolean'],
            'include_leave' => ['nullable', 'boolean'],
            'date_from' => ['nullable', 'date_format:Y-m-d'],
            'date_to' => ['nullable', 'date_format:Y-m-d'],
            'start_date' => ['nullable', 'date_format:Y-m-d'],
            'end_date' => ['nullable', 'date_format:Y-m-d'],
            'department_id' => ['nullable', 'integer'],
            'status' => ['nullable', 'string', 'in:all,on_time,late,early_leave,pending_verification,rejected'],
            'search' => ['nullable', 'string', 'max:120'],
        ]);

        $format = (string) ($validated['format'] ?? 'csv');
        $includeDayOff = $request->boolean('include_day_off');
        $includeLeave = $request->boolean('include_leave');

        $exportService = $this->exportService ?? app(AttendanceExportService::class);
        $dataset = $exportService->buildExportDataset($user, $validated, $includeDayOff, $includeLeave);

        $dateSuffix = ($dataset['date_from'] !== null && $dataset['date_to'] !== null)
            ? str_replace('-', '', $dataset['date_from']).'-'.str_replace('-', '', $dataset['date_to'])
            : $dataset['printed_at']->format('Ymd-His');
        $filename = "attendance-report-{$dateSuffix}.{$format}";

        if ($format === 'pdf') {
            $rowCount = count($dataset['rows']);
            if ($rowCount > AttendanceExportService::MAX_PDF_ROWS) {
                throw ValidationException::withMessages([
                    'format' => [__('attendance.err_export_pdf_row_limit', [
                        'count' => $rowCount,
                        'max' => AttendanceExportService::MAX_PDF_ROWS,
                    ])],
                ]);
            }

            $pdf = Pdf::loadView('attendance.export-pdf', [
                'company' => $dataset['company'],
                'timezone' => $dataset['timezone'],
                'dateFrom' => $dataset['date_from'],
                'dateTo' => $dataset['date_to'],
                'departmentLabel' => $dataset['department_label'],
                'statusLabel' => $dataset['status_label'],
                'search' => $dataset['search'],
                'includeDayOff' => $dataset['include_day_off'],
                'includeLeave' => $dataset['include_leave'],
                'headers' => $dataset['headers'],
                'rows' => $dataset['rows'],
                'printedAt' => $dataset['printed_at'],
            ])->setPaper('a4', 'landscape')
                ->setOption(AttendanceExportService::PDF_OPTIONS);

            return response($pdf->output(), 200, [
                'Content-Type' => 'application/pdf',
                'Content-Disposition' => 'attachment; filename="'.$filename.'"',
                'Cache-Control' => 'no-store, no-cache',
            ]);
        }

        return response()->streamDownload(function () use ($dataset): void {
            $handle = fopen('php://output', 'w');
            if ($handle === false) {
                return;
            }

            // Emit UTF-8 BOM so Excel and external payroll tools render Indonesian characters and em-dash properly.
            fwrite($handle, "\xEF\xBB\xBF");

            fputcsv($handle, $dataset['headers']);

            foreach ($dataset['rows'] as $row) {
                fputcsv($handle, [
                    AttendanceExportService::sanitizeCsvCell($row['payroll_code']),
                    AttendanceExportService::sanitizeCsvCell($row['employee_name']),
                    AttendanceExportService::sanitizeCsvCell($row['department_name']),
                    $row['date'],
                    AttendanceExportService::sanitizeCsvCell($row['shift_code']),
                    $row['clock_in'],
                    $row['clock_out'],
                    $row['late_minutes'],
                    $row['early_leave_minutes'],
                    AttendanceExportService::sanitizeCsvCell($row['status_label']),
                    AttendanceExportService::sanitizeCsvCell($row['notes']),
                ]);
            }

            fclose($handle);
        }, $filename, [
            'Content-Type' => 'text/csv; charset=UTF-8',
            'Cache-Control' => 'no-store, no-cache',
        ]);
    }

    /**
     * Resolve the active company context for attendance viewing and exports.
     */
    private function resolveAttendanceCompany(User $user, ?Employee $employee): ?Company
    {
        return $employee?->company
            ?? $user->company
            ?? ($user->isSuperAdmin() && session('active_company_id')
                ? Company::find(session('active_company_id'))
                : Company::first());
    }

    /**
     * Build the RBAC-scoped and filter-aware attendance query shared by UI index and CSV export.
     */
    private function buildScopedAttendanceQuery(
        Request $request,
        User $user,
        ?Employee $employee,
        ?Company $company,
        bool $includeVerifier = true
    ): Builder {
        $isAdminTier = $user->isSuperAdmin() || $user->isSuperUser() || $user->isAdmin();
        $isManagerTier = $user->isSupervisorOrManager();
        $hasViewAllAttendances = $employee !== null && $employee->hasTag('VIEW_ALL_ATTENDANCES');
        $canViewAllDepartments = $isAdminTier || $hasViewAllAttendances;
        $canSearchStaff = $canViewAllDepartments || $isManagerTier;

        $relations = [
            'employee' => fn ($q) => $q->withoutGlobalScopes()->with([
                'user',
                'department' => fn ($dq) => $dq->withoutGlobalScopes(),
            ]),
            'workSchedule' => fn ($wq) => $wq->withoutGlobalScopes()->with([
                'shift' => fn ($sq) => $sq->withoutGlobalScopes()->withTrashed(),
            ]),
        ];

        if ($includeVerifier) {
            $relations[] = 'verifier';
        }

        $query = Attendance::withoutGlobalScopes()->with($relations);

        // Hierarchical RBAC Scoping (VIEW_ALL_ATTENDANCES grants read/export across departments within the same company)
        if ($canViewAllDepartments) {
            $scopedCompanyId = $company?->id ?? $employee?->company_id;
            if ($scopedCompanyId !== null) {
                $query->where('company_id', $scopedCompanyId);
            }

            if ($request->filled('department_id')) {
                $deptId = (int) $request->input('department_id');
                $query->whereHas('employee', fn ($eq) => $eq->withoutGlobalScopes()->where('department_id', $deptId));
            }
        } elseif ($isManagerTier && $employee !== null) {
            $query->where('company_id', $employee->company_id)
                ->whereHas('employee', function ($eq) use ($employee): void {
                    $eq->withoutGlobalScopes()
                        ->where(function ($sub) use ($employee): void {
                            $sub->where('manager_id', $employee->id)
                                ->orWhere('id', $employee->id);
                            if ($employee->department_id !== null) {
                                $sub->orWhere('department_id', $employee->department_id);
                            }
                        });
                });
        } elseif ($employee !== null) {
            // Regular User: strictly isolated to self
            $query->where('company_id', $employee->company_id)
                ->where('employee_id', $employee->id);
        } else {
            $query->whereRaw('1 = 0');
        }

        // Date Range Filter (supports UI date_from/date_to and start_date/end_date aliases)
        $dateFrom = trim((string) $request->input('date_from', $request->input('start_date', '')));
        $dateTo = trim((string) $request->input('date_to', $request->input('end_date', '')));

        if ($dateFrom !== '') {
            $query->whereDate('clock_in_at', '>=', $dateFrom);
        }

        if ($dateTo !== '') {
            $query->whereDate('clock_in_at', '<=', $dateTo);
        }

        // Status Filter
        $validStatuses = ['on_time', 'late', 'early_leave', 'pending_verification', 'rejected'];
        $filterStatus = (string) $request->input('status', 'all');
        if ($filterStatus !== 'all' && in_array($filterStatus, $validStatuses, true)) {
            $query->where('status', $filterStatus);
        }

        // Staff Name / Position Search (Manager & Admin Tier only, strict ZERO NIK)
        $filterSearch = trim((string) $request->input('search', ''));
        if ($canSearchStaff && $filterSearch !== '') {
            $likeOperator = DB::connection()->getDriverName() === 'pgsql' ? 'ilike' : 'like';
            $pattern = "%{$filterSearch}%";

            $query->whereHas('employee', function ($eq) use ($likeOperator, $pattern): void {
                $eq->withoutGlobalScopes()->where(function ($sub) use ($likeOperator, $pattern): void {
                    $sub->where('position', $likeOperator, $pattern)
                        ->orWhereHas('user', function ($uq) use ($likeOperator, $pattern): void {
                            $uq->where('name', $likeOperator, $pattern)
                                ->orWhere('username', $likeOperator, $pattern);
                        });
                });
            });
        }

        return $query;
    }

    /**
     * Record a GPS geofence-validated Clock-In for the authenticated employee.
     */
    public function clockIn(Request $request): JsonResponse
    {
        $user = $request->user();
        $employee = $user?->employee;

        if ($this->isAttemptingCrossEmployeeAction($request, $user?->id, $employee?->id, $employee?->uuid)) {
            return response()->json([
                'success' => false,
                'message' => __('attendance.err_unauthorized_self_only'),
            ], 403);
        }

        if ($employee === null) {
            return response()->json([
                'success' => false,
                'message' => __('attendance.err_no_employee_profile'),
            ], 403);
        }

        $validated = $request->validate([
            'latitude' => ['required', 'numeric', 'between:-90,90'],
            'longitude' => ['required', 'numeric', 'between:-180,180'],
            'gps_accuracy' => ['nullable', 'numeric', 'min:0', 'max:50000'],
            'photo' => ['required', 'file', 'image', 'mimes:jpeg,jpg,png,webp', 'max:25600'],
            'notes' => ['nullable', 'string', 'max:500'],
        ]);

        $company = $employee->company ?? $user->company;
        $gpsAccuracy = array_key_exists('gps_accuracy', $validated) && $validated['gps_accuracy'] !== null
            ? (float) $validated['gps_accuracy']
            : null;

        $geofence = $this->geofenceService->validateGeofence(
            $company,
            (float) $validated['latitude'],
            (float) $validated['longitude'],
            $gpsAccuracy
        );

        if (! $geofence['is_inside']) {
            return response()->json([
                'success' => false,
                'message' => $this->geofenceService->formatClockInOutsideErrorMessage(
                    $geofence['distance_meters'],
                    $geofence['radius_limit'],
                    $geofence['gps_accuracy_meters']
                ),
                'distance' => $geofence['distance_meters'],
                'effective_distance' => $geofence['effective_distance_meters'],
                'accuracy_buffer' => $geofence['accuracy_buffer_meters'],
                'gps_accuracy' => $geofence['gps_accuracy_meters'],
                'radius_limit' => $geofence['radius_limit'],
                'is_outside' => true,
            ], 422);
        }

        $nowWib = Carbon::now('Asia/Jakarta');
        $this->geofenceService->resolveHangingAttendances((int) $employee->id, $nowWib, $company?->timezone);

        $openAttendance = $this->geofenceService->resolveActiveOpenAttendance($employee, $nowWib, $company?->timezone);

        if ($openAttendance !== null) {
            return response()->json([
                'success' => false,
                'message' => __('attendance.err_already_clocked_in'),
            ], 422);
        }

        if ($this->geofenceService->isEmployeeOnApprovedLeave($employee, $nowWib)) {
            return response()->json([
                'success' => false,
                'message' => __('attendance.err_on_approved_leave'),
            ], 422);
        }

        $autoAssignEnabled = (bool) ($company->auto_assign_shift_on_clock_in ?? true);
        $preResolvedSchedule = $this->geofenceService->resolveTodaySchedule($employee, $nowWib, false);
        if (! $autoAssignEnabled && ($preResolvedSchedule === null || $preResolvedSchedule->isOff())) {
            return response()->json([
                'success' => false,
                'message' => __('attendance.unscheduled_clock_in_disabled'),
            ], 422);
        }

        if (
            $preResolvedSchedule !== null
            && ! $preResolvedSchedule->isOff()
            && $this->geofenceService->hasExistingAttendanceForSchedule($employee, $preResolvedSchedule)
        ) {
            return response()->json([
                'success' => false,
                'message' => __('attendance.err_already_completed_schedule'),
            ], 422);
        }

        try {
            $clockInPhotoPath = $this->photoService->processAndStore(
                $request->file('photo'),
                $company,
                (string) $employee->uuid
            );
        } catch (ValidationException $ve) {
            throw $ve;
        } catch (Throwable $e) {
            Log::error('Clock-in photo processing failed: ' . $e->getMessage(), ['exception' => $e]);
            return response()->json([
                'success' => false,
                'message' => __('attendance.err_photo_processing_failed'),
            ], 500);
        }

        $schedule = ($preResolvedSchedule !== null && ! $preResolvedSchedule->isOff())
            ? $preResolvedSchedule
            : $this->geofenceService->resolveTodaySchedule($employee, $nowWib, $autoAssignEnabled);
        $evaluation = $this->geofenceService->evaluateClockIn($schedule, $nowWib);
        $isProvisionalDp = PublicHoliday::isHoliday($nowWib, (int) $company->id);

        $attendance = Attendance::create([
            'company_id' => $company->id,
            'employee_id' => $employee->id,
            'work_schedule_id' => ($schedule !== null && ! $schedule->isOff()) ? $schedule->id : null,
            'clock_in_at' => $nowWib,
            'clock_in_latitude' => $validated['latitude'],
            'clock_in_longitude' => $validated['longitude'],
            'clock_in_distance_meters' => $geofence['distance_meters'],
            'clock_in_photo_path' => $clockInPhotoPath,
            'proof_photo_path' => $clockInPhotoPath,
            'status' => $evaluation['status'],
            'late_minutes' => $evaluation['late_minutes'],
            'early_leave_minutes' => 0,
            'is_outside_geofence' => false,
            'is_provisional_dp' => $isProvisionalDp,
            'device_info' => substr((string) $request->userAgent(), 0, 255) ?: null,
            'ip_address' => $request->ip(),
            'notes' => $validated['notes'] ?? null,
        ]);

        $triggeredBroadcasts = $this->deliverTriggeredBroadcasts(
            $request,
            $user,
            BroadcastMessage::TRIGGER_AFTER_CLOCK_IN
        );

        return response()->json([
            'success' => true,
            'message' => __('attendance.msg_clock_in_success'),
            'distance' => $geofence['distance_meters'],
            'effective_distance' => $geofence['effective_distance_meters'],
            'accuracy_buffer' => $geofence['accuracy_buffer_meters'],
            'gps_accuracy' => $geofence['gps_accuracy_meters'],
            'is_outside' => false,
            'triggered_broadcasts' => $triggeredBroadcasts,
            'data' => [
                'id' => $attendance->id,
                'uuid' => $attendance->uuid,
                'work_schedule_id' => $attendance->work_schedule_id,
                'status' => $attendance->status,
                'is_provisional_dp' => $attendance->is_provisional_dp,
                'late_minutes' => $attendance->late_minutes,
                'early_leave_minutes' => $attendance->early_leave_minutes,
                'clock_in_photo_path' => $attendance->clock_in_photo_path,
                'clock_in_at' => $attendance->clock_in_at?->timezone('Asia/Jakarta')->toIso8601String(),
                'clock_in_time' => $attendance->clock_in_at?->timezone('Asia/Jakarta')->format('H:i:s'),
                'clock_in_distance_meters' => $attendance->clock_in_distance_meters,
            ],
        ]);
    }

    /**
     * Record an Outside Duty Clock-In with direct selfie capture and server-side photo compression.
     */
    public function clockInOutside(Request $request): JsonResponse
    {
        $user = $request->user();
        $employee = $user?->employee;

        if ($this->isAttemptingCrossEmployeeAction($request, $user?->id, $employee?->id, $employee?->uuid)) {
            return response()->json([
                'success' => false,
                'message' => __('attendance.err_unauthorized_self_only'),
            ], 403);
        }

        if ($employee === null) {
            return response()->json([
                'success' => false,
                'message' => __('attendance.err_no_employee_profile'),
            ], 403);
        }

        $validated = $request->validate([
            'latitude' => ['required', 'numeric', 'between:-90,90'],
            'longitude' => ['required', 'numeric', 'between:-180,180'],
            'gps_accuracy' => ['nullable', 'numeric', 'min:0', 'max:50000'],
            'outside_category' => ['required', 'string', Rule::in(Attendance::OUTSIDE_CATEGORIES)],
            'outside_location_name' => ['required', 'string', 'max:150'],
            'notes' => ['required', 'string', 'min:5', 'max:500'],
            'photo' => ['required', 'file', 'image', 'mimes:jpeg,jpg,png,webp', 'max:25600'],
        ]);

        $company = $employee->company ?? $user->company;
        $nowWib = Carbon::now('Asia/Jakarta');
        $this->geofenceService->resolveHangingAttendances((int) $employee->id, $nowWib, $company?->timezone);

        $openAttendance = $this->geofenceService->resolveActiveOpenAttendance($employee, $nowWib, $company?->timezone);

        if ($openAttendance !== null) {
            return response()->json([
                'success' => false,
                'message' => __('attendance.err_already_clocked_in'),
            ], 422);
        }

        if ($this->geofenceService->isEmployeeOnApprovedLeave($employee, $nowWib)) {
            return response()->json([
                'success' => false,
                'message' => __('attendance.err_on_approved_leave'),
            ], 422);
        }

        $autoAssignEnabled = (bool) ($company->auto_assign_shift_on_clock_in ?? true);
        $preResolvedSchedule = $this->geofenceService->resolveTodaySchedule($employee, $nowWib, false);
        if (! $autoAssignEnabled && ($preResolvedSchedule === null || $preResolvedSchedule->isOff())) {
            return response()->json([
                'success' => false,
                'message' => __('attendance.unscheduled_clock_in_disabled'),
            ], 422);
        }

        if (
            $preResolvedSchedule !== null
            && ! $preResolvedSchedule->isOff()
            && $this->geofenceService->hasExistingAttendanceForSchedule($employee, $preResolvedSchedule)
        ) {
            return response()->json([
                'success' => false,
                'message' => __('attendance.err_already_completed_schedule'),
            ], 422);
        }

        $gpsAccuracy = array_key_exists('gps_accuracy', $validated) && $validated['gps_accuracy'] !== null
            ? (float) $validated['gps_accuracy']
            : null;

        $geofence = $this->geofenceService->validateGeofence(
            $company,
            (float) $validated['latitude'],
            (float) $validated['longitude'],
            $gpsAccuracy
        );

        try {
            $proofPhotoPath = $this->photoService->processAndStore(
                $request->file('photo'),
                (int) $company->id,
                (string) $employee->uuid
            );
        } catch (ValidationException $ve) {
            throw $ve;
        } catch (Throwable $e) {
            Log::error('Outside clock-in photo processing failed: ' . $e->getMessage(), ['exception' => $e]);
            return response()->json([
                'success' => false,
                'message' => __('attendance.err_photo_processing_failed'),
            ], 500);
        }

        $schedule = ($preResolvedSchedule !== null && ! $preResolvedSchedule->isOff())
            ? $preResolvedSchedule
            : $this->geofenceService->resolveTodaySchedule($employee, $nowWib, $autoAssignEnabled);
        $evaluation = $this->geofenceService->evaluateClockIn($schedule, $nowWib);
        $isProvisionalDp = PublicHoliday::isHoliday($nowWib, (int) $company->id);

        $attendance = Attendance::create([
            'company_id' => $company->id,
            'employee_id' => $employee->id,
            'work_schedule_id' => ($schedule !== null && ! $schedule->isOff()) ? $schedule->id : null,
            'clock_in_at' => $nowWib,
            'clock_in_latitude' => $validated['latitude'],
            'clock_in_longitude' => $validated['longitude'],
            'clock_in_distance_meters' => $geofence['distance_meters'],
            'status' => 'pending_verification',
            'late_minutes' => $evaluation['late_minutes'],
            'early_leave_minutes' => 0,
            'is_outside_geofence' => true,
            'is_provisional_dp' => $isProvisionalDp,
            'proof_photo_path' => $proofPhotoPath,
            'clock_in_photo_path' => $proofPhotoPath,
            'outside_category' => $validated['outside_category'],
            'outside_location_name' => $validated['outside_location_name'],
            'device_info' => substr((string) $request->userAgent(), 0, 255) ?: null,
            'ip_address' => $request->ip(),
            'notes' => $validated['notes'],
        ]);

        try {
            $push = $this->webPushService ?? app(WebPushService::class);
            $recipientIds = $push->resolveDepartmentManagersOrCompanyAdmins(
                (int) $company->id,
                $employee->department_id,
                $user->id,
                $employee->manager_id
            )->pluck('id')->all();

            if ($recipientIds !== []) {
                SendWebPushNotificationJob::dispatch(
                    $recipientIds,
                    'attendance_outside_pending',
                    __('pwa.notif_outside_pending_title'),
                    __('pwa.notif_outside_pending_body', [
                        'name' => $user->name,
                        'location' => $validated['outside_location_name'],
                    ]),
                    route('attendance.verifications.index', [], false),
                    [
                        'attendance_id' => $attendance->id,
                        'attendance_uuid' => $attendance->uuid,
                        'employee_id' => $employee->id,
                    ],
                    WebPushNotificationRegistry::MODULE_TEAM_APPROVALS
                );
            }
        } catch (Throwable $e) {
            Log::warning('Failed to dispatch outside attendance notification: '.$e->getMessage());
        }

        $triggeredBroadcasts = $this->deliverTriggeredBroadcasts(
            $request,
            $user,
            BroadcastMessage::TRIGGER_AFTER_CLOCK_IN
        );

        return response()->json([
            'success' => true,
            'message' => __('attendance.outside_submit_success'),
            'status' => 'pending_verification',
            'distance' => $geofence['distance_meters'],
            'is_outside' => true,
            'triggered_broadcasts' => $triggeredBroadcasts,
            'data' => [
                'id' => $attendance->id,
                'uuid' => $attendance->uuid,
                'status' => $attendance->status,
                'is_outside_geofence' => $attendance->is_outside_geofence,
                'is_provisional_dp' => $attendance->is_provisional_dp,
                'outside_category' => $attendance->outside_category,
                'outside_location_name' => $attendance->outside_location_name,
                'proof_photo_path' => $attendance->proof_photo_path,
                'clock_in_photo_path' => $attendance->clock_in_photo_path,
                'late_minutes' => $attendance->late_minutes,
                'clock_in_at' => $attendance->clock_in_at?->timezone('Asia/Jakarta')->toIso8601String(),
                'clock_in_distance_meters' => $attendance->clock_in_distance_meters,
            ],
        ], 201);
    }

    /**
     * Record a GPS geofence-validated Clock-Out for the authenticated employee.
     */
    public function clockOut(Request $request): JsonResponse
    {
        $user = $request->user();
        $employee = $user?->employee;

        if ($this->isAttemptingCrossEmployeeAction($request, $user?->id, $employee?->id, $employee?->uuid)) {
            return response()->json([
                'success' => false,
                'message' => __('attendance.err_unauthorized_self_only'),
            ], 403);
        }

        if ($employee === null) {
            return response()->json([
                'success' => false,
                'message' => __('attendance.err_no_employee_profile'),
            ], 403);
        }

        $validated = $request->validate([
            'latitude' => ['required', 'numeric', 'between:-90,90'],
            'longitude' => ['required', 'numeric', 'between:-180,180'],
            'gps_accuracy' => ['nullable', 'numeric', 'min:0', 'max:50000'],
            'photo' => ['required', 'file', 'image', 'mimes:jpeg,jpg,png,webp', 'max:25600'],
            'notes' => ['nullable', 'string', 'max:500'],
        ]);

        $company = $employee->company ?? $user->company;
        $this->geofenceService->resolveHangingAttendances((int) $employee->id, Carbon::now('Asia/Jakarta'), $company?->timezone);

        $attendance = $this->geofenceService->resolveActiveOpenAttendance($employee, Carbon::now('Asia/Jakarta'), $company?->timezone);

        if ($attendance === null) {
            return response()->json([
                'success' => false,
                'message' => __('attendance.err_no_active_clock_in'),
            ], 422);
        }

        $gpsAccuracy = array_key_exists('gps_accuracy', $validated) && $validated['gps_accuracy'] !== null
            ? (float) $validated['gps_accuracy']
            : null;

        $geofence = $this->geofenceService->validateGeofence(
            $company,
            (float) $validated['latitude'],
            (float) $validated['longitude'],
            $gpsAccuracy
        );

        if (! $geofence['is_inside']) {
            return response()->json([
                'success' => false,
                'message' => $this->geofenceService->formatClockOutOutsideErrorMessage(
                    $geofence['distance_meters'],
                    $geofence['radius_limit'],
                    $geofence['gps_accuracy_meters']
                ),
                'distance' => $geofence['distance_meters'],
                'effective_distance' => $geofence['effective_distance_meters'],
                'accuracy_buffer' => $geofence['accuracy_buffer_meters'],
                'gps_accuracy' => $geofence['gps_accuracy_meters'],
                'radius_limit' => $geofence['radius_limit'],
                'is_outside' => true,
            ], 422);
        }

        try {
            $clockOutPhotoPath = $this->photoService->processAndStore(
                $request->file('photo'),
                $company,
                (string) $employee->uuid
            );
        } catch (ValidationException $ve) {
            throw $ve;
        } catch (Throwable $e) {
            Log::error('Clock-out photo processing failed: ' . $e->getMessage(), ['exception' => $e]);
            return response()->json([
                'success' => false,
                'message' => __('attendance.err_photo_processing_failed'),
            ], 500);
        }

        $nowWib = Carbon::now('Asia/Jakarta');
        $clockOutEval = $this->geofenceService->evaluateClockOut($attendance->workSchedule, $nowWib);

        $noteSegments = [];
        $existingNotes = trim((string) $attendance->notes);
        if ($existingNotes !== '') {
            $noteSegments[] = $existingNotes;
        }

        $incomingNotes = trim((string) ($validated['notes'] ?? ''));
        if ($incomingNotes !== '') {
            $noteSegments[] = $incomingNotes;
        }

        // Protect any pending Outside-Duty Clock-In status when clocking out inside radius.
        $hadPendingOutsideClockIn = $attendance->status === 'pending_verification'
            || (filled($attendance->outside_category) && $attendance->verified_at === null);
        $statusToSave = $hadPendingOutsideClockIn ? 'pending_verification' : $attendance->status;
        $isOutsideFlag = (bool) $attendance->is_outside_geofence || filled($attendance->outside_category);
        $responseMessage = __('attendance.msg_clock_out_success');

        $mergedNotes = ! empty($noteSegments) ? implode("\n", $noteSegments) : null;

        $attendance->update([
            'clock_out_at' => $nowWib,
            'clock_out_latitude' => $validated['latitude'],
            'clock_out_longitude' => $validated['longitude'],
            'clock_out_distance_meters' => $geofence['distance_meters'],
            'clock_out_photo_path' => $clockOutPhotoPath,
            'early_leave_minutes' => $clockOutEval['early_leave_minutes'],
            'status' => $statusToSave,
            'is_outside_geofence' => $isOutsideFlag,
            'notes' => $mergedNotes,
        ]);

        $attendance->refresh();
        $this->dpCommitService->attemptCommitFromAttendance($attendance, $user);
        $attendance->refresh();

        $triggeredBroadcasts = $this->deliverTriggeredBroadcasts(
            $request,
            $user,
            BroadcastMessage::TRIGGER_AFTER_CLOCK_OUT
        );

        return response()->json([
            'success' => true,
            'message' => $responseMessage,
            'distance' => $geofence['distance_meters'],
            'effective_distance' => $geofence['effective_distance_meters'],
            'accuracy_buffer' => $geofence['accuracy_buffer_meters'],
            'gps_accuracy' => $geofence['gps_accuracy_meters'],
            'is_outside' => false,
            'triggered_broadcasts' => $triggeredBroadcasts,
            'data' => [
                'id' => $attendance->id,
                'uuid' => $attendance->uuid,
                'work_schedule_id' => $attendance->work_schedule_id,
                'status' => $attendance->status,
                'is_outside_geofence' => (bool) $attendance->is_outside_geofence,
                'is_provisional_dp' => $attendance->is_provisional_dp,
                'dp_committed_at' => $attendance->dp_committed_at?->timezone('Asia/Jakarta')->toIso8601String(),
                'dp_ledger_entry_id' => $attendance->dp_ledger_entry_id,
                'late_minutes' => $attendance->late_minutes,
                'early_leave_minutes' => $attendance->early_leave_minutes,
                'clock_in_photo_path' => $attendance->clock_in_photo_path,
                'clock_out_photo_path' => $attendance->clock_out_photo_path,
                'clock_in_at' => $attendance->clock_in_at?->timezone('Asia/Jakarta')->toIso8601String(),
                'clock_out_at' => $attendance->clock_out_at?->timezone('Asia/Jakarta')->toIso8601String(),
                'clock_out_time' => $attendance->clock_out_at?->timezone('Asia/Jakarta')->format('H:i:s'),
                'clock_out_distance_meters' => $attendance->clock_out_distance_meters,
                'work_duration_hours' => $attendance->getWorkDurationInHours(),
                'notes' => $attendance->notes,
            ],
        ]);
    }

    /**
     * Record an Outside Area Clock-Out with mandatory reason and selfie proof,
     * flagged as pending_verification while holding Auto DP commit until HR approval.
     */
    public function clockOutOutside(Request $request): JsonResponse
    {
        $user = $request->user();
        $employee = $user?->employee;

        if ($this->isAttemptingCrossEmployeeAction($request, $user?->id, $employee?->id, $employee?->uuid)) {
            return response()->json([
                'success' => false,
                'message' => __('attendance.err_unauthorized_self_only'),
            ], 403);
        }

        if ($employee === null) {
            return response()->json([
                'success' => false,
                'message' => __('attendance.err_no_employee_profile'),
            ], 403);
        }

        $rawReason = $request->input('outside_reason', $request->input('notes'));
        if (is_string($rawReason)) {
            $request->merge(['outside_reason' => trim($rawReason)]);
        }

        $validated = $request->validate([
            'latitude' => ['required', 'numeric', 'between:-90,90'],
            'longitude' => ['required', 'numeric', 'between:-180,180'],
            'gps_accuracy' => ['nullable', 'numeric', 'min:0', 'max:50000'],
            'outside_reason' => ['required', 'string', 'min:5', 'max:500'],
            'photo' => ['required', 'file', 'image', 'mimes:jpeg,jpg,png,webp', 'max:25600'],
        ]);

        $company = $employee->company ?? $user->company;
        $nowWib = Carbon::now('Asia/Jakarta');
        $this->geofenceService->resolveHangingAttendances((int) $employee->id, $nowWib, $company?->timezone);

        $attendance = $this->geofenceService->resolveActiveOpenAttendance($employee, $nowWib, $company?->timezone);

        if ($attendance === null) {
            return response()->json([
                'success' => false,
                'message' => __('attendance.err_no_active_clock_in'),
            ], 422);
        }

        $gpsAccuracy = array_key_exists('gps_accuracy', $validated) && $validated['gps_accuracy'] !== null
            ? (float) $validated['gps_accuracy']
            : null;

        $geofence = $this->geofenceService->validateGeofence(
            $company,
            (float) $validated['latitude'],
            (float) $validated['longitude'],
            $gpsAccuracy
        );

        try {
            $clockOutPhotoPath = $this->photoService->processAndStore(
                $request->file('photo'),
                $company,
                (string) $employee->uuid
            );
        } catch (ValidationException $ve) {
            throw $ve;
        } catch (Throwable $e) {
            Log::error('Outside clock-out photo processing failed: ' . $e->getMessage(), ['exception' => $e]);
            return response()->json([
                'success' => false,
                'message' => __('attendance.err_photo_processing_failed'),
            ], 500);
        }

        $clockOutEval = $this->geofenceService->evaluateClockOut($attendance->workSchedule, $nowWib);

        $noteSegments = [];
        $existingNotes = trim((string) $attendance->notes);
        if ($existingNotes !== '') {
            $noteSegments[] = $existingNotes;
        }

        $outsideReason = trim((string) $validated['outside_reason']);
        $noteSegments[] = __('attendance.outside_clock_out_note_prefix', ['reason' => $outsideReason]);
        $noteSegments[] = $this->geofenceService->formatClockOutOutsideSystemNote(
            $geofence['distance_meters'],
            $geofence['gps_accuracy_meters']
        );

        $mergedNotes = implode("\n", $noteSegments);

        DB::transaction(function () use ($attendance, $nowWib, $validated, $geofence, $clockOutPhotoPath, $clockOutEval, $mergedNotes): void {
            $attendance->update([
                'clock_out_at' => $nowWib,
                'clock_out_latitude' => $validated['latitude'],
                'clock_out_longitude' => $validated['longitude'],
                'clock_out_distance_meters' => $geofence['distance_meters'],
                'clock_out_photo_path' => $clockOutPhotoPath,
                'early_leave_minutes' => $clockOutEval['early_leave_minutes'],
                'status' => 'pending_verification',
                'is_outside_geofence' => true,
                'notes' => $mergedNotes,
            ]);
        });

        $attendance->refresh();

        $triggeredBroadcasts = $this->deliverTriggeredBroadcasts(
            $request,
            $user,
            BroadcastMessage::TRIGGER_AFTER_CLOCK_OUT
        );

        return response()->json([
            'success' => true,
            'message' => $this->geofenceService->formatClockOutOutsidePendingMessage(
                $geofence['distance_meters'],
                $geofence['gps_accuracy_meters']
            ),
            'distance' => $geofence['distance_meters'],
            'effective_distance' => $geofence['effective_distance_meters'],
            'accuracy_buffer' => $geofence['accuracy_buffer_meters'],
            'gps_accuracy' => $geofence['gps_accuracy_meters'],
            'is_outside' => true,
            'triggered_broadcasts' => $triggeredBroadcasts,
            'data' => [
                'id' => $attendance->id,
                'uuid' => $attendance->uuid,
                'work_schedule_id' => $attendance->work_schedule_id,
                'status' => $attendance->status,
                'is_outside_geofence' => (bool) $attendance->is_outside_geofence,
                'is_provisional_dp' => $attendance->is_provisional_dp,
                'dp_committed_at' => $attendance->dp_committed_at?->timezone('Asia/Jakarta')->toIso8601String(),
                'dp_ledger_entry_id' => $attendance->dp_ledger_entry_id,
                'late_minutes' => $attendance->late_minutes,
                'early_leave_minutes' => $attendance->early_leave_minutes,
                'clock_in_photo_path' => $attendance->clock_in_photo_path,
                'clock_out_photo_path' => $attendance->clock_out_photo_path,
                'clock_in_at' => $attendance->clock_in_at?->timezone('Asia/Jakarta')->toIso8601String(),
                'clock_out_at' => $attendance->clock_out_at?->timezone('Asia/Jakarta')->toIso8601String(),
                'clock_out_time' => $attendance->clock_out_at?->timezone('Asia/Jakarta')->format('H:i:s'),
                'clock_out_distance_meters' => $attendance->clock_out_distance_meters,
                'work_duration_hours' => $attendance->getWorkDurationInHours(),
                'notes' => $attendance->notes,
            ],
        ]);
    }

    /**
     * Administrative correction of an attendance record (admin, super_user, super_admin).
     */
    public function update(Request $request, Attendance $attendance): JsonResponse|RedirectResponse
    {
        Gate::authorize('update', $attendance);

        foreach (['clock_in_at', 'clock_out_at'] as $field) {
            $val = $request->input($field);
            if (! is_string($val)) {
                continue;
            }

            $normalized = trim($val);
            if ($normalized === '') {
                $request->merge([$field => $field === 'clock_out_at' ? null : '']);

                continue;
            }

            $normalized = str_replace('T', ' ', $normalized);
            $normalized = preg_replace('/\.\d+$/', '', $normalized) ?? $normalized;
            if (preg_match('/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}$/', $normalized) === 1) {
                $normalized .= ':00';
            }

            $request->merge([$field => $normalized]);
        }

        $validated = $request->validate([
            'clock_in_at' => ['required', 'date_format:Y-m-d H:i:s'],
            'clock_out_at' => ['nullable', 'date_format:Y-m-d H:i:s', 'after:clock_in_at'],
            'status' => ['required', Rule::in(['on_time', 'late', 'early_leave', 'pending_verification', 'rejected'])],
            'notes' => ['nullable', 'string', 'max:500'],
        ]);

        $clockIn = Carbon::createFromFormat('Y-m-d H:i:s', $validated['clock_in_at'], 'Asia/Jakarta');
        $clockOut = ! empty($validated['clock_out_at'])
            ? Carbon::createFromFormat('Y-m-d H:i:s', $validated['clock_out_at'], 'Asia/Jakarta')
            : null;

        $attendance->loadMissing('workSchedule.shift');
        $schedule = $attendance->workSchedule;

        $lateMinutes = 0;
        $earlyLeaveMinutes = 0;
        if ($schedule !== null && ! $schedule->isOff()) {
            $lateMinutes = $this->geofenceService->evaluateClockIn($schedule, $clockIn)['late_minutes'];
            if ($clockOut !== null) {
                $earlyLeaveMinutes = $this->geofenceService->evaluateClockOut($schedule, $clockOut)['early_leave_minutes'];
            }
        }

        if ($validated['status'] !== 'late') {
            $lateMinutes = $validated['status'] === 'on_time' ? 0 : $lateMinutes;
        } else {
            $lateMinutes = max(1, $lateMinutes);
        }

        $admin = $request->user();
        $auditLine = sprintf(
            'Dikoreksi oleh Admin %s pada %s',
            $admin->name,
            Carbon::now('Asia/Jakarta')->format('Y-m-d H:i:s').' WIB'
        );
        $baseNotes = trim((string) ($validated['notes'] ?? ''));
        $correction = $baseNotes !== '' ? $baseNotes.' | '.$auditLine : $auditLine;
        $existingNotes = trim((string) $attendance->notes);
        $notes = $existingNotes !== '' ? $existingNotes."\n".$correction : $correction;

        $payload = [
            'clock_in_at' => $clockIn,
            'clock_out_at' => $clockOut,
            'status' => $validated['status'],
            'late_minutes' => $lateMinutes,
            'early_leave_minutes' => $earlyLeaveMinutes,
            'notes' => $notes,
        ];

        if ($validated['status'] !== 'pending_verification') {
            $payload['verified_by'] = $admin->id;
            $payload['verified_at'] = Carbon::now('Asia/Jakarta');

            if (in_array($validated['status'], ['on_time', 'late', 'early_leave'], true)) {
                $payload['rejection_reason'] = null;
            }
        } else {
            $payload['verified_by'] = null;
            $payload['verified_at'] = null;
        }

        DB::transaction(function () use ($attendance, $payload): void {
            $attendance->update($payload);
        });

        $attendance->refresh();
        $this->dpCommitService->attemptCommitFromAttendance($attendance, $admin);
        $attendance->refresh();

        if ($request->expectsJson()) {
            return response()->json([
                'success' => true,
                'message' => __('attendance.edit_success'),
                'data' => [
                    'id' => $attendance->id,
                    'uuid' => $attendance->uuid,
                    'status' => $attendance->status,
                    'late_minutes' => $attendance->late_minutes,
                    'early_leave_minutes' => $attendance->early_leave_minutes,
                    'work_duration_hours' => $attendance->getWorkDurationInHours(),
                ],
            ]);
        }

        return redirect()->back()->with('success', __('attendance.edit_success'));
    }

    /**
     * Permanently delete an attendance record and its private selfie proof file.
     */
    public function destroy(Request $request, Attendance $attendance): JsonResponse|RedirectResponse
    {
        Gate::authorize('delete', $attendance);

        $photos = array_unique(array_filter([
            $attendance->clock_in_photo_path,
            $attendance->clock_out_photo_path,
            $attendance->proof_photo_path,
        ]));

        DB::transaction(function () use ($attendance, $photos): void {
            $attendance->delete();

            foreach ($photos as $path) {
                Storage::disk('local')->delete($path);
            }
        });

        if ($request->expectsJson()) {
            return response()->json([
                'success' => true,
                'message' => __('attendance.delete_success'),
            ]);
        }

        return redirect()->back()->with('success', __('attendance.delete_success'));
    }

    /**
     * Detect any attempt to spoof or pass another employee's identifier in the request.
     */
    private function isAttemptingCrossEmployeeAction(
        Request $request,
        ?int $selfUserId,
        ?int $selfEmployeeId,
        ?string $selfEmployeeUuid
    ): bool {
        if ($request->filled('employee_id') && (int) $request->input('employee_id') !== (int) $selfEmployeeId) {
            return true;
        }

        if ($request->filled('user_id') && (int) $request->input('user_id') !== (int) $selfUserId) {
            return true;
        }

        if ($request->filled('employee_uuid') && (string) $request->input('employee_uuid') !== (string) $selfEmployeeUuid) {
            return true;
        }

        if ($request->filled('work_schedule_id')) {
            $schedule = WorkSchedule::withoutGlobalScopes()->find($request->input('work_schedule_id'));
            if ($schedule !== null && (int) $schedule->employee_id !== (int) $selfEmployeeId) {
                return true;
            }
        }

        if ($request->filled('attendance_id')) {
            $targetAttendance = Attendance::withoutGlobalScopes()->find($request->input('attendance_id'));
            if ($targetAttendance !== null && (int) $targetAttendance->employee_id !== (int) $selfEmployeeId) {
                return true;
            }
        }

        return false;
    }

    /**
     * Deliver same-day post-attendance broadcast messages without ever blocking the attendance response.
     *
     * @return list<array<string, mixed>>
     */
    private function deliverTriggeredBroadcasts(Request $request, User $user, string $triggerMode): array
    {
        try {
            $service = $this->broadcastMessageService ?? app(BroadcastMessageService::class);
            $triggered = $service->deliverTriggeredForUser($user, $triggerMode);

            if ($triggered !== [] && ! $request->expectsJson() && $request->hasSession()) {
                $request->session()->flash('triggered_broadcasts', $triggered);
            }

            return $triggered;
        } catch (Throwable $e) {
            Log::warning('Failed to deliver triggered broadcast messages: '.$e->getMessage());

            return [];
        }
    }
}
