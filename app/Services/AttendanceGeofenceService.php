<?php

namespace App\Services;

use App\Models\Attendance;
use App\Models\Company;
use App\Models\Employee;
use App\Models\LeaveRequest;
use App\Models\Shift;
use App\Models\WorkSchedule;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;

class AttendanceGeofenceService
{
    /**
     * Mean Earth radius in meters for Haversine formula.
     */
    public const EARTH_RADIUS_METERS = 6371000.0;

    /**
     * Strict upper bound (meters) for indoor GPS accuracy drift buffer to prevent spoofing.
     */
    public const MAX_ACCURACY_BUFFER_METERS = 30;

    /**
     * Maximum reliable GPS accuracy (meters) eligible for indoor drift buffer.
     * Readings worse than this threshold receive zero buffer to prevent spoofing/BTS drift bypasses.
     */
    public const MAX_RELIABLE_GPS_ACCURACY_METERS = 100.0;

    /**
     * Default Novotel YIA coordinates fallback.
     */
    public const DEFAULT_LATITUDE = -7.9048250;
    public const DEFAULT_LONGITUDE = 110.0572110;

    /**
     * Hours after shift end before an unclosed attendance is forcibly transitioned to pending_verification.
     */
    public const HANGING_ATTENDANCE_HOURS = 12;

    /**
     * Automatically close hanging open attendances (clock_in_at != null, clock_out_at == null)
     * whose effective shift end time + 12 hours has elapsed in the company timezone.
     */
    public function resolveHangingAttendances(int $employeeId, ?Carbon $referenceTime = null, ?string $timezone = null): int
    {
        $openAttendances = Attendance::withoutGlobalScopes()
            ->with([
                'workSchedule' => fn ($q) => $q->withoutGlobalScopes()->with([
                    'shift' => fn ($sq) => $sq->withoutGlobalScopes()->withTrashed(),
                ]),
            ])
            ->where('employee_id', $employeeId)
            ->where('status', '!=', 'rejected')
            ->whereNotNull('clock_in_at')
            ->whereNull('clock_out_at')
            ->excludeAutoClosedHanging()
            ->orderBy('id')
            ->get();

        if ($openAttendances->isEmpty()) {
            return 0;
        }

        $tz = is_string($timezone) && trim($timezone) !== ''
            ? trim($timezone)
            : (Employee::withoutGlobalScopes()->with('company')->find($employeeId)?->company?->timezone ?: 'Asia/Jakarta');

        $now = ($referenceTime ?? Carbon::now($tz))->copy()->timezone($tz);
        $resolvedCount = 0;

        foreach ($openAttendances as $attendance) {
            if ($this->isClosedWithoutClockOut($attendance, $now, $tz)) {
                continue;
            }

            $effectiveEndTime = $this->resolveAttendanceEffectiveEndDateTime($attendance, $tz);
            $cutoff = $effectiveEndTime->copy()->addHours(self::HANGING_ATTENDANCE_HOURS);

            if (! $now->greaterThan($cutoff)) {
                continue;
            }

            $closed = DB::transaction(function () use ($attendance, $cutoff, $tz): bool {
                $locked = Attendance::withoutGlobalScopes()
                    ->with([
                        'workSchedule' => fn ($q) => $q->withoutGlobalScopes()->with([
                            'shift' => fn ($sq) => $sq->withoutGlobalScopes()->withTrashed(),
                        ]),
                    ])
                    ->whereKey($attendance->id)
                    ->lockForUpdate()
                    ->first();

                if (
                    $locked === null
                    || $locked->clock_out_at !== null
                    || $locked->status === 'rejected'
                    || $this->isClosedWithoutClockOut($locked, null, $tz)
                    || ($locked->verified_at !== null && $locked->verified_at->copy()->timezone($tz)->greaterThanOrEqualTo($cutoff))
                ) {
                    return false;
                }

                $systemNote = __('attendance.system_note_forgot_clock_out');
                $existingNotes = trim((string) ($locked->notes ?? ''));

                $locked->status = 'pending_verification';
                $locked->clock_out_at = null;
                $locked->notes = $existingNotes !== ''
                    ? "{$existingNotes}\n{$systemNote}"
                    : $systemNote;
                $locked->save();

                return true;
            });

            if ($closed) {
                $resolvedCount++;
            }
        }

        return $resolvedCount;
    }

