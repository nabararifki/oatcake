<?php

namespace App\Policies;

use App\Models\Employee;
use App\Models\LeaveType;
use App\Models\User;

class LeaveLedgerPolicy
{
    /**
     * Determine whether the user can execute a manual leave ledger adjustment (grant/deduct).
     * - super_admin, super_user, admin_hr: full access within active tenant across all quota leave types (including AL).
     * - manager, admin_staff: allowed ONLY for non-AL quota leave types (e.g., DP, EO) on employees
     *   in the same department & company whose role rank is <= the actor's role rank (User::ROLE_RANKS).
     * - user: forbidden.
     */
    public function adjust(User $user, ?Employee $targetEmployee = null, LeaveType|string|null $leaveType = null): bool
    {
        if (! $user->is_active) {
            return false;
        }

        if ($targetEmployee !== null && ! $this->isSameEmployeeTenant($user, $targetEmployee)) {
            return false;
        }

        if ($user->isAdminOrAbove()) {
            return true;
        }

        if ($user->isSupervisorOrManager()) {
            if ($leaveType !== null) {
                $code = $leaveType instanceof LeaveType
                    ? strtoupper(trim((string) $leaveType->code))
                    : strtoupper(trim((string) $leaveType));

                if ($code === 'AL') {
                    return false;
                }
            }

            $user->loadMissing('employee');
            $actorEmployee = $user->employee;

            if ($actorEmployee === null || $actorEmployee->department_id === null) {
                return false;
            }

            if ($targetEmployee === null) {
                return true;
            }

            if ($targetEmployee->department_id === null || (int) $actorEmployee->department_id !== (int) $targetEmployee->department_id) {
                return false;
            }

            $targetEmployee->loadMissing('user');
            $actorRank = $user->roleRank();
            $targetRank = User::rankForRole($targetEmployee->user?->role ?? 'user');

            return $actorRank >= $targetRank;
        }

        return false;
    }

    /**
     * Verify strict multi-tenant isolation for a target employee record.
     */
    private function isSameEmployeeTenant(User $user, Employee $employee): bool
    {
        if ($user->isSuperAdmin()) {
            if (session()->has('active_company_id') && session('active_company_id') !== null) {
                return (int) $employee->company_id === (int) session('active_company_id');
            }

            return true;
        }

        return $user->company_id !== null
            && (int) $user->company_id === (int) $employee->company_id;
    }
}
