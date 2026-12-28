<?php

namespace App\Services;

use App\Models\Employee;
use App\Models\LeaveRequest;
use App\Models\Shift;
use App\Models\Tag;
use App\Models\User;
use App\Models\WorkSchedule;
use Carbon\Carbon;
use Carbon\CarbonInterface;

class LeaveRosterSyncService
{
    /**
     * Synchronize the employee's work schedules across the approved leave date range
     * using the built-in OFF representation (shift_id = null, notes = 'LEAVE:...').
     * Never creates or modifies rows in the master shifts table.
     * Snapshots any overwritten or temporarily created dates on leave_requests.roster_snapshot
     * so rollback or cancellation can restore/clean atomically.
     */
    public function syncApprovedLeave(LeaveRequest $leaveRequest, Employee $employee): void
    {
        $start = Carbon::parse($leaveRequest->start_date, 'Asia/Jakarta')->startOfDay();
        $end = Carbon::parse($leaveRequest->end_date, 'Asia/Jakarta')->startOfDay();
        $leaveCode = $leaveRequest->leaveType?->code ?? 'LEAVE';
        $leaveName = $leaveRequest->leaveType?->name ?? $leaveCode;
        $cleanReason = trim(str_replace(["\r", "\n"], ' ', (string) $leaveRequest->reason));
        $structuredNotes = mb_substr("LEAVE:{$leaveCode}:{$leaveRequest->id}|{$leaveName}: {$cleanReason}", 0, 500);

        $snapshot = [];

        $cursor = $start->copy();
        while ($cursor->lessThanOrEqualTo($end)) {
            $dateStr = $cursor->toDateString();

            $daySchedules = WorkSchedule::withoutGlobalScopes()
                ->with(['shift' => fn ($q) => $q->withoutGlobalScopes()->withTrashed()])
                ->where('company_id', $leaveRequest->company_id)
                ->where('employee_id', $employee->id)
                ->whereDate('schedule_date', $dateStr)
                ->orderBy('id')
                ->get();

            $hasOtherLockedLeave = $daySchedules->contains(function (WorkSchedule $ws) use ($leaveRequest): bool {
                if (! $ws->isLockedLeave()) {
                    return false;
                }

                return ! $this->belongsToLeaveRequest($ws, (int) $leaveRequest->id);
            });

            if ($hasOtherLockedLeave) {
                $cursor->addDay();

                continue;
            }

            $isRegularPublishedOff = $daySchedules->isNotEmpty()
                && $daySchedules->every(function (WorkSchedule $ws): bool {
                    return $ws->isOff() && $ws->status === 'published' && ! $ws->isLockedLeave();
                });

            if ($isRegularPublishedOff) {
                $cursor->addDay();

                continue;
            }

            if ($daySchedules->isNotEmpty()) {
                $originalSegments = $daySchedules
                    ->reject(fn (WorkSchedule $ws): bool => $this->belongsToLeaveRequest($ws, (int) $leaveRequest->id))
                    ->map(function (WorkSchedule $ws): array {
                        $isWorkingSchedule = ! $ws->isOff();
                        $effectiveStart = $isWorkingSchedule ? ($ws->getEffectiveStartTime() ?: null) : null;
                        $effectiveEnd = $isWorkingSchedule ? ($ws->getEffectiveEndTime() ?: null) : null;

                        return [
                            'shift_id' => $ws->shift_id !== null ? (int) $ws->shift_id : null,
                            'schedule_date' => $ws->schedule_date instanceof CarbonInterface
                                ? $ws->schedule_date->toDateString()
                                : Carbon::parse($ws->schedule_date, 'Asia/Jakarta')->toDateString(),
                            'custom_start_time' => $ws->custom_start_time,
                            'custom_end_time' => $ws->custom_end_time,
                            'effective_start_time' => $effectiveStart,
                            'effective_end_time' => $effectiveEnd,
                            'published_start_time' => $ws->published_start_time,
                            'published_end_time' => $ws->published_end_time,
                            'duty_tag_id' => $ws->duty_tag_id !== null ? (int) $ws->duty_tag_id : null,
                            'status' => $ws->status,
                            'notes' => $ws->notes,
                            'created_by' => $ws->created_by !== null ? (int) $ws->created_by : null,
                        ];
                    })
                    ->values()
                    ->all();

                if ($originalSegments !== []) {
                    $snapshot[$dateStr] = [
                        'action' => 'overwritten',
                        'schedules' => $originalSegments,
                    ];
                }

                $primary = $daySchedules->first();

                // Delete any secondary split-shift segments on the same date
                foreach ($daySchedules->slice(1) as $extraSegment) {
                    $extraSegment->delete();
                }

                $primary->update([
                    'shift_id' => null,
                    'custom_start_time' => null,
                    'custom_end_time' => null,
                    'published_start_time' => null,
                    'published_end_time' => null,
                    'duty_tag_id' => null,
                    'status' => 'published',
                    'notes' => $structuredNotes,
                ]);
            } else {
                $snapshot[$dateStr] = [
                    'action' => 'created',
                    'schedules' => [],
                ];

                WorkSchedule::withoutGlobalScopes()->create([
                    'company_id' => $leaveRequest->company_id,
                    'employee_id' => $employee->id,
                    'shift_id' => null,
                    'schedule_date' => $dateStr,
                    'custom_start_time' => null,
                    'custom_end_time' => null,
                    'published_start_time' => null,
                    'published_end_time' => null,
                    'duty_tag_id' => null,
                    'status' => 'published',
                    'notes' => $structuredNotes,
                ]);
            }

            $cursor->addDay();
        }

        $leaveRequest->update([
            'roster_snapshot' => $snapshot !== [] ? $snapshot : null,
        ]);
    }