    /**
     * Determine whether an attendance without a clock-out timestamp is permanently closed
     * (auto-closed by the 12-hour breaker or verified/corrected at or after the 12-hour cutoff).
     * Active same-day sessions approved early (before cutoff) return false so clock-out remains enabled.
     */
    public function isClosedWithoutClockOut(
        Attendance $attendance,
        ?Carbon $referenceTime = null,
        ?string $timezone = null
    ): bool {
        if ($attendance->clock_out_at !== null) {
            return false;
        }

        if ($attendance->isAutoClosedMissingClockOut()) {
            return true;
        }

        if ($attendance->verified_at === null) {
            return false;
        }

        $tz = is_string($timezone) && trim($timezone) !== ''
            ? trim($timezone)
            : ($attendance->relationLoaded('employee')
                ? ($attendance->employee?->company?->timezone ?: 'Asia/Jakarta')
                : (Company::withoutGlobalScopes()->whereKey($attendance->company_id)->value('timezone') ?: 'Asia/Jakarta'));

        if ($attendance->work_schedule_id !== null && (! $attendance->relationLoaded('workSchedule') || $attendance->workSchedule === null)) {
            $attendance->load([
                'workSchedule' => fn ($q) => $q->withoutGlobalScopes()->with([
                    'shift' => fn ($sq) => $sq->withoutGlobalScopes()->withTrashed(),
                ]),
            ]);
        }

        $cutoff = $this->resolveAttendanceEffectiveEndDateTime($attendance, $tz)
            ->copy()
            ->addHours(self::HANGING_ATTENDANCE_HOURS);

        return $attendance->verified_at->copy()->timezone($tz)->greaterThanOrEqualTo($cutoff);
    }

    /**
     * Resolve the employee's active open attendance (clocked in, not clocked out,
     * and neither auto-closed by the 12-hour breaker nor verified/corrected post-cutoff).
     */
    public function resolveActiveOpenAttendance(
        Employee $employee,
        ?Carbon $referenceTime = null,
        ?string $timezone = null,
        bool $requireSchedule = false
    ): ?Attendance {
        $tz = is_string($timezone) && trim($timezone) !== ''
            ? trim($timezone)
            : (($employee->relationLoaded('company')
                ? $employee->company?->timezone
                : Company::withoutGlobalScopes()->whereKey($employee->company_id)->value('timezone')) ?: 'Asia/Jakarta');

        $now = ($referenceTime ?? Carbon::now($tz))->copy()->timezone($tz);

        $candidates = Attendance::withoutGlobalScopes()
            ->with([
                'workSchedule' => fn ($q) => $q->withoutGlobalScopes()->with([
                    'shift' => fn ($sq) => $sq->withoutGlobalScopes()->withTrashed(),
                    'dutyTag' => fn ($tq) => $tq->withoutGlobalScopes(),
                ]),
            ])
            ->where('company_id', $employee->company_id)
            ->where('employee_id', $employee->id)
            ->where('status', '!=', 'rejected')
            ->when($requireSchedule, fn ($q) => $q->whereNotNull('work_schedule_id'))
            ->whereNotNull('clock_in_at')
            ->whereNull('clock_out_at')
            ->excludeAutoClosedHanging()
            ->latest('clock_in_at')
            ->get();

        return $candidates->first(
            fn (Attendance $candidate): bool => ! $this->isClosedWithoutClockOut($candidate, $now, $tz)
        );
    }

    /**
     * Resolve all work schedule IDs already completed by normal clock-out or permanently closed without clock-out
     * (12-hour auto-close or post-cutoff administrative verification/correction).
     *
     * @return list<int>
     */
    protected function resolveCompletedScheduleIds(
        Employee $employee,
        Carbon $referenceTime,
        ?string $timezone = null
    ): array {
        $tz = is_string($timezone) && trim($timezone) !== ''
            ? trim($timezone)
            : (($employee->relationLoaded('company')
                ? $employee->company?->timezone
                : Company::withoutGlobalScopes()->whereKey($employee->company_id)->value('timezone')) ?: 'Asia/Jakarta');

        $clockedOutIds = Attendance::withoutGlobalScopes()
            ->where('company_id', $employee->company_id)
            ->where('employee_id', $employee->id)
            ->where('status', '!=', 'rejected')
            ->whereNotNull('work_schedule_id')
            ->whereNotNull('clock_out_at')
            ->pluck('work_schedule_id')
            ->map(fn ($id) => (int) $id)
            ->all();

        $closedWithoutClockOutIds = Attendance::withoutGlobalScopes()
            ->with([
                'workSchedule' => fn ($q) => $q->withoutGlobalScopes()->with([
                    'shift' => fn ($sq) => $sq->withoutGlobalScopes()->withTrashed(),
                ]),
            ])
            ->where('company_id', $employee->company_id)
            ->where('employee_id', $employee->id)
            ->where('status', '!=', 'rejected')
            ->whereNotNull('work_schedule_id')
            ->whereNull('clock_out_at')
            ->get()
            ->filter(fn (Attendance $att): bool => $this->isClosedWithoutClockOut($att, $referenceTime, $tz))
            ->pluck('work_schedule_id')
            ->map(fn ($id) => (int) $id)
            ->all();

        return array_values(array_unique(array_merge($clockedOutIds, $closedWithoutClockOutIds)));
    }

