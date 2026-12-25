<?php

namespace App\Services;

use App\Jobs\SendWebPushNotificationJob;
use App\Support\WebPushNotificationRegistry;
use App\Models\Employee;
use App\Models\LeaveRequest;
use App\Models\LeaveRequestApproval;
use App\Models\Shift;
use App\Models\User;
use App\Models\WorkSchedule;
use Carbon\Carbon;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;
use RuntimeException;
use Throwable;

class LeaveApprovalService
{
    public function __construct(
        private readonly LeaveLedgerService $leaveLedgerService,
        private readonly SmartDecisionService $smartDecisionService,
        private readonly ?WebPushService $webPushService = null,
        private readonly ?AuditTrailService $auditTrailService = null
    ) {}

    /**
     * Tier 1 Approval.
     * Unified flow: Manager / Direct Superior transitions pending_manager -> pending_hr.
     * Does NOT debit the leave ledger (quota remains reserved until Tier 2 finalization).
     * Also finalizes legacy v1.3.1 in-flight HOD requests that already passed HR Tier 1.
     *
     * @throws ValidationException
     */
    public function approveTier1(LeaveRequest $leaveRequest, User $actor, ?string $notes = null): LeaveRequest
    {
        $isLegacyFinalized = false;
        $previousStatus = $leaveRequest->status;
        $cleanNotes = $notes !== null && trim($notes) !== '' ? trim($notes) : null;

        $approvedRequest = DB::transaction(function () use ($leaveRequest, $actor, $cleanNotes, &$isLegacyFinalized, &$previousStatus): LeaveRequest {
            $lockedEmployee = Employee::withoutGlobalScopes()
                ->with(['tags' => fn ($q) => $q->withoutGlobalScopes()])
                ->whereKey($leaveRequest->employee_id)
                ->lockForUpdate()
                ->firstOrFail();

            $lockedRequest = LeaveRequest::withoutGlobalScopes()
                ->with(['leaveType' => fn ($q) => $q->withoutGlobalScopes()])
                ->whereKey($leaveRequest->id)
                ->lockForUpdate()
                ->firstOrFail();

            $isHod = $lockedEmployee->hasTag('HOD');
            $this->ensureNotManagerSelfApproval($lockedRequest, $actor, $isHod);

            if ($lockedRequest->status !== LeaveRequest::STATUS_PENDING_MANAGER) {
                throw ValidationException::withMessages([
                    'status' => [__('leave.err_invalid_status_for_tier1')],
                ]);
            }

            $previousStatus = $lockedRequest->status;

            if ($lockedRequest->isLegacyInFlightHodPendingSuperior()) {
                $isLegacyFinalized = true;

                return $this->finalizeApproval($lockedRequest, $lockedEmployee, $actor, $cleanNotes, true);
            }

            $now = Carbon::now('Asia/Jakarta');
            $lockedRequest->update([
                'status' => LeaveRequest::STATUS_PENDING_HR,
                'manager_approved_by' => $actor->id,
                'manager_approved_at' => $now,
            ]);

            LeaveRequestApproval::withoutGlobalScopes()->create([
                'company_id' => $lockedRequest->company_id,
                'leave_request_id' => $lockedRequest->id,
                'approver_id' => $actor->id,
                'tier' => LeaveRequestApproval::TIER_MANAGER,
                'action' => LeaveRequestApproval::ACTION_APPROVED,
                'notes' => $cleanNotes,
                'smart_score_snapshot' => $lockedRequest->smart_score,
                'acted_at' => $now,
            ]);

            return $lockedRequest->refresh();
        }, 3);

        ($this->auditTrailService ?? app(AuditTrailService::class))->record(
            'approved_tier1',
            $approvedRequest,
            ['status' => $previousStatus],
            array_filter([
                'status' => $approvedRequest->status,
                'manager_approved_by' => $approvedRequest->manager_approved_by,
                'hr_approved_by' => $approvedRequest->hr_approved_by,
                'ledger_entry_id' => $approvedRequest->ledger_entry_id,
                'notes' => $cleanNotes,
            ], static fn ($v) => $v !== null),
            $isLegacyFinalized
                ? "Legacy in-flight HOD superior approval finalized leave request #{$approvedRequest->id}"
                : "Tier 1 manager approval for leave request #{$approvedRequest->id}",
            $isLegacyFinalized
                ? ['tier' => 1, 'legacy_in_flight_finalized' => true]
                : ['tier' => 1],
            $actor,
            (int) $approvedRequest->company_id
        );

        if ($isLegacyFinalized) {
            $this->dispatchTier2ApprovedNotification($approvedRequest);
        } else {
            $this->dispatchTier1ApprovedNotifications($approvedRequest, $actor);
        }

        return $approvedRequest;
    }

