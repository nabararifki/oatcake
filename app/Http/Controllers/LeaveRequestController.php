<?php

namespace App\Http\Controllers;

use App\Models\Company;
use App\Models\CompanyLeaveTypeSetting;
use App\Models\Department;
use App\Models\Employee;
use App\Models\LeaveLedgerEntry;
use App\Models\LeaveRequest;
use App\Models\LeaveRequestApproval;
use App\Models\LeaveType;
use App\Models\Tag;
use App\Models\User;
use App\Services\AuditTrailService;
use App\Services\LeaveApprovalService;
use App\Services\LeaveLedgerService;
use App\Services\LeaveRequestService;
use App\Services\SmartDecisionService;
use Carbon\Carbon;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;
use InvalidArgumentException;
use RuntimeException;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

class LeaveRequestController extends Controller
{
    public function __construct(
        private readonly LeaveRequestService $leaveRequestService,
        private readonly SmartDecisionService $smartDecisionService,
        private readonly LeaveApprovalService $leaveApprovalService,
        private readonly LeaveLedgerService $leaveLedgerService
    ) {}

    /**
     * Display the self-service leave request & history console with RBAC scoping.
     */
    public function index(Request $request): View
    {
        Gate::authorize('viewAny', LeaveRequest::class);

        $user = $request->user();
        $user->loadMissing([
            'company',
            'employee' => fn ($q) => $q->withoutGlobalScopes()->with([
                'department' => fn ($dq) => $dq->withoutGlobalScopes(),
                'company',
            ]),
        ]);
        $employee = $user->employee;

        $company = $employee?->company
            ?? $user->company
            ?? ($user->isSuperAdmin() && session('active_company_id')
                ? Company::find(session('active_company_id'))
                : Company::first());

        $leaveTypes = LeaveType::withoutGlobalScopes()
            ->with(['companySettings' => function ($sq) use ($company): void {
                $sq->withoutGlobalScopes();
                if ($company !== null) {
                    $sq->where('company_id', $company->id);
                }
            }])
            ->where('is_active', true)
            ->where(function ($q) use ($company): void {
                $q->whereNull('company_id');
                if ($company !== null) {
                    $q->orWhere('company_id', $company->id);
                }
            })
            ->orderBy('id')
            ->get()
            ->unique('code')
            ->values();

        // Ensure standard system leave types are available if not yet seeded
        $existingCodes = $leaveTypes->pluck('code')->all();
        $provisionedNewType = false;
        foreach (array_keys(LeaveType::STANDARD_TYPES) as $stdCode) {
            if (! in_array($stdCode, $existingCodes, true)) {
                LeaveType::findByCode($stdCode, $company?->id);
                $provisionedNewType = true;
            }
        }
        if ($provisionedNewType) {
            $leaveTypes = LeaveType::withoutGlobalScopes()
                ->with(['companySettings' => function ($sq) use ($company): void {
                    $sq->withoutGlobalScopes();
                    if ($company !== null) {
                        $sq->where('company_id', $company->id);
                    }
                }])
                ->where('is_active', true)
                ->where(function ($q) use ($company): void {
                    $q->whereNull('company_id');
                    if ($company !== null) {
                        $q->orWhere('company_id', $company->id);
                    }
                })
                ->orderBy('id')
                ->get()
                ->unique('code')
                ->values();
        }

        $quotaLeaveTypes = $leaveTypes->where('requires_quota', true)->values();
        $quotaTypeIds = $quotaLeaveTypes->pluck('id')->all();

        $ledgerBalancesByType = [];
        $reservedByType = [];

        if ($employee !== null && $quotaTypeIds !== []) {
            $ledgerBalancesByType = $this->leaveLedgerService->getActiveBalancesByLeaveType($employee, $quotaTypeIds);

            $reservedByType = LeaveRequest::withoutGlobalScopes()
                ->where('company_id', $employee->company_id)
                ->where('employee_id', $employee->id)
                ->whereIn('leave_type_id', $quotaTypeIds)
                ->whereIn('status', [LeaveRequest::STATUS_PENDING_MANAGER, LeaveRequest::STATUS_PENDING_HR])
                ->selectRaw('leave_type_id, COALESCE(SUM(total_days), 0) as reserved_sum')
                ->groupBy('leave_type_id')
                ->pluck('reserved_sum', 'leave_type_id')
                ->all();
        }

        $badgeClassMap = [
            'AL' => 'bg-brand/10 text-brand border-brand/20',
            'DP' => 'bg-purple-500/10 text-purple-700 dark:text-purple-300 border-purple-500/20',
            'EO' => 'bg-sky-500/10 text-sky-700 dark:text-sky-300 border-sky-500/20',
        ];
        $titleKeyMap = [
            'AL' => 'leave.card_al_title',
            'DP' => 'leave.card_dp_title',
            'EO' => 'leave.card_eo_title',
        ];

        $balanceCards = [];
        $quotasByCode = [];
        foreach ($quotaLeaveTypes as $lt) {
            $ledgerBal = LeaveLedgerService::normalizeBalanceNumber((float) ($ledgerBalancesByType[$lt->id] ?? 0));
            $reserved = LeaveLedgerService::normalizeBalanceNumber((float) ($reservedByType[$lt->id] ?? 0));
            $available = LeaveLedgerService::normalizeBalanceNumber((float) $ledgerBal - (float) $reserved);

            $cardQuota = [
                'ledger_balance' => $ledgerBal,
                'reserved_days' => $reserved,
                'available_balance' => $available,
            ];
            $quotasByCode[$lt->code] = $cardQuota;

            $balanceCards[] = [
                'id' => $lt->id,
                'uuid' => $lt->uuid,
                'code' => $lt->code,
                'title' => isset($titleKeyMap[$lt->code]) ? __($titleKeyMap[$lt->code]) : $lt->name,
                'badge_class' => $badgeClassMap[$lt->code] ?? 'bg-emerald-500/10 text-emerald-700 dark:text-emerald-300 border-emerald-500/20',
                'ledger_balance' => $ledgerBal,
                'reserved_days' => $reserved,
                'available_balance' => $available,
                'breakdown_url' => route('leaves.balance-breakdown', $lt),
            ];
        }

        $alQuota = $quotasByCode['AL'] ?? ['ledger_balance' => 0, 'reserved_days' => 0, 'available_balance' => 0];
        $dpQuota = $quotasByCode['DP'] ?? ['ledger_balance' => 0, 'reserved_days' => 0, 'available_balance' => 0];
        $eoQuota = $quotasByCode['EO'] ?? ['ledger_balance' => 0, 'reserved_days' => 0, 'available_balance' => 0];

        $isAdminTier = $user->isAdminOrAbove();
        $isManagerTier = $user->isSupervisorOrManager();
        $hasViewAllLeaves = ! $isAdminTier
            && $employee !== null
            && $employee->hasTag(Tag::SYSTEM_CODE_VIEW_ALL_LEAVES);
        $canFilterDepartment = $isAdminTier || $hasViewAllLeaves;
        $canSearchStaff = $isAdminTier || $isManagerTier || $hasViewAllLeaves;
        $showEmployeeColumn = $isAdminTier || $isManagerTier || $hasViewAllLeaves;
        $canManageSmartWeights = $isAdminTier || $user->isManager();
        $canManageLeaveTypeSettings = $isAdminTier;

        $departments = collect();
        if ($canFilterDepartment && $company !== null) {
            $departments = Department::withoutGlobalScopes()
                ->where('company_id', $company->id)
                ->orderBy('code')
                ->get();
        } elseif ($isManagerTier && $employee?->department) {
            $departments = collect([$employee->department]);
        }
        $departmentsById = $departments->keyBy('id');

        $weightDepartments = $isAdminTier
            ? $departments
            : ($canManageSmartWeights && $employee?->department ? collect([$employee->department]) : collect());

        $smartWeightsByDept = [];
        $weightsByDeptId = null;
        if ($canManageSmartWeights && $weightDepartments->isNotEmpty()) {
            $weightsByDeptId = $this->smartDecisionService->getOrCreateWeightsForDepartments($weightDepartments);
            foreach ($weightDepartments as $dept) {
                $weights = $weightsByDeptId[$dept->id] ?? collect();
                $smartWeightsByDept[$dept->id] = $weights->mapWithKeys(fn ($w) => [
                    $w->criteria_code => [
                        'raw_weight' => (int) $w->raw_weight,
                        'normalized_weight' => (float) $w->normalized_weight,
                    ],
                ])->all();
            }
        }

        // Scoped employees list for the Leave Ledger Viewer & HR Adjustment Console
        $ledgerEmployees = collect();
        $activeIdsByDept = null;
        if (($isAdminTier || $hasViewAllLeaves) && $company !== null) {
            $ledgerEmployees = Employee::withoutGlobalScopes()
                ->leftJoin('users', 'users.id', '=', 'employees.user_id')
                ->where('employees.company_id', $company->id)
                ->where('employees.status', 'active')
                ->select([
                    'employees.*',
                    'users.name as joined_user_name',
                    'users.role as joined_user_role',
                ])
                ->selectRaw("EXISTS (SELECT 1 FROM employee_tags INNER JOIN tags ON tags.id = employee_tags.tag_id WHERE employee_tags.employee_id = employees.id AND (UPPER(tags.code) = 'HOD' OR UPPER(tags.name) = 'HOD')) as has_hod_tag")
                ->orderBy('employees.department_id')
                ->orderBy('employees.id')
                ->get()
                ->each(function (Employee $emp) use ($departmentsById): void {
                    $emp->setRelation('department', $departmentsById->get($emp->department_id));
                    if ($emp->user_id !== null) {
                        $hydratedUser = (new \App\Models\User())->forceFill([
                            'id' => (int) $emp->user_id,
                            'name' => $emp->getAttribute('joined_user_name'),
                            'role' => $emp->getAttribute('joined_user_role'),
                        ]);
                        $hydratedUser->exists = true;
                        $emp->setRelation('user', $hydratedUser);
                    }
                });

            $activeIdsByDept = [];
            foreach ($departmentsById->keys() as $deptIdKey) {
                $activeIdsByDept[(int) $deptIdKey] = [];
            }
            foreach ($ledgerEmployees as $emp) {
                if ($emp->department_id !== null) {
                    $activeIdsByDept[(int) $emp->department_id][] = (int) $emp->id;
                }
            }
        } elseif ($isManagerTier && $employee !== null) {
            $actorRank = $user->roleRank();

            $ledgerEmployees = Employee::withoutGlobalScopes()
                ->with([
                    'user' => fn ($uq) => $uq->withoutGlobalScopes(),
                    'department' => fn ($dq) => $dq->withoutGlobalScopes(),
                    'tags' => fn ($tq) => $tq->withoutGlobalScopes(),
                ])
                ->where('company_id', $employee->company_id)
                ->where('status', 'active')
                ->where(function ($q) use ($employee): void {
                    $q->where('manager_id', $employee->id)
                        ->orWhere('id', $employee->id);
                    if ($employee->department_id !== null) {
                        $q->orWhere('department_id', $employee->department_id);
                    }
                })
                ->orderBy('id')
                ->get()
                ->filter(function (Employee $emp) use ($employee, $actorRank): bool {
                    if ((int) $emp->manager_id === (int) $employee->id || (int) $emp->id === (int) $employee->id) {
                        return true;
                    }

                    return User::rankForRole($emp->user?->role ?? 'user') <= $actorRank;
                })
                ->values();
        } elseif ($employee !== null) {
            $employee->loadMissing([
                'user',
                'department',
                'tags' => fn ($tq) => $tq->withoutGlobalScopes(),
            ]);
            $ledgerEmployees = collect([$employee]);
        }

        $query = LeaveRequest::withoutGlobalScopes()
            ->select('leave_requests.*')
            ->addSelect([
                'latest_approval_action' => LeaveRequestApproval::withoutGlobalScopes()
                    ->select('action')
                    ->whereColumn('leave_request_id', 'leave_requests.id')
                    ->orderByDesc('acted_at')
                    ->orderByDesc('id')
                    ->limit(1),
                'latest_approval_notes' => LeaveRequestApproval::withoutGlobalScopes()
                    ->select('notes')
                    ->whereColumn('leave_request_id', 'leave_requests.id')
                    ->orderByDesc('acted_at')
                    ->orderByDesc('id')
                    ->limit(1),
            ])
            ->with([
                'managerApprover',
                'hrApprover',
                'rejector',
            ]);

        if ($isAdminTier || $hasViewAllLeaves) {
            if ($company !== null) {
                $query->where('company_id', $company->id);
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
            $query->where('company_id', $employee->company_id)
                ->where('employee_id', $employee->id);
        } else {
            $query->whereRaw('1 = 0');
        }

        $filterStatus = (string) $request->input('status', 'all');
        if ($filterStatus !== 'all' && in_array($filterStatus, LeaveRequest::STATUSES, true)) {
            $query->where('status', $filterStatus);
        }

        $filterLeaveTypeId = (string) $request->input('leave_type_id', '');
        if ($filterLeaveTypeId !== '' && is_numeric($filterLeaveTypeId)) {
            $query->where('leave_type_id', (int) $filterLeaveTypeId);
        }

        $filterDateFrom = (string) $request->input('date_from', '');
        if ($filterDateFrom !== '') {
            $query->whereDate('start_date', '>=', $filterDateFrom);
        }

        $filterDateTo = (string) $request->input('date_to', '');
        if ($filterDateTo !== '') {
            $query->whereDate('end_date', '<=', $filterDateTo);
        }

        // Staff Name / Position Search (strict ZERO NIK)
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

        $leaveRequests = $query
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->paginate(20)
            ->withQueryString();

        $leaveTypesById = $leaveTypes->keyBy('id');
        $ledgerEmployeesById = $ledgerEmployees->keyBy('id');

        $missingEmployeeIds = [];
        $missingLeaveTypeIds = [];
        foreach ($leaveRequests as $lr) {
            if ($leaveTypesById->has($lr->leave_type_id)) {
                $lr->setRelation('leaveType', $leaveTypesById->get($lr->leave_type_id));
            } else {
                $missingLeaveTypeIds[] = $lr->leave_type_id;
            }

            if ($ledgerEmployeesById->has($lr->employee_id)) {
                $lr->setRelation('employee', $ledgerEmployeesById->get($lr->employee_id));
            } else {
                $missingEmployeeIds[] = $lr->employee_id;
            }
        }

        if ($missingLeaveTypeIds !== []) {
            $extraTypes = LeaveType::withoutGlobalScopes()->whereIn('id', array_unique($missingLeaveTypeIds))->get()->keyBy('id');
            foreach ($leaveRequests as $lr) {
                if (! $lr->relationLoaded('leaveType')) {
                    $lr->setRelation('leaveType', $extraTypes->get($lr->leave_type_id));
                }
            }
        }

        if ($missingEmployeeIds !== []) {
            $extraEmps = Employee::withoutGlobalScopes()
                ->with([
                    'user',
                    'department' => fn ($dq) => $dq->withoutGlobalScopes(),
                    'tags' => fn ($tq) => $tq->withoutGlobalScopes(),
                ])
                ->whereIn('id', array_unique($missingEmployeeIds))
                ->get()
                ->keyBy('id');
            foreach ($leaveRequests as $lr) {
                if (! $lr->relationLoaded('employee')) {
                    $lr->setRelation('employee', $extraEmps->get($lr->employee_id));
                }
            }
        }

        $liveSmartMetrics = $showEmployeeColumn
            ? $this->smartDecisionService->calculateBatchRealtimeMetrics(
                $leaveRequests->getCollection(),
                false,
                $weightsByDeptId,
                $activeIdsByDept
            )
            : [];

        $canDebugSmart = $user->can('debugSmartEngine', LeaveRequest::class);
        $activeStaffCountByDept = $canDebugSmart
            ? $ledgerEmployees->groupBy('department_id')->map->count()->all()
            : [];

        $debugDepartmentsList = $canDebugSmart
            ? $departments->map(fn (Department $dept): array => [
                'id' => $dept->id,
                'code' => $dept->code,
                'name' => $dept->name,
                'min_staff_per_shift' => max(1, (int) ($dept->min_staff_per_shift ?? 1)),
                'total_department_staff' => max(1, (int) ($activeStaffCountByDept[$dept->id] ?? 1)),
            ])->values()->all()
            : [];

        $debugRequestsList = $canDebugSmart
            ? $leaveRequests->map(function (LeaveRequest $r) use ($activeStaffCountByDept, $liveSmartMetrics): array {
                $deptId = $r->employee?->department_id;
                $dept = $r->employee?->department;
                $liveScore = $liveSmartMetrics[$r->id]['smart_score'] ?? ($r->smart_score !== null ? (float) $r->smart_score : null);

                return [
                    'id' => $r->id,
                    'employee_name' => $r->employee?->user?->name ?? 'Karyawan',
                    'department_id' => $deptId,
                    'department_code' => $dept?->code ?? '-',
                    'department_name' => $dept?->name ?? '-',
                    'min_staff_per_shift' => max(1, (int) ($dept?->min_staff_per_shift ?? 2)),
                    'total_department_staff' => max(1, (int) ($activeStaffCountByDept[$deptId] ?? 1)),
                    'leave_type_code' => $r->leaveType?->code ?? '-',
                    'start_date' => $r->start_date?->toDateString(),
                    'total_days' => (int) $r->total_days,
                    'status' => $r->status,
                    'smart_score' => $liveScore,
                ];
            })->values()->all()
            : [];

        $canAdjustLedger = $user->can('adjust', LeaveLedgerEntry::class);
        $adjustableLeaveTypes = $quotaLeaveTypes
            ->filter(fn (LeaveType $lt): bool => $user->can('adjust', [LeaveLedgerEntry::class, null, $lt]))
            ->values();

        return view('leave.index', [
            'currentCompany' => $company,
            'employee' => $employee,
            'leaveTypes' => $leaveTypes,
            'quotaLeaveTypes' => $quotaLeaveTypes,
            'adjustableLeaveTypes' => $adjustableLeaveTypes,
            'balanceCards' => $balanceCards,
            'ledgerEmployees' => $ledgerEmployees,
            'alQuota' => $alQuota,
            'dpQuota' => $dpQuota,
            'eoQuota' => $eoQuota,
            'leaveRequests' => $leaveRequests,
            'liveSmartMetrics' => $liveSmartMetrics,
            'departments' => $departments,
            'weightDepartments' => $weightDepartments,
            'canFilterDepartment' => $canFilterDepartment,
            'canSearchStaff' => $canSearchStaff,
            'showEmployeeColumn' => $showEmployeeColumn,
            'isManagerTier' => $isManagerTier,
            'isAdminTier' => $isAdminTier,
            'canAdjustLedger' => $canAdjustLedger,
            'canManageSmartWeights' => $canManageSmartWeights,
            'canManageLeaveTypeSettings' => $canManageLeaveTypeSettings,
            'canDebugSmart' => $canDebugSmart,
            'debugDepartmentsList' => $debugDepartmentsList,
            'debugRequestsList' => $debugRequestsList,
            'smartWeightsByDept' => $smartWeightsByDept,
            'criteriaDefinitions' => SmartDecisionService::CRITERIA_DEFINITIONS,
            'filterStatus' => $filterStatus,
            'filterLeaveTypeId' => $filterLeaveTypeId,
            'filterDepartmentId' => $canFilterDepartment ? $request->input('department_id', '') : ($employee?->department_id ?? ''),
            'filterDateFrom' => $filterDateFrom,
            'filterDateTo' => $filterDateTo,
            'filterSearch' => $filterSearch,
        ]);
    }

    /**
     * Calculate effective working days between start_date and end_date based on the employee's published roster.
     */
    public function calculateDays(Request $request): JsonResponse
    {
        $employee = $request->user()?->employee;
        if ($employee === null) {
            return response()->json([
                'success' => false,
                'message' => __('leave.err_no_employee_profile'),
            ], 403);
        }

        $validated = $request->validate([
            'start_date' => ['required', 'date'],
            'end_date' => ['required', 'date', 'after_or_equal:start_date'],
        ]);

        $calculation = $this->leaveRequestService->calculateEffectiveDays(
            $employee,
            $validated['start_date'],
            $validated['end_date']
        );

        return response()->json(array_merge(
            [
                'success' => true,
                'data' => $calculation,
            ],
            $calculation
        ));
    }

    /**
     * Validate and store a new leave request.
     */
    public function store(Request $request): JsonResponse|RedirectResponse
    {
        Gate::authorize('create', LeaveRequest::class);

        $user = $request->user();
        $employee = $user->employee;

        $validated = $request->validate([
            'leave_type_id' => ['nullable'],
            'leave_type_code' => ['nullable', 'string', 'max:20'],
            'leave_type' => ['nullable', 'string', 'max:20'],
            'start_date' => ['required', 'date'],
            'end_date' => ['required', 'date', 'after_or_equal:start_date'],
            'reason' => ['required', 'string', 'min:3', 'max:1000'],
            'attachment' => ['nullable', 'file', 'max:25600'],
        ]);

        $leaveRequest = $this->leaveRequestService->submitRequest(
            $employee,
            $validated,
            $request->file('attachment'),
            $user
        );

        $leaveRequest->loadMissing('leaveType');

        if ($request->expectsJson()) {
            return response()->json([
                'success' => true,
                'message' => __('leave.msg_submit_success'),
                'data' => [
                    'id' => $leaveRequest->id,
                    'uuid' => $leaveRequest->uuid,
                    'leave_type_id' => $leaveRequest->leave_type_id,
                    'leave_type_code' => $leaveRequest->leaveType?->code,
                    'start_date' => $leaveRequest->start_date?->toDateString(),
                    'end_date' => $leaveRequest->end_date?->toDateString(),
                    'total_days' => (int) $leaveRequest->total_days,
                    'status' => $leaveRequest->status,
                    'smart_score' => $leaveRequest->smart_score !== null ? (float) $leaveRequest->smart_score : null,
                    'smart_metrics' => $leaveRequest->smart_metrics,
                    'attachment_path' => $leaveRequest->attachment_path,
                ],
            ], 201);
        }

        return redirect()->route('leave.index')->with('success', __('leave.msg_submit_success'));
    }

    /**
     * Update an existing pending or approved leave request (applicant owner only).
     */
    public function update(Request $request, LeaveRequest $leaveRequest): JsonResponse|RedirectResponse
    {
        Gate::authorize('updateOwnership', $leaveRequest);

        $validated = $request->validate([
            'leave_type_id' => ['nullable'],
            'leave_type_code' => ['nullable', 'string', 'max:20'],
            'leave_type' => ['nullable', 'string', 'max:20'],
            'start_date' => ['required', 'date'],
            'end_date' => ['required', 'date', 'after_or_equal:start_date'],
            'reason' => ['required', 'string', 'min:3', 'max:1000'],
            'attachment' => ['nullable', 'file', 'max:25600'],
        ]);

        $updated = $this->leaveRequestService->updateRequest(
            $leaveRequest,
            $validated,
            $request->file('attachment'),
            $request->user()
        );

        $updated->loadMissing('leaveType');

        if ($request->expectsJson()) {
            return response()->json([
                'status' => 'ok',
                'success' => true,
                'message' => __('leave.msg_update_success'),
                'data' => [
                    'id' => $updated->id,
                    'uuid' => $updated->uuid,
                    'leave_type_id' => $updated->leave_type_id,
                    'leave_type_code' => $updated->leaveType?->code,
                    'start_date' => $updated->start_date?->toDateString(),
                    'end_date' => $updated->end_date?->toDateString(),
                    'total_days' => (int) $updated->total_days,
                    'reason' => $updated->reason,
                    'status' => $updated->status,
                    'ledger_entry_id' => $updated->ledger_entry_id,
                    'smart_score' => $updated->smart_score !== null ? (float) $updated->smart_score : null,
                    'smart_metrics' => $updated->smart_metrics,
                    'attachment_path' => $updated->attachment_path,
                ],
            ]);
        }

        return redirect()->route('leave.index')->with('success', __('leave.msg_update_success'));
    }

    /**
     * Cancel a pending or approved leave request, refunding debited quota and releasing roster lock if approved.
     */
    public function cancel(Request $request, LeaveRequest $leaveRequest): JsonResponse|RedirectResponse
    {
        Gate::authorize('cancelOwnership', $leaveRequest);

        $validated = $request->validate([
            'cancellation_reason' => ['nullable', 'string', 'max:500'],
        ]);

        $updated = $this->leaveRequestService->cancelRequest(
            $leaveRequest,
            $validated['cancellation_reason'] ?? null,
            $request->user()
        );

        if ($request->expectsJson()) {
            return response()->json([
                'status' => 'ok',
                'success' => true,
                'message' => __('leave.msg_cancel_success'),
                'data' => [
                    'id' => $updated->id,
                    'uuid' => $updated->uuid,
                    'status' => $updated->status,
                    'ledger_entry_id' => $updated->ledger_entry_id,
                    'cancelled_at' => $updated->cancelled_at?->timezone('Asia/Jakarta')->toIso8601String(),
                    'cancellation_reason' => $updated->cancellation_reason,
                ],
            ]);
        }

        return redirect()->route('leave.index')->with('success', __('leave.msg_cancel_success'));
    }

    /**
     * Tier 1 Approval (Manager / Direct Superior -> pending_hr; or legacy in-flight HOD completion).
     */
    public function approveTier1(Request $request, LeaveRequest $leaveRequest): JsonResponse|RedirectResponse
    {
        $leaveRequest->loadMissing([
            'employee' => fn ($q) => $q->withoutGlobalScopes()->with(['tags' => fn ($tq) => $tq->withoutGlobalScopes()]),
        ]);

        Gate::authorize('approveTier1', $leaveRequest);

        $validated = $request->validate([
            'notes' => ['nullable', 'string', 'max:500'],
        ]);

        $updated = $this->leaveApprovalService->approveTier1(
            $leaveRequest,
            $request->user(),
            $validated['notes'] ?? null
        );
        $msg = $updated->status === LeaveRequest::STATUS_APPROVED
            ? __('leave.msg_tier2_approved')
            : __('leave.msg_tier1_approved');

        if ($request->expectsJson()) {
            return response()->json([
                'status' => 'ok',
                'success' => true,
                'message' => $msg,
                'data' => [
                    'id' => $updated->id,
                    'uuid' => $updated->uuid,
                    'status' => $updated->status,
                    'manager_approved_by' => $updated->manager_approved_by,
                    'manager_approved_at' => $updated->manager_approved_at?->timezone('Asia/Jakarta')->toIso8601String(),
                    'hr_approved_by' => $updated->hr_approved_by,
                    'hr_approved_at' => $updated->hr_approved_at?->timezone('Asia/Jakarta')->toIso8601String(),
                ],
            ]);
        }

        return redirect()->route('leave.index')->with('success', $msg);
    }

    /**
     * Tier 2 Final Approval (HR/Admin -> approved).
     */
    public function approveTier2(Request $request, LeaveRequest $leaveRequest): JsonResponse|RedirectResponse
    {
        $leaveRequest->loadMissing([
            'employee' => fn ($q) => $q->withoutGlobalScopes()->with(['tags' => fn ($tq) => $tq->withoutGlobalScopes()]),
        ]);

        Gate::authorize('approveTier2', $leaveRequest);

        $validated = $request->validate([
            'notes' => ['nullable', 'string', 'max:500'],
        ]);

        $updated = $this->leaveApprovalService->approveTier2(
            $leaveRequest,
            $request->user(),
            $validated['notes'] ?? null
        );
        $msg = __('leave.msg_tier2_approved');

        if ($request->expectsJson()) {
            return response()->json([
                'status' => 'ok',
                'success' => true,
                'message' => $msg,
                'data' => [
                    'id' => $updated->id,
                    'uuid' => $updated->uuid,
                    'status' => $updated->status,
                    'ledger_entry_id' => $updated->ledger_entry_id,
                    'manager_approved_by' => $updated->manager_approved_by,
                    'manager_approved_at' => $updated->manager_approved_at?->timezone('Asia/Jakarta')->toIso8601String(),
                    'hr_approved_by' => $updated->hr_approved_by,
                    'hr_approved_at' => $updated->hr_approved_at?->timezone('Asia/Jakarta')->toIso8601String(),
                ],
            ]);
        }

        return redirect()->route('leave.index')->with('success', $msg);
    }

    /**
     * Reject a pending leave request (Tier 1 or Tier 2) with mandatory reason.
     */
    public function reject(Request $request, LeaveRequest $leaveRequest): JsonResponse|RedirectResponse
    {
        $leaveRequest->loadMissing([
            'employee' => fn ($q) => $q->withoutGlobalScopes()->with(['tags' => fn ($tq) => $tq->withoutGlobalScopes()]),
        ]);

        Gate::authorize('reject', $leaveRequest);

        if (! $request->filled('reason') && $request->filled('rejection_reason')) {
            $request->merge(['reason' => $request->input('rejection_reason')]);
        }

        $validated = $request->validate([
            'reason' => ['required', 'string', 'min:5', 'max:500'],
        ]);

        $updated = $this->leaveApprovalService->reject(
            $leaveRequest,
            $request->user(),
            $validated['reason']
        );

        if ($request->expectsJson()) {
            return response()->json([
                'status' => 'ok',
                'success' => true,
                'message' => __('leave.msg_rejected'),
                'data' => [
                    'id' => $updated->id,
                    'uuid' => $updated->uuid,
                    'status' => $updated->status,
                    'rejected_by' => $updated->rejected_by,
                    'rejected_at' => $updated->rejected_at?->timezone('Asia/Jakarta')->toIso8601String(),
                    'rejection_reason' => $updated->rejection_reason,
                ],
            ]);
        }

        return redirect()->route('leave.index')->with('success', __('leave.msg_rejected'));
    }

    /**
     * Roll back (cancel) the latest approval tier by one step (super_user / super_admin emergency override).
     */
    public function rollbackApproval(Request $request, LeaveRequest $leaveRequest): JsonResponse|RedirectResponse
    {
        $leaveRequest->loadMissing([
            'employee' => fn ($q) => $q->withoutGlobalScopes(),
            'leaveType' => fn ($q) => $q->withoutGlobalScopes(),
        ]);

        Gate::authorize('rollbackApproval', $leaveRequest);

        if (! $request->filled('reason') && $request->filled('notes')) {
            $request->merge(['reason' => $request->input('notes')]);
        }

        $validated = $request->validate([
            'reason' => ['required', 'string', 'min:5', 'max:500'],
            'expected_status' => ['nullable', 'string', 'in:approved,pending_hr'],
        ]);

        $previousStatus = $leaveRequest->status;
        $updated = $this->leaveApprovalService->rollbackApproval(
            $leaveRequest,
            $request->user(),
            $validated['reason'],
            $validated['expected_status'] ?? $leaveRequest->status
        );

        $msg = $updated->status === LeaveRequest::STATUS_PENDING_HR
            ? __('leave.msg_rollback_to_hr_success')
            : __('leave.msg_rollback_to_manager_success');

        if ($request->expectsJson()) {
            return response()->json([
                'status' => 'ok',
                'success' => true,
                'message' => $msg,
                'data' => [
                    'id' => $updated->id,
                    'uuid' => $updated->uuid,
                    'previous_status' => $previousStatus,
                    'status' => $updated->status,
                    'ledger_entry_id' => $updated->ledger_entry_id,
                    'manager_approved_by' => $updated->manager_approved_by,
                    'manager_approved_at' => $updated->manager_approved_at?->timezone('Asia/Jakarta')->toIso8601String(),
                    'hr_approved_by' => $updated->hr_approved_by,
                    'hr_approved_at' => $updated->hr_approved_at?->timezone('Asia/Jakarta')->toIso8601String(),
                ],
            ]);
        }

        return redirect()->route('leave.index')->with('success', $msg);
    }

    /**
     * Return JSON leave ledger balances and latest 50 mutation entries for an employee.
     */
    public function ledgerHistory(Request $request, Employee $employee): JsonResponse
    {
        Gate::authorize('viewLedger', [LeaveRequest::class, $employee]);

        $employee->loadMissing([
            'user' => fn ($uq) => $uq->withoutGlobalScopes(),
            'department' => fn ($dq) => $dq->withoutGlobalScopes(),
        ]);

        $alSummary = $this->leaveRequestService->getQuotaSummary($employee, 'AL');
        $dpSummary = $this->leaveRequestService->getQuotaSummary($employee, 'DP');
        $eoSummary = $this->leaveRequestService->getQuotaSummary($employee, 'EO');

        $entries = LeaveLedgerEntry::withoutGlobalScopes()
            ->with([
                'leaveType' => fn ($lq) => $lq->withoutGlobalScopes(),
                'creator' => fn ($cq) => $cq->withoutGlobalScopes(),
            ])
            ->where('company_id', $employee->company_id)
            ->where('employee_id', $employee->id)
            ->orderByDesc('id')
            ->limit(50)
            ->get()
            ->map(fn (LeaveLedgerEntry $entry): array => [
                'id' => $entry->id,
                'uuid' => $entry->uuid,
                'leave_type_code' => $entry->leaveType?->code ?? '—',
                'leave_type_name' => $entry->leaveType?->name ?? '—',
                'transaction_type' => $entry->transaction_type,
                'amount' => (int) $entry->amount,
                'remaining_amount' => (int) $entry->remaining_amount,
                'balance_after' => (int) $entry->balance_after,
                'expires_at' => $entry->expires_at?->toDateString(),
                'notes' => $entry->notes,
                'created_by_name' => $entry->creator?->name ?? 'System',
                'created_at' => $entry->created_at?->timezone('Asia/Jakarta')->format('Y-m-d H:i'),
            ])
            ->values()
            ->all();

        $payload = [
            'can_adjust' => $request->user()->can('adjust', [LeaveLedgerEntry::class, $employee]),
            'employee' => [
                'id' => $employee->id,
                'uuid' => $employee->uuid,
                'name' => $employee->user?->name ?? '—',
                'position' => $employee->position ?? '—',
                'department' => $employee->department?->name ?? '—',
            ],
            'balances' => [
                'AL' => $alSummary,
                'DP' => $dpSummary,
                'EO' => $eoSummary,
            ],
            'entries' => $entries,
        ];

        return response()->json(array_merge(
            [
                'success' => true,
                'data' => $payload,
            ],
            $payload
        ));
    }

    /**
     * Execute a manual HR leave ledger adjustment (+ / -) for an employee in the active company (Admin+ only).
     */
    public function adjustLedger(Request $request): JsonResponse|RedirectResponse
    {
        Gate::authorize('adjust', LeaveLedgerEntry::class);

        $user = $request->user();

        if (! $request->filled('notes') && $request->filled('reason')) {
            $request->merge(['notes' => $request->input('reason')]);
        }

        $validated = $request->validate([
            'employee_id' => ['required', 'integer'],
            'leave_type_id' => ['nullable'],
            'leave_type_code' => ['nullable', 'string', 'max:20'],
            'direction' => ['nullable', 'string', 'in:credit,debit'],
            'amount' => ['required', 'integer', 'not_in:0', 'between:-365,365'],
            'expires_at' => ['nullable', 'date'],
            'notes' => ['required', 'string', 'min:5', 'max:500'],
        ]);

        $targetEmployee = Employee::withoutGlobalScopes()->find((int) $validated['employee_id']);
        if ($targetEmployee === null) {
            throw ValidationException::withMessages([
                'employee_id' => [__('leave.err_no_employee_profile')],
            ]);
        }

        // Enforce strict tenant & department-scoped adjustment policy on target employee
        Gate::authorize('adjust', [LeaveLedgerEntry::class, $targetEmployee]);

        $leaveType = null;
        if (! empty($validated['leave_type_id'])) {
            $ltId = $validated['leave_type_id'];
            $leaveType = is_numeric($ltId)
                ? LeaveType::withoutGlobalScopes()
                    ->where(function ($q) use ($targetEmployee): void {
                        $q->whereNull('company_id')
                            ->orWhere('company_id', (int) $targetEmployee->company_id);
                    })
                    ->find((int) $ltId)
                : LeaveType::findByCode((string) $ltId, (int) $targetEmployee->company_id);
        } elseif (! empty($validated['leave_type_code'])) {
            $leaveType = LeaveType::findByCode((string) $validated['leave_type_code'], (int) $targetEmployee->company_id);
        }

        if ($leaveType === null || ! $leaveType->requires_quota) {
            throw ValidationException::withMessages([
                'leave_type_id' => [__('leave.err_invalid_leave_type')],
            ]);
        }

        Gate::authorize('adjust', [LeaveLedgerEntry::class, $targetEmployee, $leaveType]);

        $meta = [
            'reference_type' => 'manual_adjustment',
            'notes' => trim($validated['notes']),
            'created_by' => $user->id,
        ];

        if (filled($validated['expires_at'] ?? null)) {
            $meta['expires_at'] = $validated['expires_at'];
        }

        $signedAmount = (int) $validated['amount'];
        if (($validated['direction'] ?? null) === 'debit' && $signedAmount > 0) {
            $signedAmount = -$signedAmount;
        } elseif (($validated['direction'] ?? null) === 'credit' && $signedAmount < 0) {
            $signedAmount = abs($signedAmount);
        }

        try {
            $entry = $this->leaveLedgerService->recordAdjustment(
                $targetEmployee,
                $leaveType,
                $signedAmount,
                $meta
            );
        } catch (RuntimeException|InvalidArgumentException $e) {
            throw ValidationException::withMessages([
                'amount' => [$e->getMessage()],
            ]);
        }

        app(AuditTrailService::class)->record(
            'ledger_adjusted',
            $entry,
            null,
            [
                'employee_id' => $targetEmployee->id,
                'leave_type_code' => $leaveType->code,
                'transaction_type' => $entry->transaction_type,
                'amount' => (int) $entry->amount,
                'balance_after' => (int) $entry->balance_after,
                'notes' => $entry->notes,
            ],
            "Manual leave ledger adjustment ({$leaveType->code}: {$entry->amount})",
            ['employee_id' => $targetEmployee->id, 'leave_type_code' => $leaveType->code],
            $user,
            (int) $targetEmployee->company_id
        );

        if ($request->expectsJson()) {
            return response()->json([
                'status' => 'ok',
                'success' => true,
                'message' => __('leave.msg_ledger_adjusted'),
                'data' => [
                    'id' => $entry->id,
                    'uuid' => $entry->uuid,
                    'employee_id' => $entry->employee_id,
                    'leave_type_id' => $entry->leave_type_id,
                    'leave_type_code' => $leaveType->code,
                    'transaction_type' => $entry->transaction_type,
                    'amount' => (int) $entry->amount,
                    'remaining_amount' => (int) $entry->remaining_amount,
                    'balance_after' => (int) $entry->balance_after,
                    'expires_at' => $entry->expires_at?->toDateString(),
                    'notes' => $entry->notes,
                ],
            ]);
        }

        return redirect()->route('leave.index')->with('success', __('leave.msg_ledger_adjusted'));
    }

    /**
     * Update SPK SMART dynamic criteria weights for a department (Manager for own dept, Admin+ for any dept in tenant).
     */
    public function updateSmartWeights(Request $request): JsonResponse|RedirectResponse
    {
        $user = $request->user();
        if ($user === null || ! ($user->isManager() || $user->isAdminOrAbove())) {
            abort(403);
        }

        $departmentId = $request->filled('department_id')
            ? (int) $request->input('department_id')
            : ($user->employee?->department_id ? (int) $user->employee->department_id : null);

        if ($departmentId === null) {
            abort(403);
        }

        $department = Department::withoutGlobalScopes()->find($departmentId);
        if ($department === null) {
            abort(404);
        }

        Gate::authorize('manageDepartmentSmartWeights', [LeaveRequest::class, $department]);

        $weightsInput = is_array($request->input('weights'))
            ? $request->input('weights')
            : [];

        foreach (array_keys(SmartDecisionService::CRITERIA_DEFINITIONS) as $code) {
            if (! array_key_exists($code, $weightsInput)) {
                if ($request->has($code)) {
                    $weightsInput[$code] = $request->input($code);
                } elseif ($request->has(strtolower($code))) {
                    $weightsInput[$code] = $request->input(strtolower($code));
                }
            }
        }

        $updated = $this->smartDecisionService->updateDepartmentWeights($department, $weightsInput, $user);

        if ($request->expectsJson()) {
            return response()->json([
                'success' => true,
                'message' => __('leave.msg_smart_weights_saved'),
                'department_id' => $department->id,
                'weights' => $updated->mapWithKeys(fn ($w) => [
                    $w->criteria_code => [
                        'raw_weight' => (int) $w->raw_weight,
                        'normalized_weight' => (float) $w->normalized_weight,
                    ],
                ])->all(),
            ]);
        }

        return redirect()->route('leave.index')->with('success', __('leave.msg_smart_weights_saved'));
    }

    /**
     * Update tenant-specific validity_months and default_annual_quota for a leave type (Admin+ only).
     */
    public function updateLeaveTypeSettings(Request $request, LeaveType $leaveType): JsonResponse|RedirectResponse
    {
        Gate::authorize('manageLeaveTypeSettings', [LeaveRequest::class, $leaveType]);

        $user = $request->user();
        $companyId = $user->company_id
            ?? ($user->isSuperAdmin() && session('active_company_id') ? (int) session('active_company_id') : null)
            ?? $leaveType->company_id
            ?? Company::first()?->id;

        if ($companyId === null) {
            abort(422);
        }

        foreach (['validity_months', 'validity_days', 'default_annual_quota'] as $nullableIntField) {
            if ($request->has($nullableIntField) && trim((string) $request->input($nullableIntField)) === '') {
                $request->merge([$nullableIntField => null]);
            }
        }

        $validated = $request->validate([
            'validity_months' => ['nullable', 'integer', 'min:1', 'max:36'],
            'validity_days' => ['nullable', 'integer', 'min:1', 'max:1095'],
            'default_annual_quota' => ['nullable', 'integer', 'min:0', 'max:365'],
        ]);

        $validityMonths = filled($validated['validity_months'] ?? null)
            ? (int) $validated['validity_months']
            : null;

        $defaultAnnualQuota = filled($validated['default_annual_quota'] ?? null)
            ? (int) $validated['default_annual_quota']
            : $leaveType->getEffectiveAnnualQuota((int) $companyId);

        $settingPayload = [
            'validity_months' => $validityMonths,
            'default_annual_quota' => $defaultAnnualQuota,
            'updated_by' => $user->id,
        ];

        if (array_key_exists('validity_days', $validated)) {
            $settingPayload['validity_days'] = filled($validated['validity_days'])
                ? (int) $validated['validity_days']
                : null;
        }

        $setting = CompanyLeaveTypeSetting::withoutGlobalScopes()->updateOrCreate(
            [
                'company_id' => (int) $companyId,
                'leave_type_id' => $leaveType->id,
            ],
            $settingPayload
        );

        if ($leaveType->company_id !== null && (int) $leaveType->company_id === (int) $companyId) {
            $typeUpdate = [
                'validity_months' => $validityMonths,
                'default_annual_quota' => $defaultAnnualQuota,
            ];
            if (array_key_exists('validity_days', $validated)) {
                $typeUpdate['validity_days'] = $settingPayload['validity_days'];
            }
            $leaveType->update($typeUpdate);
        }

        if ($request->expectsJson()) {
            return response()->json([
                'success' => true,
                'message' => __('leave.msg_leave_type_settings_saved'),
                'data' => [
                    'leave_type_id' => $leaveType->id,
                    'leave_type_code' => $leaveType->code,
                    'company_id' => (int) $companyId,
                    'validity_months' => $setting->validity_months !== null ? (int) $setting->validity_months : null,
                    'validity_days' => $setting->validity_days !== null ? (int) $setting->validity_days : null,
                    'default_annual_quota' => $setting->default_annual_quota !== null ? (int) $setting->default_annual_quota : null,
                ],
            ]);
        }

        return redirect()->route('leave.index')->with('success', __('leave.msg_leave_type_settings_saved'));
    }

    /**
     * Return full Mode A / Mode B SPK SMART telemetry analysis JSON for a leave request.
     */
    public function smartAnalysis(Request $request, LeaveRequest $leaveRequest): JsonResponse
    {
        $leaveRequest->loadMissing('employee');

        Gate::authorize('viewSmartAnalysis', $leaveRequest);

        $analysis = $this->smartDecisionService->evaluateComparativeForRequest($leaveRequest);

        return response()->json(array_merge(
            [
                'success' => true,
                'data' => $analysis,
            ],
            $analysis
        ));
    }

    /**
     * Super Admin & Super User: execute interactive What-If SPK SMART simulation & DB telemetry inspection.
     */
    public function smartDebug(Request $request): JsonResponse
    {
        Gate::authorize('debugSmartEngine', LeaveRequest::class);

        $validated = $request->validate([
            'weights' => ['nullable', 'array'],
            'weights.C1' => ['nullable', 'integer', 'min:0', 'max:100'],
            'weights.C2' => ['nullable', 'integer', 'min:0', 'max:100'],
            'weights.C3' => ['nullable', 'integer', 'min:0', 'max:100'],
            'weights.C4' => ['nullable', 'integer', 'min:0', 'max:100'],
            'weights.C5' => ['nullable', 'integer', 'min:0', 'max:100'],
            'min_staff_per_shift' => ['nullable', 'integer', 'min:1', 'max:500'],
            'total_department_staff' => ['nullable', 'integer', 'min:1', 'max:2000'],
            'leave_request_id' => ['nullable'],
            'employee_id' => ['nullable', 'integer'],
            'candidates' => ['nullable', 'array', 'max:30'],
            'candidates.*.name' => ['nullable', 'string', 'max:120'],
            'candidates.*.C1' => ['required_with:candidates', 'numeric'],
            'candidates.*.C2' => ['required_with:candidates', 'numeric'],
            'candidates.*.C3' => ['required_with:candidates', 'numeric'],
            'candidates.*.C4' => ['required_with:candidates', 'numeric'],
            'candidates.*.C5' => ['required_with:candidates', 'numeric'],
        ]);

        $actor = $request->user();
        if (! $actor->isSuperAdmin()) {
            if (filled($validated['leave_request_id'] ?? null)) {
                $targetReqId = $validated['leave_request_id'];
                $targetReq = is_numeric($targetReqId)
                    ? LeaveRequest::withoutGlobalScopes()->find((int) $targetReqId)
                    : LeaveRequest::withoutGlobalScopes()->where('uuid', (string) $targetReqId)->first();

                if ($targetReq !== null && (int) $targetReq->company_id !== (int) $actor->company_id) {
                    abort(403);
                }
            }

            if (filled($validated['employee_id'] ?? null)) {
                $targetEmp = Employee::withoutGlobalScopes()->find((int) $validated['employee_id']);

                if ($targetEmp !== null && (int) $targetEmp->company_id !== (int) $actor->company_id) {
                    abort(403);
                }
            }
        }

        $simulation = $this->smartDecisionService->simulateDebugScenario($validated);

        return response()->json(array_merge(
            [
                'success' => true,
                'data' => $simulation,
            ],
            $simulation
        ));
    }

    /**
     * Stream or download the private leave attachment file for authorized users.
     */
    public function streamAttachment(Request $request, LeaveRequest $leaveRequest): BinaryFileResponse
    {
        $leaveRequest->loadMissing('employee');

        Gate::authorize('viewAttachment', $leaveRequest);

        $path = $leaveRequest->attachment_path;
        if (empty($path) || ! Storage::disk('local')->exists($path)) {
            abort(404);
        }

        $fullPath = Storage::disk('local')->path($path);
        $lowerPath = strtolower($path);
        $filename = basename($path);

        if (str_ends_with($lowerPath, '.webp')) {
            $mimeType = 'image/webp';
        } elseif (str_ends_with($lowerPath, '.png')) {
            $mimeType = 'image/png';
        } elseif (str_ends_with($lowerPath, '.jpg') || str_ends_with($lowerPath, '.jpeg')) {
            $mimeType = 'image/jpeg';
        } elseif (str_ends_with($lowerPath, '.pdf')) {
            $mimeType = 'application/pdf';
        } else {
            $mimeType = Storage::disk('local')->mimeType($path) ?: 'application/octet-stream';
        }

        if ($request->boolean('download')) {
            return response()->download($fullPath, $filename, [
                'Content-Type' => $mimeType,
                'Cache-Control' => 'private, max-age=3600',
            ]);
        }

        return response()->file($fullPath, [
            'Content-Type' => $mimeType,
            'Content-Disposition' => 'inline; filename="'.$filename.'"',
            'Cache-Control' => 'private, max-age=3600',
        ]);
    }

    /**
     * Render a standalone A4 printable leave receipt with applicant, Tier 1, and Tier 2/HR e-signatures.
     */
    public function print(Request $request, LeaveRequest $leaveRequest): View
    {
        $leaveRequest->loadMissing([
            'company',
            'leaveType',
            'ledgerEntry',
            'employee' => fn ($q) => $q->withoutGlobalScopes()->with([
                'user',
                'department' => fn ($dq) => $dq->withoutGlobalScopes(),
                'tags' => fn ($tq) => $tq->withoutGlobalScopes(),
            ]),
            'approvals' => fn ($q) => $q->withoutGlobalScopes()
                ->with(['approver.employee' => fn ($eq) => $eq->withoutGlobalScopes()])
                ->orderBy('acted_at')
                ->orderBy('id'),
            'managerApprover.employee' => fn ($q) => $q->withoutGlobalScopes(),
            'hrApprover.employee' => fn ($q) => $q->withoutGlobalScopes(),
        ]);

        Gate::authorize('viewPrint', $leaveRequest);

        $company = $leaveRequest->company;
        $employee = $leaveRequest->employee;
        $leaveType = $leaveRequest->leaveType;
        $requestedDays = (int) $leaveRequest->total_days;

        if ($leaveType !== null && $leaveType->requires_quota && $employee !== null) {
            if ($leaveRequest->ledgerEntry !== null) {
                $endingBalance = (int) $leaveRequest->ledgerEntry->balance_after;
                $startingBalance = $endingBalance + abs((int) $leaveRequest->ledgerEntry->amount);
            } else {
                $startingBalance = $this->leaveLedgerService->getBalance($employee, $leaveType);
                $endingBalance = in_array($leaveRequest->status, [
                    LeaveRequest::STATUS_PENDING_MANAGER,
                    LeaveRequest::STATUS_PENDING_HR,
                ], true)
                    ? max(0, $startingBalance - $requestedDays)
                    : $startingBalance;
            }
        } else {
            $startingBalance = null;
            $endingBalance = null;
        }

        $roleLabel = static function ($user): string {
            return match ($user?->role) {
                'super_admin' => __('staff.role_super_admin'),
                'super_user' => __('staff.role_super_user'),
                'admin_hr' => __('staff.role_admin_hr'),
                'manager' => __('staff.role_manager'),
                'admin_staff' => __('staff.role_admin_staff'),
                default => __('staff.role_user'),
            };
        };

        $applicantUser = $employee?->user;

        $applicantSignature = [
            'name' => $applicantUser?->name ?? '—',
            'position' => $employee?->position ?? ($applicantUser ? $roleLabel($applicantUser) : '—'),
            'signature_src' => $applicantUser?->signature_src,
            'signed_at' => $leaveRequest->created_at,
        ];

        $latestTier1Entry = $leaveRequest->approvals
            ->where('tier', LeaveRequestApproval::TIER_MANAGER)
            ->last();

        $tier1User = ($leaveRequest->manager_approved_by !== null)
            ? ($leaveRequest->managerApprover
                ?? ($latestTier1Entry && $latestTier1Entry->action === LeaveRequestApproval::ACTION_APPROVED
                    ? $latestTier1Entry->approver
                    : null))
            : null;

        $tier1SignedAt = ($leaveRequest->manager_approved_by !== null)
            ? ($leaveRequest->manager_approved_at
                ?? ($latestTier1Entry && $latestTier1Entry->action === LeaveRequestApproval::ACTION_APPROVED
                    ? $latestTier1Entry->acted_at
                    : null))
            : null;

        $tier1Signature = [
            'name' => $tier1User?->name,
            'position' => $tier1User?->employee?->position ?? ($tier1User ? $roleLabel($tier1User) : null),
            'signature_src' => $tier1User?->signature_src,
            'signed_at' => $tier1SignedAt,
        ];

        $latestTier2Entry = $leaveRequest->approvals
            ->where('tier', LeaveRequestApproval::TIER_HR)
            ->last();

        $tier2User = ($leaveRequest->hr_approved_by !== null)
            ? ($leaveRequest->hrApprover
                ?? ($latestTier2Entry && $latestTier2Entry->action === LeaveRequestApproval::ACTION_APPROVED
                    ? $latestTier2Entry->approver
                    : null))
            : null;

        $tier2SignedAt = ($leaveRequest->hr_approved_by !== null)
            ? ($leaveRequest->hr_approved_at
                ?? ($latestTier2Entry && $latestTier2Entry->action === LeaveRequestApproval::ACTION_APPROVED
                    ? $latestTier2Entry->acted_at
                    : null))
            : null;

        $tier2Signature = [
            'name' => $tier2User?->name,
            'position' => $tier2User?->employee?->position ?? ($tier2User ? $roleLabel($tier2User) : null),
            'signature_src' => $tier2User?->signature_src,
            'signed_at' => $tier2SignedAt,
        ];

        $requiresTier1Signature = ! (
            $employee !== null
            && $employee->manager_id === null
            && $leaveRequest->manager_approved_by === null
            && $leaveRequest->status !== LeaveRequest::STATUS_PENDING_MANAGER
        );

        return view('leave.print', [
            'leaveRequest' => $leaveRequest,
            'company' => $company,
            'employee' => $employee,
            'leaveType' => $leaveType,
            'startingBalance' => $startingBalance,
            'requestedDays' => $requestedDays,
            'endingBalance' => $endingBalance,
            'applicantSignature' => $applicantSignature,
            'tier1Signature' => $tier1Signature,
            'tier2Signature' => $tier2Signature,
            'requiresTier1Signature' => $requiresTier1Signature,
        ]);
    }

    /**
     * Lazy JSON endpoint returning FEFO active balance lots & pending reservations
     * strictly for the authenticated user's own employee profile (anti-IDOR & tenant-isolated).
     */
    public function balanceBreakdown(Request $request, LeaveType $leaveType): JsonResponse
    {
        $user = $request->user();
        $employee = $user?->employee;

        $company = $employee?->company
            ?? $user?->company
            ?? ($user?->isSuperAdmin() && session('active_company_id')
                ? Company::find(session('active_company_id'))
                : Company::first());

        if (! $leaveType->is_active) {
            abort(404);
        }

        if ($leaveType->company_id !== null && ($company === null || (int) $leaveType->company_id !== (int) $company->id)) {
            abort(403);
        }

        $leaveTypeMeta = [
            'id' => $leaveType->id,
            'uuid' => $leaveType->uuid,
            'code' => $leaveType->code,
            'name' => $leaveType->name,
        ];

        // Accounts without an employee profile receive a safe empty payload
        if ($employee === null) {
            return response()->json([
                'success' => true,
                'has_employee' => false,
                'leave_type' => $leaveTypeMeta,
                'active_balance' => 0,
                'pending_balance' => 0,
                'pending_count' => 0,
                'available_balance' => 0,
                'deficit_amount' => 0,
                'lots' => [],
            ]);
        }

        // Strictly ignore any employee_id query parameter (anti-IDOR)
        $breakdown = $this->leaveLedgerService->getEmployeeBalanceBreakdown($employee, $leaveType);

        return response()->json(array_merge([
            'success' => true,
            'leave_type' => $leaveTypeMeta,
        ], $breakdown));
    }
}
