<?php

namespace App\Policies;

use App\Models\Shift;
use App\Models\User;

class ShiftPolicy
{
    /**
     * Determine whether the user can view any master shifts.
     */
    public function viewAny(User $user): bool
    {
        if (! $user->is_active) {
            return false;
        }

        return $user->isSuperAdmin() || $user->company_id !== null;
    }

    /**
     * Determine whether the user can create master shifts.
     */
    public function create(User $user): bool
    {
        if (! $user->is_active) {
            return false;
        }

        return $user->isSupervisorOrAbove()
            && ($user->isSuperAdmin() || $user->company_id !== null);
    }

    /**
     * Determine whether the user can update the master shift.
     */
    public function update(User $user, Shift $shift): bool
    {
        if (! $user->is_active || ! $user->isSupervisorOrAbove()) {
            return false;
        }

        return $this->matchesTenant($user, $shift);
    }

    /**
     * Determine whether the user can delete the master shift.
     * Strictly restricted to admin_hr, super_user, and super_admin.
     */
    public function delete(User $user, Shift $shift): bool
    {
        if (! $user->is_active) {
            return false;
        }

        if (! in_array($user->role, ['admin_hr', 'super_user', 'super_admin'], true)) {
            return false;
        }

        return $this->matchesTenant($user, $shift);
    }

    /**
     * Enforce tenant isolation for shift mutations.
     */
    private function matchesTenant(User $user, Shift $shift): bool
    {
        if ($user->isSuperAdmin()) {
            if (session()->has('active_company_id') && session('active_company_id') !== null) {
                return (int) $shift->company_id === (int) session('active_company_id');
            }

            return true;
        }

        return $user->company_id !== null && (int) $shift->company_id === (int) $user->company_id;
    }
}