    /**
     * Tier 2 Final Approval.
     * Unified flow: Final HR / Admin approval (pending_hr -> approved).
     * Supports legacy v1.3.1 in-flight HOD requests (pending_manager with hr_approved_by already set).
     * Atomically depletes the leave ledger via FIFO (if requires_quota), transitions status to approved,
     * syncs the employee's roster schedules to OFF, and recalculates overlapping pending requests' SPK SMART scores.
     *
     * @throws ValidationException
     */
    public function approveTier2(LeaveRequest $leaveRequest, User $actor, ?string $notes = null): LeaveRequest
    {
        $previousStatus = $leaveRequest->status;
        $cleanNotes = $notes !== null && trim($notes) !== '' ? trim($notes) : null;

        $approvedRequest = DB::transaction(function () use ($leaveRequest, $actor, $cleanNotes, &$previousStatus): LeaveRequest {
            $lockedEmployee = Employee::withoutGlobalScopes()
                ->with(['tags' => fn ($q) => $q->withoutGlobalScopes()])
                ->whereKey($leaveRequest->employee_id)
                ->lockForUpdate()
                ->firstOrFail();

            $lockedRequest = LeaveRequest::withoutGlobalScopes()
                ->with(['leaveType' => fn ($q) => $q->withoutGlobalScopes()])
                ->whereKey($leaveRequest->id)
                ->lockForUpdate()
                ->firstOrFail();

            $isHod = $lockedEmployee->hasTag('HOD');
            $this->ensureNotManagerSelfApproval($lockedRequest, $actor, $isHod);
            $previousStatus = $lockedRequest->status;

            if ($lockedRequest->isLegacyInFlightHodPendingSuperior()) {
                $isDirectManager = $actor->employee !== null
                    && $lockedEmployee->manager_id !== null
                    && (int) $actor->employee->id === (int) $lockedEmployee->manager_id;

                if (! $actor->isAdminOrAbove() && ! $isDirectManager) {
                    throw ValidationException::withMessages([
                        'status' => [__('leave.err_invalid_status_for_tier2')],
                    ]);
                }

                return $this->finalizeApproval($lockedRequest, $lockedEmployee, $actor, $cleanNotes, true);
            }

            if ($lockedRequest->status !== LeaveRequest::STATUS_PENDING_HR || ! $actor->isAdminOrAbove()) {
                throw ValidationException::withMessages([
                    'status' => [__('leave.err_invalid_status_for_tier2')],
                ]);
            }

            return $this->finalizeApproval($lockedRequest, $lockedEmployee, $actor, $cleanNotes, false);
        }, 3);

        ($this->auditTrailService ?? app(AuditTrailService::class))->record(
            'approved_tier2',
            $approvedRequest,
            ['status' => $previousStatus],
            array_filter([
                'status' => LeaveRequest::STATUS_APPROVED,
                'manager_approved_by' => $approvedRequest->manager_approved_by,
                'hr_approved_by' => $approvedRequest->hr_approved_by,
                'ledger_entry_id' => $approvedRequest->ledger_entry_id,
                'notes' => $cleanNotes,
            ], static fn ($v) => $v !== null),
            "Tier 2 final HR approval for leave request #{$approvedRequest->id}",
            ['tier' => 2],
            $actor,
            (int) $approvedRequest->company_id
        );

        $this->dispatchTier2ApprovedNotification($approvedRequest);

        return $approvedRequest;
    }

