<?php

namespace App\Http\Controllers;

use App\Jobs\SendWebPushNotificationJob;
use App\Models\Attendance;
use App\Models\Company;
use App\Models\Department;
use App\Services\AuditTrailService;
use App\Services\DpCommitService;
use App\Services\WebPushService;
use App\Support\WebPushNotificationRegistry;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\View\View;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Throwable;

class AttendanceVerificationController extends Controller
{
    public function __construct(
        private readonly DpCommitService $dpCommitService,
        private readonly ?WebPushService $webPushService = null
    ) {}

    /**
     * Display the manager/admin outside attendance verification console.
     */
    public function index(Request $request): View
    {
        Gate::authorize('viewVerifications', Attendance::class);

        $user = $request->user();
        $company = $user->isSuperAdmin() && session('active_company_id')
            ? Company::find(session('active_company_id'))
            : ($user->company ?? Company::first());

        $isManager = $user->isSupervisorOrManager();
        $actorEmployee = $user->employee;
        $managerDeptId = $isManager ? $actorEmployee?->department_id : null;

        $departmentsQuery = Department::withoutGlobalScopes()
            ->where('company_id', $company?->id)
            ->orderBy('name');

        if ($isManager) {
            $departmentsQuery->where('id', $managerDeptId ?? 0);
        }

        $departments = $departmentsQuery->get();

        $statusFilter = (string) $request->query('status', 'pending_verification');
        $selectedDeptId = $isManager
            ? null
            : ($request->filled('department_id') ? (int) $request->query('department_id') : null);
        $dateFrom = $request->filled('date_from') ? (string) $request->query('date_from') : null;
        $dateTo = $request->filled('date_to') ? (string) $request->query('date_to') : null;

        $baseScopedQuery = function () use ($company, $isManager, $actorEmployee, $managerDeptId): Builder {
            $q = Attendance::withoutGlobalScopes()
                ->where('company_id', $company?->id)
                ->where(function (Builder $w): void {
                    $w->where('is_outside_geofence', true)
                        ->orWhere('status', 'pending_verification')
                        ->orWhereNotNull('verified_at');
                });

            if ($isManager) {
                if ($actorEmployee === null) {
                    $q->whereRaw('1 = 0');
                } else {
                    $q->where('employee_id', '!=', $actorEmployee->id)
                        ->whereHas('employee', function (Builder $empQuery) use ($actorEmployee, $managerDeptId): void {
                            $empQuery->withoutGlobalScopes()
                                ->where('company_id', $actorEmployee->company_id)
                                ->where(function (Builder $sub) use ($actorEmployee, $managerDeptId): void {
                                    $sub->where('manager_id', $actorEmployee->id);
                                    if ($managerDeptId !== null) {
                                        $sub->orWhere('department_id', $managerDeptId);
                                    }
                                });
                        });
                }
            }

            return $q;
        };

        $todayWib = Carbon::now('Asia/Jakarta')->toDateString();

        $stats = [
            'pending' => (clone $baseScopedQuery())->where('status', 'pending_verification')->count(),
            'approved_today' => (clone $baseScopedQuery())
                ->whereIn('status', ['on_time', 'late', 'early_leave'])
                ->whereDate('verified_at', $todayWib)
                ->count(),
            'rejected_today' => (clone $baseScopedQuery())
                ->where('status', 'rejected')
                ->whereDate('verified_at', $todayWib)
                ->count(),
        ];

        $query = $baseScopedQuery()
            ->with([
                'employee' => fn ($eq) => $eq->withoutGlobalScopes()->with([
                    'user',
                    'department' => fn ($dq) => $dq->withoutGlobalScopes(),
                ]),
                'workSchedule' => fn ($wq) => $wq->withoutGlobalScopes()->with([
                    'shift' => fn ($sq) => $sq->withoutGlobalScopes()->withTrashed(),
                ]),
                'verifier',
            ]);

        if ($statusFilter !== 'all' && $statusFilter !== '') {
            $query->where('status', $statusFilter);
        }

        if ($selectedDeptId !== null) {
            $query->whereHas('employee', function (Builder $empQuery) use ($selectedDeptId): void {
                $empQuery->where('department_id', $selectedDeptId);
            });
        }

        if ($dateFrom !== null) {
            $query->whereDate('clock_in_at', '>=', $dateFrom);
        }

        if ($dateTo !== null) {
            $query->whereDate('clock_in_at', '<=', $dateTo);
        }

        $attendances = $query->orderByDesc('clock_in_at')->paginate(25)->withQueryString();

        return view('attendance.verifications.index', [
            'currentCompany' => $company,
            'departments' => $departments,
            'attendances' => $attendances,
            'stats' => $stats,
            'filters' => [
                'status' => $statusFilter,
                'department_id' => $selectedDeptId,
                'date_from' => $dateFrom,
                'date_to' => $dateTo,
            ],
        ]);
    }