    /**
     * Resolve the effective shift end Carbon timestamp in the given company timezone for an attendance record.
     */
    protected function resolveAttendanceEffectiveEndDateTime(Attendance $attendance, string $timezone): Carbon
    {
        $schedule = $attendance->workSchedule;

        if ($schedule !== null && ! $schedule->isOff()) {
            $dateStr = $schedule->schedule_date?->toDateString();
            $startStr = $schedule->getEffectiveStartTime();
            $endStr = $schedule->getEffectiveEndTime();

            if (! empty($dateStr) && $startStr !== '' && $endStr !== '') {
                $startDt = Carbon::createFromFormat('Y-m-d H:i:s', "{$dateStr} {$startStr}", $timezone);
                $endDt = Carbon::createFromFormat('Y-m-d H:i:s', "{$dateStr} {$endStr}", $timezone);

                if ($endDt->lessThanOrEqualTo($startDt)) {
                    $endDt->addDay();
                }

                return $endDt;
            }
        }

        return Carbon::parse($attendance->clock_in_at)->timezone($timezone)->addHours(8);
    }

    /**
     * Calculate exact geodesic distance in meters between two WGS84 coordinates using the Haversine formula.
     */
    public function calculateDistance(float $lat1, float $lon1, float $lat2, float $lon2): float
    {
        $deltaPhi = deg2rad($lat2 - $lat1);
        $deltaLambda = deg2rad($lon2 - $lon1);

        $phi1 = deg2rad($lat1);
        $phi2 = deg2rad($lat2);

        $a = sin($deltaPhi / 2) ** 2
            + cos($phi1) * cos($phi2) * (sin($deltaLambda / 2) ** 2);

        $a = min(1.0, max(0.0, $a));
        $c = 2 * atan2(sqrt($a), sqrt(1.0 - $a));

        return round(self::EARTH_RADIUS_METERS * $c, 2);
    }

    /**
     * Compute the bounded indoor GPS accuracy drift buffer (meters).
     * Returns 0 when accuracy is missing, invalid, non-positive, or exceeds the reliability ceiling.
     */
    public function calculateAccuracyBuffer(?float $gpsAccuracyMeters): int
    {
        if (
            $gpsAccuracyMeters === null
            || ! is_finite($gpsAccuracyMeters)
            || $gpsAccuracyMeters <= 0.0
            || $gpsAccuracyMeters > self::MAX_RELIABLE_GPS_ACCURACY_METERS
        ) {
            return 0;
        }

        return (int) min((int) round($gpsAccuracyMeters), self::MAX_ACCURACY_BUFFER_METERS);
    }

    /**
     * Validate whether the user's coordinates fall within the company's operational geofence radius,
     * applying a strictly bounded indoor GPS accuracy drift buffer when a reliable accuracy is provided.
     *
     * @return array{
     *     is_inside: bool,
     *     distance_meters: int,
     *     effective_distance_meters: int,
     *     accuracy_buffer_meters: int,
     *     gps_accuracy_meters: ?int,
     *     radius_limit: int
     * }
     */
    public function validateGeofence(
        Company $company,
        float $userLat,
        float $userLon,
        ?float $gpsAccuracyMeters = null
    ): array {
        $targetLat = $company->latitude !== null ? (float) $company->latitude : self::DEFAULT_LATITUDE;
        $targetLon = $company->longitude !== null ? (float) $company->longitude : self::DEFAULT_LONGITUDE;
        $radiusLimit = (int) ($company->geofence_radius ?? 100);

        $rawDistanceMeters = (int) round($this->calculateDistance($targetLat, $targetLon, $userLat, $userLon));
        $normalizedAccuracy = ($gpsAccuracyMeters !== null && is_finite($gpsAccuracyMeters) && $gpsAccuracyMeters >= 0.0)
            ? (int) round($gpsAccuracyMeters)
            : null;
        $accuracyBufferMeters = $this->calculateAccuracyBuffer($gpsAccuracyMeters);
        $effectiveDistanceMeters = max(0, $rawDistanceMeters - $accuracyBufferMeters);

        return [
            'is_inside' => $effectiveDistanceMeters <= $radiusLimit,
            'distance_meters' => $rawDistanceMeters,
            'effective_distance_meters' => $effectiveDistanceMeters,
            'accuracy_buffer_meters' => $accuracyBufferMeters,
            'gps_accuracy_meters' => $normalizedAccuracy,
            'radius_limit' => $radiusLimit,
        ];
    }