    /**
     * Finalize leave request approval with atomic FIFO ledger debit, approval audit record,
     * roster OFF sync, and overlapping SMART score recalculation.
     *
     * @throws ValidationException
     */
    private function finalizeApproval(
        LeaveRequest $lockedRequest,
        Employee $lockedEmployee,
        User $actor,
        ?string $cleanNotes,
        bool $recordAsManagerTier = false
    ): LeaveRequest {
        if ($lockedRequest->ledger_entry_id !== null) {
            throw ValidationException::withMessages([
                'status' => [__('leave.err_invalid_status_for_tier2')],
            ]);
        }

        $leaveType = $lockedRequest->leaveType;
        $ledgerEntryId = null;

        if ($leaveType !== null && $leaveType->requires_quota) {
            try {
                $ledgerEntry = $this->leaveLedgerService->recordDebit(
                    $lockedEmployee,
                    $leaveType,
                    (int) $lockedRequest->total_days,
                    [
                        'reference_type' => 'leave_request',
                        'reference_id' => $lockedRequest->id,
                        'notes' => $cleanNotes ?: sprintf(
                            'Approved leave request (%s to %s)',
                            $lockedRequest->start_date->format('Y-m-d'),
                            $lockedRequest->end_date->format('Y-m-d')
                        ),
                        'created_by' => $actor->id,
                    ]
                );
                $ledgerEntryId = $ledgerEntry->id;
            } catch (RuntimeException|InvalidArgumentException $e) {
                throw ValidationException::withMessages([
                    'leave_type_id' => [$e->getMessage()],
                ]);
            }
        }

        $now = Carbon::now('Asia/Jakarta');
        $updatePayload = [
            'status' => LeaveRequest::STATUS_APPROVED,
            'ledger_entry_id' => $ledgerEntryId,
        ];

        if ($recordAsManagerTier) {
            $updatePayload['manager_approved_by'] = $actor->id;
            $updatePayload['manager_approved_at'] = $now;
        } else {
            $updatePayload['hr_approved_by'] = $actor->id;
            $updatePayload['hr_approved_at'] = $now;
        }

        $lockedRequest->update($updatePayload);

        LeaveRequestApproval::withoutGlobalScopes()->create([
            'company_id' => $lockedRequest->company_id,
            'leave_request_id' => $lockedRequest->id,
            'approver_id' => $actor->id,
            'tier' => $recordAsManagerTier ? LeaveRequestApproval::TIER_MANAGER : LeaveRequestApproval::TIER_HR,
            'action' => LeaveRequestApproval::ACTION_APPROVED,
            'notes' => $cleanNotes,
            'smart_score_snapshot' => $lockedRequest->smart_score,
            'acted_at' => $now,
        ]);

        $this->syncApprovedLeaveToRoster($lockedRequest, $lockedEmployee);
        $this->recalculateOverlappingPendingRequests($lockedRequest, $lockedEmployee);

        return $lockedRequest->refresh();
    }

