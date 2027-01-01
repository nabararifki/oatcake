<?php

namespace App\Http\Controllers;

use App\Jobs\SendWebPushNotificationJob;
use App\Models\Attendance;
use App\Models\Company;
use App\Models\Department;
use App\Models\User;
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

        $categoryLabels = [
            'client_visit' => __('attendance.cat_client_visit'),
            'airport_pickup' => __('attendance.cat_airport_pickup'),
            'procurement' => __('attendance.cat_procurement'),
            'event' => __('attendance.cat_event'),
            'other' => __('attendance.cat_other'),
        ];

        $verificationPayloads = [];
        foreach ($attendances as $item) {
            $verificationPayloads[$item->id] = $this->buildVerificationPayload($item, $company, $user, $categoryLabels);
        }

        return view('attendance.verifications.index', [
            'currentCompany' => $company,
            'departments' => $departments,
            'attendances' => $attendances,
            'verificationPayloads' => $verificationPayloads,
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
     * Build a complete Clock-In / Clock-Out spatial verification payload for a row and inspection modal.
     *
     * @param  array<string, string>  $categoryLabels
     * @return array<string, mixed>
     */
    private function buildVerificationPayload(
        Attendance $item,
        ?Company $company,
        User $viewer,
        array $categoryLabels
    ): array {
        $companyLat = (float) ($company?->latitude ?? -7.9048250);
        $companyLon = (float) ($company?->longitude ?? 110.0572110);
        $radiusLimit = (int) ($company?->geofence_radius ?? $company?->geofence_radius_meters ?? 100);
        $tz = $company?->timezone ?: 'Asia/Jakarta';

        $empName = $item->employee?->user?->name ?? '—';
        $empPos = $item->employee?->position ?? '';
        $deptName = $item->employee?->department?->name ?? '—';
        $deptCode = $item->employee?->department?->code ?? '';
        $shiftLabel = ($item->workSchedule && ! $item->workSchedule->isOff())
            ? ($item->workSchedule->shift?->code ?? __('dashboard.custom_shift_code'))
                .' ('.substr($item->workSchedule->getEffectiveStartTime(), 0, 5)
                .'–'.substr($item->workSchedule->getEffectiveEndTime(), 0, 5).')'
            : __('attendance.no_shift');

        $categoryLabel = $item->isAutoClosedMissingClockOut() && blank($item->outside_category)
            ? __('roster.missing_clock_out_tooltip')
            : ($categoryLabels[$item->outside_category] ?? $item->outside_category ?? '—');

        $clockInAtFormatted = $item->clock_in_at?->timezone($tz)->format('Y-m-d H:i:s');
        $clockOutAtFormatted = $item->clock_out_at?->timezone($tz)->format('Y-m-d H:i:s');

        $clockInLat = $item->clock_in_latitude !== null ? (float) $item->clock_in_latitude : null;
        $clockInLon = $item->clock_in_longitude !== null ? (float) $item->clock_in_longitude : null;
        $clockOutLat = $item->clock_out_latitude !== null ? (float) $item->clock_out_latitude : null;
        $clockOutLon = $item->clock_out_longitude !== null ? (float) $item->clock_out_longitude : null;

        $clockInDistance = $item->clock_in_distance_meters !== null ? (int) $item->clock_in_distance_meters : null;
        $clockOutDistance = $item->clock_out_distance_meters !== null ? (int) $item->clock_out_distance_meters : null;

        $clockInDistanceLabel = $this->formatDistanceLabel($clockInDistance);
        $clockOutDistanceLabel = $this->formatDistanceLabel($clockOutDistance);

        $notes = (string) ($item->notes ?? '');
        $hasClockOutOutsideNote = str_contains($notes, '[SISTEM] Clock-Out di luar radius')
            || str_contains($notes, '[SYSTEM] Clock-Out outside hotel geofence')
            || str_contains($notes, '[SISTEM] Clock-Out tanpa koordinat GPS')
            || str_contains($notes, '[SYSTEM] Clock-Out without GPS coordinates');

        $isClockInOutside = filled($item->outside_category)
            || ($clockInDistance !== null && $clockInDistance > $radiusLimit);
        $isClockOutOutside = $item->clock_out_at !== null
            && (($clockOutDistance !== null && $clockOutDistance > $radiusLimit) || $hasClockOutOutsideNote);

        if ($isClockInOutside && $isClockOutOutside) {
            $violationSource = 'both';
        } elseif ($isClockOutOutside) {
            $violationSource = 'clock_out';
        } else {
            $violationSource = 'clock_in';
        }

        $clockInPhotoUrl = (filled($item->clock_in_photo_path) || filled($item->proof_photo_path))
            ? route('attendance.proof', ['attendance' => $item, 'type' => 'clock_in'])
            : null;
        $clockOutPhotoUrl = filled($item->clock_out_photo_path)
            ? route('attendance.proof', ['attendance' => $item, 'type' => 'clock_out'])
            : null;

        $primaryIsClockOut = in_array($violationSource, ['clock_out', 'both'], true);

        $primaryEvent = $primaryIsClockOut ? 'clock_out' : 'clock_in';
        $primaryEventLabel = $primaryIsClockOut
            ? __('attendance.event_clock_out')
            : __('attendance.event_clock_in');
        $primaryHasCoords = $primaryIsClockOut
            ? ($clockOutLat !== null && $clockOutLon !== null)
            : ($clockInLat !== null && $clockInLon !== null);
        $primaryLatitude = $primaryIsClockOut
            ? ($clockOutLat ?? $clockInLat ?? $companyLat)
            : ($clockInLat ?? $companyLat);
        $primaryLongitude = $primaryIsClockOut
            ? ($clockOutLon ?? $clockInLon ?? $companyLon)
            : ($clockInLon ?? $companyLon);
        $primaryDistanceMeters = $primaryIsClockOut
            ? $clockOutDistance
            : ($clockInDistance ?? 0);
        $primaryDistanceLabel = $primaryIsClockOut
            ? ($clockOutDistanceLabel ?? __('attendance.gps_unavailable_short'))
            : ($clockInDistanceLabel ?? ('0 m '.__('attendance.from_hotel_label')));
        $primaryTime = $primaryIsClockOut
            ? ($clockOutAtFormatted ?? $clockInAtFormatted ?? '—')
            : ($clockInAtFormatted ?? '—');

        $primaryPhotoUrl = $primaryIsClockOut
            ? ($clockOutPhotoUrl ?? $clockInPhotoUrl)
            : ($clockInPhotoUrl ?? $clockOutPhotoUrl);
        $primaryPhotoType = $primaryIsClockOut
            ? ($clockOutPhotoUrl !== null ? 'clock_out' : ($clockInPhotoUrl !== null ? 'clock_in' : null))
            : ($clockInPhotoUrl !== null ? 'clock_in' : ($clockOutPhotoUrl !== null ? 'clock_out' : null));

        if ($violationSource === 'both') {
            $violationBadgeLabel = __('attendance.violation_both_outside');
        } elseif ($violationSource === 'clock_out') {
            $violationBadgeLabel = __('attendance.violation_clock_out_outside');
        } elseif (filled($item->outside_category)) {
            $violationBadgeLabel = __('attendance.violation_outside_duty_clock_in');
        } elseif ($item->isAutoClosedMissingClockOut()) {
            $violationBadgeLabel = __('roster.missing_clock_out_tooltip');
        } else {
            $violationBadgeLabel = __('attendance.violation_clock_in_outside');
        }

        return [
            'id' => $item->id,
            'uuid' => $item->uuid,
            'employee_name' => $empName,
            'employee_position' => $empPos,
            'department_label' => $deptCode ? "{$deptCode} — {$deptName}" : $deptName,
            'shift_label' => $shiftLabel,
            'category_label' => $categoryLabel,
            'location_name' => $item->outside_location_name ?? '—',
            'notes' => $item->notes ?? '—',
            'late_minutes' => (int) $item->late_minutes,
            'status' => $item->status,
            'rejection_reason' => $item->rejection_reason,
            'verifier_name' => $item->verifier?->name,
            'approve_url' => route('attendance.verifications.approve', $item),
            'reject_url' => route('attendance.verifications.reject', $item),
            'can_verify' => $viewer->can('verify', $item),

            'violation_source' => $violationSource,
            'violation_badge_label' => $violationBadgeLabel,

            'clock_in_at_formatted' => $clockInAtFormatted,
            'clock_in_latitude' => $clockInLat,
            'clock_in_longitude' => $clockInLon,
            'clock_in_distance_meters' => $clockInDistance,
            'clock_in_distance_label' => $clockInDistanceLabel,
            'clock_in_photo_url' => $clockInPhotoUrl,
            'is_clock_in_outside' => $isClockInOutside,

            'clock_out_at_formatted' => $clockOutAtFormatted,
            'clock_out_latitude' => $clockOutLat,
            'clock_out_longitude' => $clockOutLon,
            'clock_out_distance_meters' => $clockOutDistance,
            'clock_out_distance_label' => $clockOutDistanceLabel,
            'clock_out_photo_url' => $clockOutPhotoUrl,
            'is_clock_out_outside' => $isClockOutOutside,

            'primary_event' => $primaryEvent,
            'primary_event_label' => $primaryEventLabel,
            'primary_latitude' => $primaryLatitude,
            'primary_longitude' => $primaryLongitude,
            'primary_has_coords' => $primaryHasCoords,
            'primary_distance_meters' => $primaryDistanceMeters,
            'primary_distance_label' => $primaryDistanceLabel,
            'primary_time' => $primaryTime,
            'primary_photo_url' => $primaryPhotoUrl,
            'primary_photo_type' => $primaryPhotoType,

            // Backward-compatible aliases mirroring the primary violation event.
            'latitude' => $primaryLatitude,
            'longitude' => $primaryLongitude,
            'distance_meters' => $primaryDistanceMeters,
            'distance_label' => $primaryDistanceLabel,
            'submitted_at' => $primaryTime,
            'proof_url' => $primaryPhotoUrl,
        ];
    }

    /**
     * Format distance in meters/kilometers with localized hotel label.
     */
    private function formatDistanceLabel(?int $meters): ?string
    {
        if ($meters === null) {
            return null;
        }

        if ($meters >= 1000) {
            return number_format($meters / 1000, 1).' km '.__('attendance.from_hotel_label');
        }

        return $meters.' m '.__('attendance.from_hotel_label');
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