    /**
     * Format the Clock-In outside-radius error message with optional GPS accuracy diagnostic.
     */
    public function formatClockInOutsideErrorMessage(
        int $rawDistanceMeters,
        int $radiusLimit,
        ?int $gpsAccuracyMeters = null
    ): string {
        if ($gpsAccuracyMeters !== null) {
            return __('attendance.err_outside_radius_with_accuracy', [
                'distance' => $rawDistanceMeters,
                'radius' => $radiusLimit,
                'accuracy' => $gpsAccuracyMeters,
            ]);
        }

        return __('attendance.err_outside_radius', [
            'distance' => $rawDistanceMeters,
            'radius' => $radiusLimit,
        ]);
    }

    /**
     * Format the regular Clock-Out outside-radius rejection message with optional GPS accuracy diagnostic.
     */
    public function formatClockOutOutsideErrorMessage(
        int $rawDistanceMeters,
        int $radiusLimit,
        ?int $gpsAccuracyMeters = null
    ): string {
        if ($gpsAccuracyMeters !== null) {
            return __('attendance.err_clock_out_outside_radius_with_accuracy', [
                'distance' => $rawDistanceMeters,
                'radius' => $radiusLimit,
                'accuracy' => $gpsAccuracyMeters,
            ]);
        }

        return __('attendance.err_clock_out_outside_radius', [
            'distance' => $rawDistanceMeters,
            'radius' => $radiusLimit,
        ]);
    }

    /**
     * Format the Clock-Out outside-radius system note with optional GPS accuracy diagnostic.
     */
    public function formatClockOutOutsideSystemNote(
        int $rawDistanceMeters,
        ?int $gpsAccuracyMeters = null
    ): string {
        if ($gpsAccuracyMeters !== null) {
            return __('attendance.system_note_clock_out_outside_with_accuracy', [
                'distance' => $rawDistanceMeters,
                'accuracy' => $gpsAccuracyMeters,
            ]);
        }

        return __('attendance.system_note_clock_out_outside', [
            'distance' => $rawDistanceMeters,
        ]);
    }

    /**
     * Format the Clock-Out outside-radius pending verification response message.
     */
    public function formatClockOutOutsidePendingMessage(
        int $rawDistanceMeters,
        ?int $gpsAccuracyMeters = null
    ): string {
        if ($gpsAccuracyMeters !== null) {
            return __('attendance.msg_clock_out_outside_pending_with_accuracy', [
                'distance' => $rawDistanceMeters,
                'accuracy' => $gpsAccuracyMeters,
            ]);
        }

        return __('attendance.msg_clock_out_outside_pending', [
            'distance' => $rawDistanceMeters,
        ]);
    }

    /**
     * Check whether the employee is on approved leave (or has a LEAVE:-locked schedule) on the given date.
     */
    public function isEmployeeOnApprovedLeave(Employee $employee, ?Carbon $referenceTime = null): bool
    {
        $nowWib = ($referenceTime ?? Carbon::now('Asia/Jakarta'))->copy()->timezone('Asia/Jakarta');
        $todayDate = $nowWib->toDateString();

        $hasLockedSchedule = WorkSchedule::withoutGlobalScopes()
            ->where('company_id', $employee->company_id)
            ->where('employee_id', $employee->id)
            ->whereDate('schedule_date', $todayDate)
            ->where('status', '!=', 'pending_delete')
            ->where('notes', 'like', 'LEAVE:%')
            ->exists();

        if ($hasLockedSchedule) {
            return true;
        }

        return LeaveRequest::withoutGlobalScopes()
            ->where('company_id', $employee->company_id)
            ->where('employee_id', $employee->id)
            ->where('status', LeaveRequest::STATUS_APPROVED)
            ->whereDate('start_date', '<=', $todayDate)
            ->whereDate('end_date', '>=', $todayDate)
            ->exists();
    }