    /**
     * Reject a pending leave request (Tier 1 or Tier 2).
     * Releases any reserved quota without mutating the leave ledger.
     *
     * @throws ValidationException
     */
    public function reject(LeaveRequest $leaveRequest, User $actor, string $reason): LeaveRequest
    {
        $cleanReason = trim($reason);
        if (mb_strlen($cleanReason) < 5) {
            throw ValidationException::withMessages([
                'reason' => [__('leave.err_rejection_reason_min')],
            ]);
        }

        if (! $leaveRequest->isPending()) {
            throw ValidationException::withMessages([
                'status' => [__('leave.err_invalid_status_for_reject')],
            ]);
        }

        $previousStatus = $leaveRequest->status;
        $rejectedRequest = DB::transaction(function () use ($leaveRequest, $actor, $cleanReason, &$previousStatus): LeaveRequest {
            $lockedEmployee = Employee::withoutGlobalScopes()
                ->with(['tags' => fn ($q) => $q->withoutGlobalScopes()])
                ->whereKey($leaveRequest->employee_id)
                ->lockForUpdate()
                ->firstOrFail();

            $lockedRequest = LeaveRequest::withoutGlobalScopes()
                ->whereKey($leaveRequest->id)
                ->lockForUpdate()
                ->firstOrFail();

            if (! $lockedRequest->isPending()) {
                throw ValidationException::withMessages([
                    'status' => [__('leave.err_invalid_status_for_reject')],
                ]);
            }

            $isHod = $lockedEmployee->hasTag('HOD');
            $this->ensureNotManagerSelfApproval($lockedRequest, $actor, $isHod);

            if ($lockedRequest->status === LeaveRequest::STATUS_PENDING_HR && ! $actor->isAdminOrAbove()) {
                throw ValidationException::withMessages([
                    'status' => [__('leave.err_invalid_status_for_reject')],
                ]);
            }

            $tier = $lockedRequest->status === LeaveRequest::STATUS_PENDING_MANAGER
                ? LeaveRequestApproval::TIER_MANAGER
                : LeaveRequestApproval::TIER_HR;

            $previousStatus = $lockedRequest->status;
            $now = Carbon::now('Asia/Jakarta');

            $lockedRequest->update([
                'status' => LeaveRequest::STATUS_REJECTED,
                'rejected_by' => $actor->id,
                'rejected_at' => $now,
                'rejection_reason' => $cleanReason,
            ]);

            LeaveRequestApproval::withoutGlobalScopes()->create([
                'company_id' => $lockedRequest->company_id,
                'leave_request_id' => $lockedRequest->id,
                'approver_id' => $actor->id,
                'tier' => $tier,
                'action' => LeaveRequestApproval::ACTION_REJECTED,
                'notes' => $cleanReason,
                'smart_score_snapshot' => $lockedRequest->smart_score,
                'acted_at' => $now,
            ]);

            return $lockedRequest->refresh();
        }, 3);

        ($this->auditTrailService ?? app(AuditTrailService::class))->record(
            'rejected',
            $rejectedRequest,
            ['status' => $previousStatus],
            [
                'status' => LeaveRequest::STATUS_REJECTED,
                'rejected_by' => $actor->id,
                'rejection_reason' => $cleanReason,
            ],
            "Leave request #{$rejectedRequest->id} rejected",
            [],
            $actor,
            (int) $rejectedRequest->company_id
        );

        $this->dispatchRejectedNotification($rejectedRequest, $cleanReason);

        return $rejectedRequest;
    }

