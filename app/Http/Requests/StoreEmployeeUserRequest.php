<?php

namespace App\Http\Requests;

use App\Models\Company;
use App\Models\Tag;
use App\Models\User;
use Closure;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class StoreEmployeeUserRequest extends FormRequest
{
    /**
     * Determine if the user is authorized to make this request.
     */
    public function authorize(): bool
    {
        $user = $this->user();

        if (! $user || ! $user->is_active) {
            return false;
        }

        return in_array($user->role, ['admin_staff', 'manager', 'admin_hr', 'super_user', 'super_admin'], true);
    }

    /**
     * Resolve the target tenant company_id for the current actor.
     */
    public function resolveCompanyId(): ?int
    {
        $user = $this->user();

        if (! $user) {
            return null;
        }

        if ($user->company_id !== null) {
            return (int) $user->company_id;
        }

        if ($user->isSuperAdmin()) {
            $companyId = $this->input('company_id')
                ?? session('active_company_id')
                ?? Company::where('is_active', true)->value('id')
                ?? Company::value('id');

            return $companyId !== null ? (int) $companyId : null;
        }

        return null;
    }

    /**
     * Get the roles that the given actor is allowed to provision.
     *
     * @return list<string>
     */
    public static function allowedRolesFor(User $currentUser): array
    {
        if (! in_array($currentUser->role, ['admin_staff', 'manager', 'admin_hr', 'super_user', 'super_admin'], true)) {
            return [];
        }

        if ($currentUser->isAdminStaff()) {
            return ['user', 'admin_staff'];
        }

        $allowedRoles = ['user', 'admin_staff', 'manager'];
        if ($currentUser->isSuperAdmin() || $currentUser->isSuperUser()) {
            $allowedRoles = array_merge($allowedRoles, ['admin_hr', 'super_user']);
        } elseif ($currentUser->isAdminHr()) {
            $allowedRoles[] = 'admin_hr';
        }

        return $allowedRoles;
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
        $companyId = $this->resolveCompanyId();
        $allowedRoles = $user ? self::allowedRolesFor($user) : [];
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
                Rule::unique('users', 'username'),
                function (string $attribute, mixed $value, Closure $fail): void {
                    $normalized = mb_strtolower(trim((string) $value), 'UTF-8');
                    $exists = User::query()
                        ->whereRaw('LOWER(username) = ?', [$normalized])
                        ->exists();

                    if ($exists) {
                        $fail(__('validation.unique', ['attribute' => 'username']));
                    }
                },
            ],
            'email' => ['required', 'string', $emailRule, 'max:255', 'unique:users,email'],
            'department_id' => [
                'required',
                'integer',
                Rule::exists('departments', 'id')->where(fn ($query) => $query->where('company_id', $companyId)),
                function (string $attribute, mixed $value, Closure $fail) use ($user): void {
                    if ($user && $user->isSupervisorOrManager()) {
                        $managerDepartmentId = $user->employee?->department_id;

                        if ($managerDepartmentId === null || (int) $value !== (int) $managerDepartmentId) {
                            $fail('Manager hanya dapat mendaftarkan staf untuk departemennya sendiri.');
                        }
                    }
                },
            ],
            'position' => ['required', 'string', 'max:100'],
            'join_date' => ['required', 'date', 'date_format:Y-m-d'],
            'phone' => ['nullable', 'string', 'max:30'],
            'role' => [
                'required',
                'string',
                Rule::in(['user', 'admin_staff', 'manager', 'admin_hr', 'super_user']),
                Rule::in($allowedRoles),
            ],
            'manager_id' => [
                'nullable',
                'integer',
                Rule::exists('employees', 'id')->where(fn ($query) => $query->where('company_id', $companyId)),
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

    /**
     * Get custom messages for validator errors.
     *
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'department_id.exists' => 'Departemen tidak valid atau bukan milik perusahaan Anda.',
            'manager_id.exists' => 'Atasan langsung tidak valid atau bukan milik perusahaan Anda.',
            'tags.*.exists' => 'Tag tidak valid atau bukan milik perusahaan Anda.',
            'role.in' => 'Anda tidak memiliki wewenang untuk menetapkan role tersebut.',
        ];
    }
}