    /**
     * Find the active operational shift whose start_time is closest to the clock-in time
     * using circular 24-hour distance (in minutes).
     */
    public function findNearestShiftForClockIn(Employee $employee, Carbon $clockInAt): ?Shift
    {
        $clockInWib = $clockInAt->copy()->timezone('Asia/Jakarta');
        $mIn = ((int) $clockInWib->format('G') * 60) + (int) $clockInWib->format('i');

        $allCandidates = Shift::withoutGlobalScopes()
            ->where('company_id', $employee->company_id)
            ->whereNull('deleted_at')
            ->where('is_active', true)
            ->where('code', '!=', 'OFF')
            ->whereNotNull('start_time')
            ->orderBy('id')
            ->get();

        if ($allCandidates->isEmpty()) {
            return null;
        }

        $autoAssignableCandidates = $allCandidates->where('is_auto_assignable', true)->values();
        $candidatePool = $autoAssignableCandidates->isNotEmpty() ? $autoAssignableCandidates : $allCandidates;

        $isModEligible = (bool) ($employee->getAttribute('is_mod_eligible') ?? false)
            || $employee->hasTag('MOD_ELIGIBLE');

        $candidates = $candidatePool->filter(function (Shift $shift) use ($isModEligible): bool {
            $isModShift = strtoupper((string) $shift->code) === 'MOD'
                || (bool) ($shift->getAttribute('is_mod') ?? false);

            if ($isModShift && ! $isModEligible) {
                return false;
            }

            return true;
        })->values();

        if ($candidates->isEmpty()) {
            $candidates = $candidatePool;
        }

        $bestShift = null;
        $bestDistance = PHP_INT_MAX;
        $bestStartsAtOrAfter = false;

        foreach ($candidates as $shift) {
            $startParsed = Carbon::parse($shift->start_time, 'Asia/Jakarta');
            $mShift = ((int) $startParsed->format('G') * 60) + (int) $startParsed->format('i');

            $delta = abs($mIn - $mShift);
            $distance = min($delta, 1440 - $delta);
            $startsAtOrAfter = $mShift >= $mIn;

            if ($distance < $bestDistance) {
                $bestDistance = $distance;
                $bestShift = $shift;
                $bestStartsAtOrAfter = $startsAtOrAfter;
            } elseif ($distance === $bestDistance && $bestShift !== null) {
                if ($startsAtOrAfter && ! $bestStartsAtOrAfter) {
                    $bestShift = $shift;
                    $bestStartsAtOrAfter = true;
                } elseif ($startsAtOrAfter === $bestStartsAtOrAfter && $shift->id < $bestShift->id) {
                    $bestShift = $shift;
                }
            }
        }

        return $bestShift;
    }

    /**
     * Automatically create or convert an OFF WorkSchedule to the nearest operational shift on clock-in.
     */
    public function autoAssignNearestShift(
        Employee $employee,
        Carbon $clockInAt,
        ?WorkSchedule $existingOffSchedule = null
    ): ?WorkSchedule {
        if ($this->isEmployeeOnApprovedLeave($employee, $clockInAt)) {
            return $existingOffSchedule;
        }

        $nearestShift = $this->findNearestShiftForClockIn($employee, $clockInAt);
        if ($nearestShift === null) {
            return $existingOffSchedule;
        }

        $todayDate = $clockInAt->copy()->timezone('Asia/Jakarta')->toDateString();

        $targetSchedule = $existingOffSchedule ?? WorkSchedule::withoutGlobalScopes()
            ->where('company_id', $employee->company_id)
            ->where('employee_id', $employee->id)
            ->whereDate('schedule_date', $todayDate)
            ->where('status', '!=', 'pending_delete')
            ->first();

        if ($targetSchedule !== null) {
            if ($targetSchedule->isLockedLeave()) {
                return $targetSchedule;
            }

            if ($targetSchedule->isOff()) {
                $targetSchedule->update([
                    'shift_id' => $nearestShift->id,
                    'status' => 'published',
                    'custom_start_time' => null,
                    'custom_end_time' => null,
                    'notes' => 'Auto-assigned on clock-in',
                ]);

                return WorkSchedule::withoutGlobalScopes()
                    ->with([
                        'shift' => fn ($q) => $q->withoutGlobalScopes()->withTrashed(),
                        'dutyTag' => fn ($q) => $q->withoutGlobalScopes(),
                    ])
                    ->find($targetSchedule->id);
            }

            return $targetSchedule;
        }

        $created = WorkSchedule::withoutGlobalScopes()->create([
            'company_id' => $employee->company_id,
            'employee_id' => $employee->id,
            'shift_id' => $nearestShift->id,
            'schedule_date' => $todayDate,
            'status' => 'published',
            'notes' => 'Auto-assigned on clock-in',
        ]);

        return WorkSchedule::withoutGlobalScopes()
            ->with([
                'shift' => fn ($q) => $q->withoutGlobalScopes()->withTrashed(),
                'dutyTag' => fn ($q) => $q->withoutGlobalScopes(),
            ])
            ->find($created->id);
    }