    /**
     * Step back (roll back) the most recent approval tier by one stage without hard-deleting ledger or approval history.
     * - approved -> pending_hr (emergency override permitted even for running/past leave):
     *   restores quota to active non-expired buckets only, removes locked LEAVE: roster schedules, clears HR approval.
     * - pending_hr -> pending_manager (strictly blocked when employee.manager_id or manager_approved_by is null):
     *   clears manager approval without touching ledger or roster.
     *
     * @throws ValidationException
     */
    public function rollbackApproval(LeaveRequest $leaveRequest, User $actor, string $reason, ?string $expectedStatus = null): LeaveRequest
    {
        $cleanReason = trim($reason);
        if (mb_strlen($cleanReason) < 5) {
            throw ValidationException::withMessages([
                'reason' => [__('leave.err_rollback_reason_min')],
            ]);
        }

        $guardStatus = $expectedStatus ?? $leaveRequest->status;
        $previousStatus = $leaveRequest->status;
        $revokedTier = LeaveRequestApproval::TIER_HR;
        $oldValues = [];
        $refundMeta = [
            'entry' => null,
            'restored_active_days' => 0,
            'expired_forfeited_days' => 0,
        ];

        $rolledBackRequest = DB::transaction(function () use (
            $leaveRequest,
            $actor,
            $cleanReason,
            $guardStatus,
            &$previousStatus,
            &$revokedTier,
            &$oldValues,
            &$refundMeta
        ): LeaveRequest {
            $lockedEmployee = Employee::withoutGlobalScopes()
                ->with(['tags' => fn ($q) => $q->withoutGlobalScopes()])
                ->whereKey($leaveRequest->employee_id)
                ->lockForUpdate()
                ->firstOrFail();

            $lockedRequest = LeaveRequest::withoutGlobalScopes()
                ->with(['leaveType' => fn ($q) => $q->withoutGlobalScopes()])
                ->whereKey($leaveRequest->id)
                ->lockForUpdate()
                ->firstOrFail();

            if ($lockedRequest->status !== $guardStatus) {
                throw ValidationException::withMessages([
                    'status' => [__('leave.err_invalid_status_for_rollback')],
                ]);
            }

            $previousStatus = $lockedRequest->status;
            $oldValues = [
                'status' => $lockedRequest->status,
                'manager_approved_by' => $lockedRequest->manager_approved_by,
                'hr_approved_by' => $lockedRequest->hr_approved_by,
                'ledger_entry_id' => $lockedRequest->ledger_entry_id,
            ];

            $now = Carbon::now('Asia/Jakarta');

            if ($lockedRequest->status === LeaveRequest::STATUS_APPROVED) {
                $revokedTier = LeaveRequestApproval::TIER_HR;

                if ($lockedRequest->ledger_entry_id !== null && $lockedRequest->leaveType !== null && $lockedRequest->leaveType->requires_quota) {
                    $refundMeta = $this->leaveLedgerService->recordApprovalRollbackRefund(
                        $lockedEmployee,
                        $lockedRequest->leaveType,
                        (int) $lockedRequest->total_days,
                        $lockedRequest,
                        $actor,
                        "Rollback persetujuan Tier 2 cuti #{$lockedRequest->id}: {$cleanReason}"
                    );
                }

                $startDateStr = $lockedRequest->start_date instanceof CarbonInterface
                    ? $lockedRequest->start_date->toDateString()
                    : Carbon::parse($lockedRequest->start_date, 'Asia/Jakarta')->toDateString();
                $endDateStr = $lockedRequest->end_date instanceof CarbonInterface
                    ? $lockedRequest->end_date->toDateString()
                    : Carbon::parse($lockedRequest->end_date, 'Asia/Jakarta')->toDateString();

                $this->removeLeaveFromRoster($lockedEmployee, $startDateStr, $endDateStr, (int) $lockedRequest->id);

                $lockedRequest->update([
                    'status' => LeaveRequest::STATUS_PENDING_HR,
                    'ledger_entry_id' => null,
                    'hr_approved_by' => null,
                    'hr_approved_at' => null,
                ]);

                LeaveRequestApproval::withoutGlobalScopes()->create([
                    'company_id' => $lockedRequest->company_id,
                    'leave_request_id' => $lockedRequest->id,
                    'approver_id' => $actor->id,
                    'tier' => LeaveRequestApproval::TIER_HR,
                    'action' => LeaveRequestApproval::ACTION_REVOKED,
                    'notes' => $cleanReason,
                    'smart_score_snapshot' => $lockedRequest->smart_score,
                    'acted_at' => $now,
                ]);

                $this->smartDecisionService->evaluateSingle($lockedRequest, true);
                $this->recalculateOverlappingPendingRequests($lockedRequest, $lockedEmployee);

                return $lockedRequest->refresh();
            }

            if ($lockedRequest->status === LeaveRequest::STATUS_PENDING_HR) {
                if ($lockedEmployee->manager_id === null || $lockedRequest->manager_approved_by === null) {
                    throw ValidationException::withMessages([
                        'status' => [__('leave.err_rollback_tier1_unavailable')],
                    ]);
                }

                $revokedTier = LeaveRequestApproval::TIER_MANAGER;

                $lockedRequest->update([
                    'status' => LeaveRequest::STATUS_PENDING_MANAGER,
                    'manager_approved_by' => null,
                    'manager_approved_at' => null,
                ]);

                LeaveRequestApproval::withoutGlobalScopes()->create([
                    'company_id' => $lockedRequest->company_id,
                    'leave_request_id' => $lockedRequest->id,
                    'approver_id' => $actor->id,
                    'tier' => LeaveRequestApproval::TIER_MANAGER,
                    'action' => LeaveRequestApproval::ACTION_REVOKED,
                    'notes' => $cleanReason,
                    'smart_score_snapshot' => $lockedRequest->smart_score,
                    'acted_at' => $now,
                ]);

                $this->smartDecisionService->evaluateSingle($lockedRequest, true);

                return $lockedRequest->refresh();
            }

            throw ValidationException::withMessages([
                'status' => [__('leave.err_invalid_status_for_rollback')],
            ]);
        }, 3);

        ($this->auditTrailService ?? app(AuditTrailService::class))->record(
            'approval_revoked',
            $rolledBackRequest,
            $oldValues,
            [
                'status' => $rolledBackRequest->status,
                'manager_approved_by' => $rolledBackRequest->manager_approved_by,
                'hr_approved_by' => $rolledBackRequest->hr_approved_by,
                'ledger_entry_id' => $rolledBackRequest->ledger_entry_id,
                'reason' => $cleanReason,
            ],
            "Approval Tier {$revokedTier} rolled back ({$previousStatus} -> {$rolledBackRequest->status}) for leave request #{$rolledBackRequest->id}",
            [
                'rolled_back_tier' => $revokedTier,
                'previous_status' => $previousStatus,
                'target_status' => $rolledBackRequest->status,
                'refund_entry_id' => $refundMeta['entry']?->id,
                'restored_active_days' => $refundMeta['restored_active_days'],
                'expired_forfeited_days' => $refundMeta['expired_forfeited_days'],
            ],
            $actor,
            (int) $rolledBackRequest->company_id
        );

        return $rolledBackRequest;
    }

