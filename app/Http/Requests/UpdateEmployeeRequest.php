<?php

namespace App\Http\Requests;

use App\Models\Employee;
use App\Models\Tag;
use App\Models\User;
use Closure;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class UpdateEmployeeRequest extends FormRequest
{
    /**
     * Determine if the user is authorized to make this request.
     */
    public function authorize(): bool
    {
        $user = $this->user();
        $employee = $this->route('employee');

        if (! $user || ! $user->is_active || ! ($employee instanceof Employee)) {
            return false;
        }

        return $user->can('update', $employee);
    }

    protected function prepareForValidation(): void
    {
        $updates = [];

        if (is_string($this->input('username'))) {
            $updates['username'] = trim($this->input('username'));
        }

        if (is_string($this->input('email'))) {
            $updates['email'] = trim($this->input('email'));
        }

        if ($updates !== []) {
            $this->merge($updates);
        }
    }

    /**
     * Get the validation rules that apply to the request.
     *
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        $user = $this->user();
        /** @var Employee $employee */
        $employee = $this->route('employee');
        $companyId = (int) $employee->company_id;
        $targetUserId = $employee->user_id;

        $allowedRoles = $user ? StoreEmployeeUserRequest::allowedRolesFor($user) : [];
        $emailRule = app()->runningUnitTests() && $this->filled('email')
            ? 'email:rfc'
            : 'email:rfc,dns';

        return [
            'name' => ['required', 'string', 'max:255'],
            'username' => [
                'required',
                'string',
                'max:100',
                'alpha_dash',
                Rule::unique('users', 'username')->ignore($targetUserId),
                function (string $attribute, mixed $value, Closure $fail) use ($targetUserId): void {
                    $normalized = mb_strtolower(trim((string) $value), 'UTF-8');
                    $exists = User::query()
                        ->when($targetUserId !== null, fn ($q) => $q->where('id', '!=', $targetUserId))
                        ->whereRaw('LOWER(username) = ?', [$normalized])
                        ->exists();

                    if ($exists) {
                        $fail(__('validation.unique', ['attribute' => 'username']));
                    }
                },
            ],
            'email' => [
                'required',
                'string',
                $emailRule,
                'max:255',
                Rule::unique('users', 'email')->ignore($targetUserId),
            ],
            'department_id' => [
                'required',
                'integer',
                Rule::exists('departments', 'id')->where(fn ($query) => $query->where('company_id', $companyId)),
                function (string $attribute, mixed $value, Closure $fail) use ($user): void {
                    if ($user && $user->isSupervisorOrManager()) {
                        $managerDepartmentId = $user->employee?->department_id;

                        if ($managerDepartmentId === null || (int) $value !== (int) $managerDepartmentId) {
                            $fail('Manager hanya dapat memperbarui staf pada departemennya sendiri.');
                        }
                    }
                },
            ],
            'position' => ['required', 'string', 'max:100'],
            'join_date' => ['nullable', 'date', 'date_format:Y-m-d'],
            'phone' => ['nullable', 'string', 'max:30'],
            'status' => ['nullable', 'string', Rule::in(['active', 'inactive', 'on_leave', 'resigned', 'suspended'])],
            'role' => [
                'required',
                'string',
                Rule::in(['user', 'admin_staff', 'manager', 'admin_hr', 'super_user']),
                Rule::in($allowedRoles),
            ],
            'manager_id' => [
                'nullable',
                'integer',
                Rule::exists('employees', 'id')->where(fn ($query) => $query->where('company_id', $companyId)->where('id', '!=', $employee->id)),
            ],
            'tags' => ['nullable', 'array'],
            'tags.*' => [
                'integer',
                Rule::exists('tags', 'id')->where(fn ($query) => $query->where('company_id', $companyId)),
                function (string $attribute, mixed $value, Closure $fail) use ($user, $companyId): void {
                    if ($user && ! $user->isAdminOrAbove()) {
                        $isRestrictedSystemTag = Tag::withoutGlobalScopes()
                            ->where('company_id', $companyId)
                            ->whereKey((int) $value)
                            ->restrictedSystem()
                            ->exists();

                        if ($isRestrictedSystemTag) {
                            $fail(__('staff.err_system_tag_forbidden'));
                        }
                    }
                },
            ],
            'password' => ['nullable', 'string', 'min:8'],
        ];
    }
}