    /**
     * Resolve the active published work schedule for the employee on the given Asia/Jakarta date.
     * Supports multi-session (split shift) schedules on the same day and auto-assignment on unscheduled clock-in.
     */
    public function resolveTodaySchedule(
        Employee $employee,
        ?Carbon $referenceTime = null,
        bool $autoAssignOnUnscheduled = true
    ): ?WorkSchedule {
        $nowWib = ($referenceTime ?? Carbon::now('Asia/Jakarta'))->copy()->timezone('Asia/Jakarta');
        $todayDate = $nowWib->toDateString();

        $openAttendance = $this->resolveActiveOpenAttendance($employee, $nowWib, null, true);

        if ($openAttendance !== null && $openAttendance->workSchedule !== null) {
            return $openAttendance->workSchedule;
        }

        $completedScheduleIds = $this->resolveCompletedScheduleIds($employee, $nowWib);

        $activeCrossDaySchedule = $this->resolveActivePreviousDayCrossDaySchedule(
            $employee,
            $nowWib,
            $completedScheduleIds
        );
        if ($activeCrossDaySchedule !== null) {
            return $activeCrossDaySchedule;
        }

        $schedules = WorkSchedule::withoutGlobalScopes()
            ->with([
                'shift' => fn ($q) => $q->withoutGlobalScopes()->withTrashed(),
                'dutyTag' => fn ($q) => $q->withoutGlobalScopes(),
            ])
            ->where('company_id', $employee->company_id)
            ->where('employee_id', $employee->id)
            ->whereDate('schedule_date', $todayDate)
            ->where('status', 'published')
            ->get()
            ->sortBy(fn (WorkSchedule $ws) => ($ws->getEffectiveStartTime() ?: '99:99:99') . '_' . str_pad((string) $ws->id, 10, '0', STR_PAD_LEFT))
            ->values();

        $company = $employee->relationLoaded('company')
            ? $employee->company
            : Company::withoutGlobalScopes()->find($employee->company_id);

        $allowAutoAssign = $autoAssignOnUnscheduled
            && (bool) ($company?->auto_assign_shift_on_clock_in ?? true);

        if ($schedules->isEmpty()) {
            if ($allowAutoAssign) {
                return $this->autoAssignNearestShift($employee, $nowWib);
            }

            return null;
        }

        $workingSchedules = $schedules->filter(fn (WorkSchedule $ws) => ! $ws->isOff())->values();

        if ($workingSchedules->isEmpty()) {
            $offSchedule = $schedules->first();
            if ($allowAutoAssign) {
                return $this->autoAssignNearestShift($employee, $nowWib, $offSchedule);
            }

            return $offSchedule;
        }

        $uncompleted = $workingSchedules->first(
            fn (WorkSchedule $ws) => ! in_array((int) $ws->id, $completedScheduleIds, true)
        );

        return $uncompleted ?? $workingSchedules->last();
    }

    /**
     * Resolve an uncompleted previous-day (D-1) cross-midnight schedule whose effective shift window is still ongoing.
     *
     * @param  list<int>  $completedScheduleIds
     */
    protected function resolveActivePreviousDayCrossDaySchedule(
        Employee $employee,
        Carbon $nowWib,
        array $completedScheduleIds = []
    ): ?WorkSchedule {
        $yesterdayDate = $nowWib->copy()->subDay()->toDateString();

        $candidates = WorkSchedule::withoutGlobalScopes()
            ->with([
                'shift' => fn ($q) => $q->withoutGlobalScopes()->withTrashed(),
                'dutyTag' => fn ($q) => $q->withoutGlobalScopes(),
            ])
            ->where('company_id', $employee->company_id)
            ->where('employee_id', $employee->id)
            ->whereDate('schedule_date', $yesterdayDate)
            ->where('status', 'published')
            ->get()
            ->filter(function (WorkSchedule $ws) use ($nowWib, $completedScheduleIds): bool {
                if ($ws->isOff() || ! $this->isCrossDaySchedule($ws)) {
                    return false;
                }

                if (in_array((int) $ws->id, $completedScheduleIds, true)) {
                    return false;
                }

                $endDt = $ws->getEffectiveEndDateTime();

                return $endDt !== null && $nowWib->lessThan($endDt);
            })
            ->sortByDesc(fn (WorkSchedule $ws) => ($ws->getEffectiveStartTime() ?: '00:00:00') . '_' . str_pad((string) $ws->id, 10, '0', STR_PAD_LEFT))
            ->values();

        return $candidates->first();
    }

    /**
     * Determine whether a working schedule spans across midnight into the next calendar day.
     */
    protected function isCrossDaySchedule(WorkSchedule $ws): bool
    {
        if ($ws->isOff()) {
            return false;
        }

        $startStr = $ws->getEffectiveStartTime();
        $endStr = $ws->getEffectiveEndTime();

        if (! empty($ws->custom_start_time) || ! empty($ws->custom_end_time)) {
            return $startStr !== '' && $endStr !== '' && $endStr <= $startStr;
        }

        return (bool) ($ws->shift?->cross_day ?? false)
            || ($startStr !== '' && $endStr !== '' && $endStr <= $startStr);
    }