    private function dispatchTier1ApprovedNotifications(LeaveRequest $leaveRequest, User $actor): void
    {
        try {
            $leaveRequest->loadMissing([
                'employee' => fn ($q) => $q->withoutGlobalScopes()->with(['user', 'manager']),
                'leaveType' => fn ($q) => $q->withoutGlobalScopes(),
            ]);

            $push = $this->webPushService ?? app(WebPushService::class);
            $applicantUser = $leaveRequest->employee?->user;
            $applicantName = $applicantUser?->name ?? 'Staf';
            $leaveTypeCode = $leaveRequest->leaveType?->code ?? 'LEAVE';
            $startStr = $leaveRequest->start_date instanceof CarbonInterface
                ? $leaveRequest->start_date->toDateString()
                : Carbon::parse($leaveRequest->start_date, 'Asia/Jakarta')->toDateString();
            $endStr = $leaveRequest->end_date instanceof CarbonInterface
                ? $leaveRequest->end_date->toDateString()
                : Carbon::parse($leaveRequest->end_date, 'Asia/Jakarta')->toDateString();
            $actionUrl = route('leave.index', [], false);
            $meta = [
                'leave_request_id' => $leaveRequest->id,
                'leave_request_uuid' => $leaveRequest->uuid,
                'tier' => 1,
            ];

            $adminIds = $push->resolveCompanyAdmins((int) $leaveRequest->company_id, $actor->id)
                ->pluck('id')
                ->all();
            if ($adminIds !== []) {
                SendWebPushNotificationJob::dispatch(
                    $adminIds,
                    'leave_tier1_approved',
                    __('pwa.notif_leave_tier1_admin_title'),
                    __('pwa.notif_leave_tier1_admin_body', [
                        'name' => $applicantName,
                        'type' => $leaveTypeCode,
                        'start' => $startStr,
                        'end' => $endStr,
                    ]),
                    $actionUrl,
                    $meta,
                    WebPushNotificationRegistry::MODULE_TEAM_APPROVALS
                );
            }

            if ($applicantUser !== null && $applicantUser->is_active && $applicantUser->id !== $actor->id) {
                SendWebPushNotificationJob::dispatch(
                    [$applicantUser->id],
                    'leave_tier1_approved',
                    __('pwa.notif_leave_tier1_staff_title'),
                    __('pwa.notif_leave_tier1_staff_body', [
                        'type' => $leaveTypeCode,
                        'start' => $startStr,
                        'end' => $endStr,
                    ]),
                    $actionUrl,
                    $meta,
                    WebPushNotificationRegistry::MODULE_PERSONAL_LEAVE
                );
            }
        } catch (Throwable $e) {
            Log::warning('Failed to dispatch Tier 1 leave approval notifications: '.$e->getMessage());
        }
    }