    /**
     * Approve an outside duty attendance submission.
     */
    public function approve(Request $request, Attendance $attendance): JsonResponse|RedirectResponse
    {
        $attendance->loadMissing([
            'employee' => fn ($q) => $q->withoutGlobalScopes(),
        ]);

        Gate::authorize('verify', $attendance);

        $newStatus = ((int) $attendance->late_minutes > 0) ? 'late' : 'on_time';

        $attendance->update([
            'status' => $newStatus,
            'verified_by' => $request->user()->id,
            'verified_at' => Carbon::now('Asia/Jakarta'),
            'rejection_reason' => null,
        ]);

        $attendance->refresh();
        $this->dpCommitService->attemptCommitFromAttendance($attendance, $request->user());
        $attendance->refresh();

        app(AuditTrailService::class)->record(
            'verified',
            $attendance,
            ['status' => 'pending_verification'],
            [
                'status' => $attendance->status,
                'verified_by' => $request->user()->id,
            ],
            "Outside-duty attendance #{$attendance->id} verified ({$attendance->status})",
            ['action' => 'approve'],
            $request->user(),
            (int) $attendance->company_id
        );

        $this->notifyAttendanceVerificationOutcome($attendance, true);

        if ($request->expectsJson()) {
            return response()->json([
                'success' => true,
                'message' => __('attendance.approve_success'),
                'data' => [
                    'id' => $attendance->id,
                    'uuid' => $attendance->uuid,
                    'status' => $attendance->status,
                    'dp_committed_at' => $attendance->dp_committed_at?->timezone('Asia/Jakarta')->toIso8601String(),
                    'dp_ledger_entry_id' => $attendance->dp_ledger_entry_id,
                    'verified_by' => $attendance->verified_by,
                    'verified_at' => $attendance->verified_at?->timezone('Asia/Jakarta')->toIso8601String(),
                ],
            ]);
        }

        return redirect()->back()->with('success', __('attendance.approve_success'));
    }

    /**
     * Reject an outside duty attendance submission with a mandatory reason.
     */
    public function reject(Request $request, Attendance $attendance): JsonResponse|RedirectResponse
    {
        $attendance->loadMissing([
            'employee' => fn ($q) => $q->withoutGlobalScopes(),
        ]);

        Gate::authorize('verify', $attendance);

        $validated = $request->validate([
            'rejection_reason' => ['required', 'string', 'min:5', 'max:500'],
        ]);

        $attendance->update([
            'status' => 'rejected',
            'verified_by' => $request->user()->id,
            'verified_at' => Carbon::now('Asia/Jakarta'),
            'rejection_reason' => $validated['rejection_reason'],
        ]);

        app(AuditTrailService::class)->record(
            'rejected',
            $attendance,
            ['status' => 'pending_verification'],
            [
                'status' => 'rejected',
                'verified_by' => $request->user()->id,
                'rejection_reason' => $validated['rejection_reason'],
            ],
            "Outside-duty attendance #{$attendance->id} rejected",
            ['action' => 'reject'],
            $request->user(),
            (int) $attendance->company_id
        );

        $this->notifyAttendanceVerificationOutcome($attendance, false, $validated['rejection_reason']);

        if ($request->expectsJson()) {
            return response()->json([
                'success' => true,
                'message' => __('attendance.reject_success'),
                'data' => [
                    'id' => $attendance->id,
                    'uuid' => $attendance->uuid,
                    'status' => $attendance->status,
                    'rejection_reason' => $attendance->rejection_reason,
                    'verified_by' => $attendance->verified_by,
                    'verified_at' => $attendance->verified_at?->timezone('Asia/Jakarta')->toIso8601String(),
                ],
            ]);
        }

        return redirect()->back()->with('success', __('attendance.reject_success'));
    }

    /**
     * Securely stream the private compressed WebP selfie proof photo for authorized users.
     */
    public function streamProofPhoto(Request $request, Attendance $attendance): BinaryFileResponse
    {
        $attendance->loadMissing([
            'employee' => fn ($q) => $q->withoutGlobalScopes(),
        ]);

        Gate::authorize('viewProof', $attendance);

        $type = (string) $request->query('type', 'clock_in');
        $photoPath = $type === 'clock_out'
            ? $attendance->clock_out_photo_path
            : ($attendance->clock_in_photo_path ?: $attendance->proof_photo_path);

        if (empty($photoPath) || ! Storage::disk('local')->exists($photoPath)) {
            abort(404);
        }

        $fullPath = Storage::disk('local')->path($photoPath);
        $mimeType = str_ends_with(strtolower($photoPath), '.webp')
            ? 'image/webp'
            : (Storage::disk('local')->mimeType($photoPath) ?: 'image/webp');

        return response()->file($fullPath, [
            'Content-Type' => $mimeType,
            'Cache-Control' => 'private, max-age=3600',
        ]);
    }

    /**
     * Notify the employee when their outside-duty attendance has been approved or rejected.
     */
    private function notifyAttendanceVerificationOutcome(
        Attendance $attendance,
        bool $approved,
        ?string $rejectionReason = null
    ): void {
        try {
            $attendance->loadMissing('employee.user');
            $staffUser = $attendance->employee?->user;
            if ($staffUser === null || ! $staffUser->is_active) {
                return;
            }

            $location = $attendance->outside_location_name ?: '-';

            SendWebPushNotificationJob::dispatch(
                [$staffUser->id],
                'attendance_verified',
                $approved
                    ? __('pwa.notif_attendance_approved_title')
                    : __('pwa.notif_attendance_rejected_title'),
                $approved
                    ? __('pwa.notif_attendance_approved_body', ['location' => $location])
                    : __('pwa.notif_attendance_rejected_body', [
                        'location' => $location,
                        'reason' => $rejectionReason ?? '-',
                    ]),
                route('attendance.index', [], false),
                [
                    'attendance_id' => $attendance->id,
                    'attendance_uuid' => $attendance->uuid,
                    'verification_status' => $attendance->status,
                ],
                WebPushNotificationRegistry::MODULE_PERSONAL_ATTENDANCE
            );
        } catch (Throwable $e) {
            Log::warning('Failed to dispatch attendance verification notification: '.$e->getMessage());
        }
    }
}