    /**
     * Resolve multi-session (split shift) state for the Dashboard attendance widget.
     *
     * @return array{
     *     working_schedules: \Illuminate\Support\Collection<int, WorkSchedule>,
     *     completed_count: int,
     *     next_pending_schedule: ?WorkSchedule,
     *     is_waiting_next_session: bool,
     *     next_session_index: int,
     *     next_session_start_time: string
     * }
     */
    public function resolveTodaySessionsState(Employee $employee, ?Carbon $referenceTime = null): array
    {
        $nowWib = ($referenceTime ?? Carbon::now('Asia/Jakarta'))->copy()->timezone('Asia/Jakarta');
        $todayDate = $nowWib->toDateString();

        $workingSchedules = WorkSchedule::withoutGlobalScopes()
            ->with([
                'shift' => fn ($q) => $q->withoutGlobalScopes()->withTrashed(),
                'dutyTag' => fn ($q) => $q->withoutGlobalScopes(),
            ])
            ->where('company_id', $employee->company_id)
            ->where('employee_id', $employee->id)
            ->whereDate('schedule_date', $todayDate)
            ->where('status', 'published')
            ->get()
            ->filter(fn (WorkSchedule $ws) => ! $ws->isOff())
            ->sortBy(fn (WorkSchedule $ws) => ($ws->getEffectiveStartTime() ?: '99:99:99') . '_' . str_pad((string) $ws->id, 10, '0', STR_PAD_LEFT))
            ->values();

        $openAttendance = $this->resolveActiveOpenAttendance($employee, $nowWib);

        $completedScheduleIds = $this->resolveCompletedScheduleIds($employee, $nowWib);

        $activeCrossDaySchedule = $this->resolveActivePreviousDayCrossDaySchedule(
            $employee,
            $nowWib,
            $completedScheduleIds
        );

        if ($activeCrossDaySchedule !== null && ! $workingSchedules->contains('id', $activeCrossDaySchedule->id)) {
            $workingSchedules = collect([$activeCrossDaySchedule])->merge($workingSchedules)->values();
        }

        $completedCount = $workingSchedules
            ->filter(fn (WorkSchedule $ws) => in_array((int) $ws->id, $completedScheduleIds, true))
            ->count();

        $nextPendingSchedule = $workingSchedules->first(
            fn (WorkSchedule $ws) => ! in_array((int) $ws->id, $completedScheduleIds, true)
        );

        $isWaitingNextSession = $openAttendance === null
            && $completedCount > 0
            && $nextPendingSchedule !== null;

        $nextSessionIndex = $completedCount + 1;
        $nextSessionStartTime = $nextPendingSchedule
            ? substr($nextPendingSchedule->getEffectiveStartTime(), 0, 5)
            : '';

        return [
            'working_schedules' => $workingSchedules,
            'completed_count' => $completedCount,
            'next_pending_schedule' => $nextPendingSchedule,
            'is_waiting_next_session' => $isWaitingNextSession,
            'next_session_index' => $nextSessionIndex,
            'next_session_start_time' => $nextSessionStartTime,
        ];
    }

    /**
     * Determine whether the employee already has a non-rejected attendance bound to the given schedule.
     */
    public function hasExistingAttendanceForSchedule(Employee $employee, WorkSchedule $schedule): bool
    {
        return Attendance::withoutGlobalScopes()
            ->where('company_id', $employee->company_id)
            ->where('employee_id', $employee->id)
            ->where('work_schedule_id', $schedule->id)
            ->where('status', '!=', 'rejected')
            ->exists();
    }

    /**
     * Resolve the active or today-schedule-bound attendance record without leaking a completed previous-day
     * cross-midnight shift into today's Clock-In state.
     */
    public function resolveTodayAttendance(
        Employee $employee,
        ?Carbon $referenceTime = null,
        ?WorkSchedule $resolvedSchedule = null
    ): ?Attendance {
        $openAttendance = $this->resolveActiveOpenAttendance($employee, $referenceTime);

        if ($openAttendance !== null) {
            return $openAttendance;
        }

        $nowWib = ($referenceTime ?? Carbon::now('Asia/Jakarta'))->copy()->timezone('Asia/Jakarta');
        $todayDate = $nowWib->toDateString();
        $targetSchedule = $resolvedSchedule ?? $this->resolveTodaySchedule($employee, $nowWib, false);

        if ($targetSchedule !== null && ! $targetSchedule->isOff()) {
            return Attendance::withoutGlobalScopes()
                ->with(['workSchedule.shift'])
                ->where('company_id', $employee->company_id)
                ->where('employee_id', $employee->id)
                ->where('status', '!=', 'rejected')
                ->where('work_schedule_id', $targetSchedule->id)
                ->latest('clock_in_at')
                ->first();
        }

        $company = $employee->relationLoaded('company')
            ? $employee->company
            : Company::withoutGlobalScopes()->find($employee->company_id);
        [$dayStart, $dayEnd] = $this->resolveDayClockInBounds($todayDate, $company);

        return Attendance::withoutGlobalScopes()
            ->with(['workSchedule.shift'])
            ->where('company_id', $employee->company_id)
            ->where('employee_id', $employee->id)
            ->where('status', '!=', 'rejected')
            ->where(function ($query) use ($todayDate, $dayStart, $dayEnd): void {
                $query->whereHas('workSchedule', function ($wq) use ($todayDate): void {
                    $wq->withoutGlobalScopes()->whereDate('schedule_date', $todayDate);
                })->orWhere(function ($unscheduled) use ($dayStart, $dayEnd): void {
                    $unscheduled->whereNull('work_schedule_id')
                        ->whereBetween('clock_in_at', [$dayStart, $dayEnd]);
                });
            })
            ->latest('clock_in_at')
            ->first();
    }