    private function dispatchTier2ApprovedNotification(LeaveRequest $leaveRequest): void
    {
        try {
            $leaveRequest->loadMissing([
                'employee' => fn ($q) => $q->withoutGlobalScopes()->with('user'),
                'leaveType' => fn ($q) => $q->withoutGlobalScopes(),
            ]);

            $applicantUser = $leaveRequest->employee?->user;
            if ($applicantUser === null || ! $applicantUser->is_active) {
                return;
            }

            $leaveTypeCode = $leaveRequest->leaveType?->code ?? 'LEAVE';
            $startStr = $leaveRequest->start_date instanceof CarbonInterface
                ? $leaveRequest->start_date->toDateString()
                : Carbon::parse($leaveRequest->start_date, 'Asia/Jakarta')->toDateString();
            $endStr = $leaveRequest->end_date instanceof CarbonInterface
                ? $leaveRequest->end_date->toDateString()
                : Carbon::parse($leaveRequest->end_date, 'Asia/Jakarta')->toDateString();
            $daysStr = (string) (int) $leaveRequest->total_days;

            SendWebPushNotificationJob::dispatch(
                [$applicantUser->id],
                'leave_approved',
                __('pwa.notif_leave_approved_title'),
                __('pwa.notif_leave_approved_body', [
                    'type' => $leaveTypeCode,
                    'start' => $startStr,
                    'end' => $endStr,
                    'days' => $daysStr,
                ]),
                route('leave.index', [], false),
                [
                    'leave_request_id' => $leaveRequest->id,
                    'leave_request_uuid' => $leaveRequest->uuid,
                    'tier' => 2,
                ],
                WebPushNotificationRegistry::MODULE_PERSONAL_LEAVE
            );
        } catch (Throwable $e) {
            Log::warning('Failed to dispatch Tier 2 leave approval notification: '.$e->getMessage());
        }
    }

    private function dispatchRejectedNotification(LeaveRequest $leaveRequest, string $reason): void
    {
        try {
            $leaveRequest->loadMissing([
                'employee' => fn ($q) => $q->withoutGlobalScopes()->with('user'),
                'leaveType' => fn ($q) => $q->withoutGlobalScopes(),
            ]);

            $applicantUser = $leaveRequest->employee?->user;
            if ($applicantUser === null || ! $applicantUser->is_active) {
                return;
            }

            $leaveTypeCode = $leaveRequest->leaveType?->code ?? 'LEAVE';
            $startStr = $leaveRequest->start_date instanceof CarbonInterface
                ? $leaveRequest->start_date->toDateString()
                : Carbon::parse($leaveRequest->start_date, 'Asia/Jakarta')->toDateString();
            $endStr = $leaveRequest->end_date instanceof CarbonInterface
                ? $leaveRequest->end_date->toDateString()
                : Carbon::parse($leaveRequest->end_date, 'Asia/Jakarta')->toDateString();

            SendWebPushNotificationJob::dispatch(
                [$applicantUser->id],
                'leave_rejected',
                __('pwa.notif_leave_rejected_title'),
                __('pwa.notif_leave_rejected_body', [
                    'type' => $leaveTypeCode,
                    'start' => $startStr,
                    'end' => $endStr,
                    'reason' => $reason,
                ]),
                route('leave.index', [], false),
                [
                    'leave_request_id' => $leaveRequest->id,
                    'leave_request_uuid' => $leaveRequest->uuid,
                ],
                WebPushNotificationRegistry::MODULE_PERSONAL_LEAVE
            );
        } catch (Throwable $e) {
            Log::warning('Failed to dispatch leave rejection notification: '.$e->getMessage());
        }
    }

    /**
     * Resolve an existing company OFF/LIBUR shift template or create a single fallback OFF shift.
     */
    private function resolveOrCreateOffShift(int $companyId): Shift
    {
        $offShift = Shift::withoutGlobalScopes()
            ->where('company_id', $companyId)
            ->whereNull('deleted_at')
            ->where(function ($query): void {
                $query->whereRaw('LOWER(code) IN (?, ?)', ['off', 'libur'])
                    ->orWhereRaw('LOWER(name) IN (?, ?, ?, ?)', ['off', 'libur', 'day off', 'hari libur']);
            })
            ->orderByRaw("CASE WHEN LOWER(code) = 'off' THEN 0 WHEN LOWER(code) = 'libur' THEN 1 ELSE 2 END")
            ->orderBy('id')
            ->first();

        if ($offShift !== null) {
            return $offShift;
        }

        return Shift::withoutGlobalScopes()->create([
            'company_id' => $companyId,
            'code' => 'OFF',
            'name' => 'Day Off',
            'start_time' => '00:00:00',
            'end_time' => '00:00:00',
            'cross_day' => false,
            'grace_period_minutes' => 0,
            'color_badge' => '#9CA3AF',
            'is_active' => true,
            'is_auto_assignable' => false,
        ]);
    }