    /**
     * Release locked LEAVE: schedules belonging strictly to the given leave request.
     * - If the date had original schedules snapshotted ('overwritten'), restore them safely.
     * - If the date was originally empty ('created') or has no snapshot, delete the temporary OFF row cleanly.
     */
    public function releaseApprovedLeave(
        LeaveRequest $leaveRequest,
        Employee $employee,
        string $startDateStr,
        string $endDateStr
    ): void {
        $leaveRequestId = (int) $leaveRequest->id;

        $lockedSchedules = WorkSchedule::withoutGlobalScopes()
            ->where('company_id', $employee->company_id)
            ->where('employee_id', $employee->id)
            ->whereDate('schedule_date', '>=', $startDateStr)
            ->whereDate('schedule_date', '<=', $endDateStr)
            ->where(function ($q) use ($leaveRequestId): void {
                $q->where('notes', 'like', "LEAVE:%:{$leaveRequestId}|%")
                    ->orWhere('notes', 'like', "LEAVE:%:{$leaveRequestId}:%")
                    ->orWhere('notes', 'like', "LEAVE:%:{$leaveRequestId}");
            })
            ->orderBy('id')
            ->get();

        $snapshot = is_array($leaveRequest->roster_snapshot) ? $leaveRequest->roster_snapshot : [];

        $groupedByDate = $lockedSchedules->groupBy(
            fn (WorkSchedule $ws): string => $ws->schedule_date instanceof CarbonInterface
                ? $ws->schedule_date->toDateString()
                : Carbon::parse($ws->schedule_date, 'Asia/Jakarta')->toDateString()
        );

        foreach ($groupedByDate as $dateStr => $lockedRows) {
            foreach ($lockedRows as $lockedRow) {
                $lockedRow->delete();
            }

            $daySnap = $snapshot[$dateStr] ?? null;
            if (! is_array($daySnap) || ($daySnap['action'] ?? null) !== 'overwritten' || empty($daySnap['schedules'])) {
                continue;
            }

            $hasExistingOnDate = WorkSchedule::withoutGlobalScopes()
                ->where('company_id', $employee->company_id)
                ->where('employee_id', $employee->id)
                ->whereDate('schedule_date', $dateStr)
                ->exists();

            if ($hasExistingOnDate) {
                continue;
            }

            foreach ($daySnap['schedules'] as $segment) {
                if (! is_array($segment)) {
                    continue;
                }

                $shiftId = isset($segment['shift_id']) && $segment['shift_id'] !== null
                    ? (int) $segment['shift_id']
                    : null;
                $customStart = $segment['custom_start_time'] ?? null;
                $customEnd = $segment['custom_end_time'] ?? null;

                if ($shiftId !== null) {
                    $shiftExists = Shift::withoutGlobalScopes()
                        ->withTrashed()
                        ->whereKey($shiftId)
                        ->exists();

                    if (! $shiftExists) {
                        $fallbackStart = ! empty($customStart) ? $customStart : ($segment['effective_start_time'] ?? null);
                        $fallbackEnd = ! empty($customEnd) ? $customEnd : ($segment['effective_end_time'] ?? null);

                        if (empty($fallbackStart) || empty($fallbackEnd)) {
                            continue;
                        }

                        $shiftId = null;
                        $customStart = $fallbackStart;
                        $customEnd = $fallbackEnd;
                    }
                }

                $dutyTagId = isset($segment['duty_tag_id']) && $segment['duty_tag_id'] !== null
                    ? (int) $segment['duty_tag_id']
                    : null;
                if ($dutyTagId !== null && ! Tag::withoutGlobalScopes()->whereKey($dutyTagId)->exists()) {
                    $dutyTagId = null;
                }

                $createdBy = isset($segment['created_by']) && $segment['created_by'] !== null
                    ? (int) $segment['created_by']
                    : null;
                if ($createdBy !== null && ! User::whereKey($createdBy)->exists()) {
                    $createdBy = null;
                }

                WorkSchedule::withoutGlobalScopes()->create([
                    'company_id' => $employee->company_id,
                    'employee_id' => $employee->id,
                    'shift_id' => $shiftId,
                    'schedule_date' => $segment['schedule_date'] ?? $dateStr,
                    'custom_start_time' => $customStart,
                    'custom_end_time' => $customEnd,
                    'published_start_time' => $segment['published_start_time'] ?? null,
                    'published_end_time' => $segment['published_end_time'] ?? null,
                    'duty_tag_id' => $dutyTagId,
                    'status' => $segment['status'] ?? 'published',
                    'notes' => $segment['notes'] ?? null,
                    'created_by' => $createdBy,
                ]);
            }
        }

        $leaveRequest->roster_snapshot = null;
    }

    /**
     * Determine whether a locked leave schedule row belongs to the specified leave request ID.
     */
    private function belongsToLeaveRequest(WorkSchedule $ws, int $leaveRequestId): bool
    {
        $meta = $ws->parseLeaveMetadata();
        $existingReqId = $meta['leave_request_id'] ?? null;
        if ($existingReqId !== null) {
            return (int) $existingReqId === $leaveRequestId;
        }

        if (preg_match('/^LEAVE:[^:|]+:(\d+)/', (string) $ws->notes, $matches) === 1) {
            return (int) $matches[1] === $leaveRequestId;
        }

        return false;
    }
}