    /**
     * Resolve timezone-safe clock_in_at boundaries for a calendar date in the active company's timezone.
     *
     * @return array{0: Carbon, 1: Carbon}
     */
    protected function resolveDayClockInBounds(string $dateString, ?Company $company): array
    {
        $timezone = $company?->timezone ?: 'Asia/Jakarta';
        $startUtc = Carbon::parse($dateString, $timezone)->startOfDay()->utc();
        $endUtc = Carbon::parse($dateString, $timezone)->endOfDay()->utc();

        if (DB::connection()->getDriverName() === 'pgsql') {
            return [$startUtc, $endUtc];
        }

        $appTimezone = (string) config('app.timezone', 'Asia/Jakarta');

        return [
            $startUtc->copy()->timezone($appTimezone),
            $endUtc->copy()->timezone($appTimezone),
        ];
    }

    /**
     * Evaluate clock-in punctuality against the shift's effective start time and grace period.
     *
     * @return array{status: string, late_minutes: int}
     */
    public function evaluateClockIn(?WorkSchedule $schedule, Carbon $clockInAt): array
    {
        if ($schedule === null || $schedule->isOff()) {
            return [
                'status' => 'on_time',
                'late_minutes' => 0,
            ];
        }

        $startDt = $schedule->getEffectiveStartDateTime();
        if ($startDt === null) {
            return [
                'status' => 'on_time',
                'late_minutes' => 0,
            ];
        }

        $clockInWib = $clockInAt->copy()->timezone('Asia/Jakarta');

        // Align cross-midnight startDt when circular difference exceeds 12 hours (720m)
        if ($this->isCrossDaySchedule($schedule)) {
            $rawSignedDiff = $startDt->diffInMinutes($clockInWib, false);
            if ($rawSignedDiff > 720) {
                $startDt = $startDt->copy()->addDay();
            } elseif ($rawSignedDiff < -720) {
                $startDt = $startDt->copy()->subDay();
            }
        }

        $graceMinutes = (int) ($schedule->shift?->grace_period_minutes ?? 15);
        $thresholdDt = $startDt->copy()->addMinutes($graceMinutes);

        if ($clockInWib->lessThanOrEqualTo($thresholdDt)) {
            $withinGraceLateMinutes = 0;
            if ($schedule->notes === 'Auto-assigned on clock-in' && $clockInWib->greaterThan($startDt)) {
                $withinGraceLateMinutes = (int) floor($startDt->diffInMinutes($clockInWib));
            }

            return [
                'status' => 'on_time',
                'late_minutes' => $withinGraceLateMinutes,
            ];
        }

        $lateMinutes = (int) floor($startDt->diffInMinutes($clockInWib));

        return [
            'status' => 'late',
            'late_minutes' => max(1, $lateMinutes),
        ];
    }

    /**
     * Evaluate clock-out against the shift's effective end time to calculate early leave minutes.
     *
     * @return array{early_leave_minutes: int, is_early_leave: bool}
     */
    public function evaluateClockOut(?WorkSchedule $schedule, Carbon $clockOutAt): array
    {
        if ($schedule === null || $schedule->isOff()) {
            return [
                'early_leave_minutes' => 0,
                'is_early_leave' => false,
            ];
        }

        $endDt = $schedule->getEffectiveEndDateTime();
        if ($endDt === null) {
            return [
                'early_leave_minutes' => 0,
                'is_early_leave' => false,
            ];
        }

        $clockOutWib = $clockOutAt->copy()->timezone('Asia/Jakarta');

        if ($clockOutWib->lessThan($endDt)) {
            $earlyMinutes = (int) floor($clockOutWib->diffInMinutes($endDt));

            return [
                'early_leave_minutes' => max(0, $earlyMinutes),
                'is_early_leave' => $earlyMinutes > 0,
            ];
        }

        return [
            'early_leave_minutes' => 0,
            'is_early_leave' => false,
        ];
    }
}