    /**
     * Synchronize the employee's work schedules across the approved leave date range to OFF.
     */
    private function syncApprovedLeaveToRoster(LeaveRequest $leaveRequest, Employee $employee): void
    {
        $offShift = $this->resolveOrCreateOffShift((int) $leaveRequest->company_id);

        $start = Carbon::parse($leaveRequest->start_date, 'Asia/Jakarta')->startOfDay();
        $end = Carbon::parse($leaveRequest->end_date, 'Asia/Jakarta')->startOfDay();
        $leaveCode = $leaveRequest->leaveType?->code ?? 'LEAVE';
        $leaveName = $leaveRequest->leaveType?->name ?? $leaveCode;
        $cleanReason = trim(str_replace(["\r", "\n"], ' ', (string) $leaveRequest->reason));
        $structuredNotes = mb_substr("LEAVE:{$leaveCode}:{$leaveRequest->id}|{$leaveName}: {$cleanReason}", 0, 500);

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

                $meta = $ws->parseLeaveMetadata();
                $existingReqId = $meta['leave_request_id'] ?? null;
                if ($existingReqId !== null) {
                    return (int) $existingReqId !== (int) $leaveRequest->id;
                }

                if (preg_match('/^LEAVE:[^:|]+:(\d+)/', (string) $ws->notes, $matches) === 1) {
                    return (int) $matches[1] !== (int) $leaveRequest->id;
                }

                return true;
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
                $primary = $daySchedules->first();

                // Delete any secondary split-shift segments on the same date
                foreach ($daySchedules->slice(1) as $extraSegment) {
                    $extraSegment->delete();
                }

                $primary->update([
                    'shift_id' => $offShift->id,
                    'custom_start_time' => null,
                    'custom_end_time' => null,
                    'published_start_time' => null,
                    'published_end_time' => null,
                    'duty_tag_id' => null,
                    'status' => 'published',
                    'notes' => $structuredNotes,
                ]);
            } else {
                WorkSchedule::withoutGlobalScopes()->create([
                    'company_id' => $leaveRequest->company_id,
                    'employee_id' => $employee->id,
                    'shift_id' => $offShift->id,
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
    }

    /**
     * Remove locked LEAVE: schedules belonging strictly to the given leaveRequestId across its date range.
     */
    private function removeLeaveFromRoster(Employee $employee, string $startDateStr, string $endDateStr, int $leaveRequestId): void
    {
        WorkSchedule::withoutGlobalScopes()
            ->where('company_id', $employee->company_id)
            ->where('employee_id', $employee->id)
            ->whereDate('schedule_date', '>=', $startDateStr)
            ->whereDate('schedule_date', '<=', $endDateStr)
            ->where(function ($q) use ($leaveRequestId): void {
                $q->where('notes', 'like', "LEAVE:%:{$leaveRequestId}|%")
                    ->orWhere('notes', 'like', "LEAVE:%:{$leaveRequestId}:%")
                    ->orWhere('notes', 'like', "LEAVE:%:{$leaveRequestId}");
            })
            ->delete();
    }

    /**
     * Recalculate SPK SMART scores for any overlapping pending leave requests in the same department.
     */
    private function recalculateOverlappingPendingRequests(LeaveRequest $approvedRequest, Employee $employee): void
    {
        $startStr = Carbon::parse($approvedRequest->start_date, 'Asia/Jakarta')->toDateString();
        $endStr = Carbon::parse($approvedRequest->end_date, 'Asia/Jakarta')->toDateString();

        $this->smartDecisionService->recalculateOverlappingDepartmentRequests(
            $employee,
            $startStr,
            $endStr,
            (int) $approvedRequest->id
        );
    }

    /**
     * Prevent an approver from approving or rejecting their own leave request.
     *
     * @throws ValidationException
     */
    private function ensureNotManagerSelfApproval(LeaveRequest $leaveRequest, User $actor, bool $isHod = false): void
    {
        $isSelf = $actor->employee !== null && (int) $actor->employee->id === (int) $leaveRequest->employee_id;
        if ($isSelf && (! $actor->isAdminOrAbove() || ($isHod && ! $actor->isSuperAdmin()))) {
            throw ValidationException::withMessages([
                'status' => [__('leave.err_self_approval_forbidden')],
            ]);
        }
    }
}
