<?php

namespace App\Http\Controllers;

use App\Models\Attendance;
use App\Models\Company;
use App\Models\PublicHoliday;
use App\Models\Tag;
use App\Models\User;
use App\Services\AuditTrailService;
use App\Services\BrandingMediaService;
use App\Services\DpCommitService;
use App\Services\NationalHolidaySyncService;
use App\Services\UserQrPayloadResolver;
use Carbon\Carbon;
use Database\Seeders\DefaultTagSeeder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;
use Throwable;

class CompanySettingsController extends Controller
{
    /**
     * Valid Indonesian operational timezones.
     *
     * @var list<string>
     */
    public const VALID_TIMEZONES = [
        'Asia/Jakarta',
        'Asia/Makassar',
        'Asia/Jayapura',
    ];

    /**
     * Resolve the active company for the authenticated user.
     */
    protected function resolveActiveCompany(Request $request): ?Company
    {
        $user = $request->user();

        if ($user->isSuperAdmin() && $request->filled('company_id') && is_numeric($request->input('company_id'))) {
            $explicit = Company::find((int) $request->input('company_id'));
            if ($explicit !== null) {
                return $explicit;
            }
        }

        if ($user->isSuperAdmin() && session('active_company_id')) {
            return Company::find(session('active_company_id'));
        }

        return $user->company ?? ($user->isSuperAdmin() ? Company::orderBy('id')->first() : null);
    }

    /**
     * Show the form for editing the active company's settings, geofence parameters, and holiday calendar.
     */
    public function edit(Request $request): View
    {
        $user = $request->user();
        $company = $this->resolveActiveCompany($request);

        if ($company) {
            Gate::authorize('update', $company);
        } elseif (! $user->isSuperAdmin()) {
            abort(403);
        }

        $isSuperAdmin = $user->isSuperAdmin();
        $allCompanies = $isSuperAdmin
            ? Company::orderBy('name')->get()
            : collect();
        $tenants = $allCompanies;

        $selectedHolidayYear = $request->filled('holiday_year')
            ? (int) $request->query('holiday_year')
            : null;

        $holidays = $company
            ? PublicHoliday::withoutGlobalScopes()
                ->where('company_id', $company->id)
                ->when($selectedHolidayYear !== null, fn ($q) => $q->whereYear('holiday_date', $selectedHolidayYear))
                ->orderByDesc('holiday_date')
                ->orderByDesc('id')
                ->paginate(10, ['*'], 'holidays_page')
                ->appends(array_filter([
                    'tab' => 'holidays',
                    'holiday_year' => $selectedHolidayYear,
                    'company_id' => $user->isSuperAdmin() ? $company->id : null,
                ], static fn ($v): bool => $v !== null && $v !== ''))
            : null;

        $allowedCategories = ['all', 'profile', 'attendance', 'storage', 'holidays', 'tags', 'qr', 'backup'];
        $requestedTab = (string) $request->query('tab', '');
        if ($requestedTab === '' && $request->has('holidays_page')) {
            $requestedTab = 'holidays';
        }
        $initialActiveCategory = in_array($requestedTab, $allowedCategories, true) ? $requestedTab : 'all';

        $tags = $company
            ? Tag::withoutGlobalScopes()
                ->where('company_id', $company->id)
                ->withCount('employees')
                ->orderBy('name')
                ->get()
            : collect();

        $qrSampleProfile = $company
            ? app(UserQrPayloadResolver::class)->buildSampleProfileForPreview($user, $company)
            : [
                'name' => trim((string) ($user->name ?? '')),
                'department_code' => '',
                'email' => trim((string) ($user->email ?? '')),
                'username' => trim((string) ($user->username ?? '')),
                'phone_number' => '',
                'join_date' => '',
                'tag_codes_by_id' => [],
            ];

        return view('settings.company', compact(
            'company',
            'tenants',
            'allCompanies',
            'isSuperAdmin',
            'holidays',
            'selectedHolidayYear',
            'initialActiveCategory',
            'tags',
            'qrSampleProfile'
        ));
    }

    /**
     * Update the active company's dynamic QR builder settings.
     */
    public function updateQr(Request $request): RedirectResponse|JsonResponse
    {
        $targetCompany = $this->resolveActiveCompany($request);

        if (! $targetCompany) {
            abort(403);
        }

        Gate::authorize('update', $targetCompany);

        $validated = $request->validate([
            'qr_enabled' => ['required', 'boolean'],
            'qr_allow_user_custom' => ['nullable', 'boolean'],
            'qr_template_fields' => ['nullable', 'array', 'max:30'],
            'qr_template_fields.*.type' => ['required', 'string', Rule::in(UserQrPayloadResolver::FIELD_TYPES)],
            'qr_template_fields.*.value' => ['nullable', 'string', 'max:100'],
            'qr_template_fields.*.tag_id' => ['nullable', 'integer'],
            'qr_template_fields.*.tag_ids' => ['nullable', 'array', 'max:50'],
            'qr_template_fields.*.tag_ids.*' => ['integer'],
            'qr_template_fields.*.default_value' => ['nullable', 'string', 'max:100'],
            'qr_template_fields.*.max_length' => ['nullable', 'integer', 'min:1', 'max:255'],
            'qr_template_fields.*.length_mode' => ['nullable', 'string', Rule::in(UserQrPayloadResolver::LENGTH_MODES)],
        ]);

        $qrEnabled = $request->boolean('qr_enabled');
        $qrAllowUserCustom = $request->boolean('qr_allow_user_custom');
        $rawFields = $validated['qr_template_fields'] ?? [];

        if ($qrEnabled && count($rawFields) < 1) {
            throw ValidationException::withMessages([
                'qr_template_fields' => [__('company.qr_err_min_one_field')],
            ]);
        }

        $tagIdsToVerify = [];
        foreach ($rawFields as $field) {
            if (($field['type'] ?? null) === UserQrPayloadResolver::TYPE_TAG && is_array($field)) {
                foreach (UserQrPayloadResolver::extractOrderedTagIds($field) as $tid) {
                    $tagIdsToVerify[] = $tid;
                }
            }
        }
        $tagIdsToVerify = array_values(array_unique($tagIdsToVerify));

        $validTagIdLookup = [];
        if ($tagIdsToVerify !== []) {
            $validTagIds = Tag::withoutGlobalScopes()
                ->where('company_id', $targetCompany->id)
                ->whereIn('id', $tagIdsToVerify)
                ->pluck('id')
                ->all();
            $validTagIdLookup = array_flip(array_map('intval', $validTagIds));
        }

        $normalizedFields = [];
        $errors = [];

        foreach ($rawFields as $index => $field) {
            $type = (string) $field['type'];

            if ($type === UserQrPayloadResolver::TYPE_STATIC_STRING) {
                $rawValue = $field['value'] ?? null;
                if (! is_string($rawValue) || $rawValue === '') {
                    $errors["qr_template_fields.{$index}.value"] = [__('company.qr_err_static_value_required')];
                    continue;
                }
                $normalizedFields[] = [
                    'type' => $type,
                    'value' => $rawValue,
                ];
                continue;
            }

            $defaultValue = isset($field['default_value']) && is_string($field['default_value'])
                ? $field['default_value']
                : '';
            $lengthMode = (isset($field['length_mode']) && is_string($field['length_mode']) && $field['length_mode'] !== '')
                ? $field['length_mode']
                : UserQrPayloadResolver::LENGTH_MODE_FIT;
            $maxLength = (isset($field['max_length']) && $field['max_length'] !== '' && $field['max_length'] !== null)
                ? (int) $field['max_length']
                : null;

            $rowHasError = false;
            if ($lengthMode === UserQrPayloadResolver::LENGTH_MODE_PAD_RIGHT && $maxLength === null) {
                $errors["qr_template_fields.{$index}.max_length"] = [__('company.qr_err_max_length_required_for_pad')];
                $rowHasError = true;
            }

            if ($type === UserQrPayloadResolver::TYPE_TAG) {
                $orderedTagIds = UserQrPayloadResolver::extractOrderedTagIds($field);
                $hasInvalidTag = $orderedTagIds === [];

                foreach ($orderedTagIds as $tid) {
                    if (! isset($validTagIdLookup[$tid])) {
                        $hasInvalidTag = true;
                        break;
                    }
                }

                if ($hasInvalidTag) {
                    $errors["qr_template_fields.{$index}.tag_ids"] = [__('company.qr_err_invalid_tag')];
                    $rowHasError = true;
                }

                if ($rowHasError) {
                    continue;
                }

                $normalizedFields[] = [
                    'type' => $type,
                    'tag_ids' => $orderedTagIds,
                    'default_value' => $defaultValue,
                    'max_length' => $maxLength,
                    'length_mode' => $lengthMode,
                ];
                continue;
            }

            if ($rowHasError) {
                continue;
            }

            $normalizedFields[] = [
                'type' => $type,
                'default_value' => $defaultValue,
                'max_length' => $maxLength,
                'length_mode' => $lengthMode,
            ];
        }

        if ($errors !== []) {
            throw ValidationException::withMessages($errors);
        }

        $targetCompany->update([
            'qr_enabled' => $qrEnabled,
            'qr_allow_user_custom' => $qrAllowUserCustom,
            'qr_template_fields' => $normalizedFields,
        ]);

        if ($request->wantsJson()) {
            return response()->json([
                'success' => true,
                'message' => __('company.qr_updated_successfully'),
                'qr_enabled' => (bool) $targetCompany->qr_enabled,
                'qr_allow_user_custom' => (bool) $targetCompany->qr_allow_user_custom,
                'qr_template_fields' => $targetCompany->qr_template_fields ?? [],
            ]);
        }

        return redirect()
            ->route('settings.company')
            ->with('success', __('company.qr_updated_successfully'));
    }

    /**
     * Update the active company's profile, GPS coordinates, geofence radius, and timezone.
     */
    public function update(Request $request, ?Company $company = null): RedirectResponse|JsonResponse
    {
        $user = $request->user();
        $targetCompany = $company ?? $this->resolveActiveCompany($request);

        if (! $targetCompany) {
            abort(403);
        }

        Gate::authorize('update', $targetCompany);

        if (! $user->isSuperAdmin() && $request->filled('company_id') && (int) $request->input('company_id') !== (int) $targetCompany->id) {
            abort(403);
        }

        if (! $request->has('geofence_radius') && $request->has('geofence_radius_meters')) {
            $request->merge([
                'geofence_radius' => $request->input('geofence_radius_meters'),
            ]);
        }

        $rules = [
            'name' => ['required', 'string', 'max:150'],
            'code' => [
                'required',
                'string',
                'max:20',
                Rule::unique('companies', 'code')->ignore($targetCompany->id),
            ],
            'address' => ['nullable', 'string', 'max:255'],
            'latitude' => ['required', 'numeric', 'between:-90,90'],
            'longitude' => ['required', 'numeric', 'between:-180,180'],
            'geofence_radius' => ['required', 'integer', 'min:20', 'max:1000'],
            'timezone' => ['required', 'string', Rule::in(self::VALID_TIMEZONES)],
            'accent_color' => ['nullable', 'string', 'max:20'],
            'theme_color' => ['nullable', 'string', 'regex:/^#[0-9A-Fa-f]{6}$/'],
            'reset_theme_color' => ['nullable', 'boolean'],
            'allowed_email_domain' => ['nullable', 'string', 'max:100'],
            'photo_retention_months' => ['nullable', 'integer', Rule::in([1, 3, 6, 12])],
            'auto_logout_minutes' => ['nullable', 'integer', 'min:5', 'max:1440'],
            'auto_assign_shift_on_clock_in' => ['nullable', 'boolean'],
            'logo' => ['nullable', 'file', 'image', 'mimes:jpg,jpeg,png,webp', 'max:10240'],
            'logo_cropped' => ['nullable', 'string', 'max:15000000'],
        ];

        if ($user->isSuperAdmin()) {
            $rules['storage_limit_mb'] = ['nullable', 'integer', 'min:10', 'max:1048576'];
        }

        $validated = $request->validate($rules);

        $radius = (int) $validated['geofence_radius'];

        $updateData = [
            'name' => trim($validated['name']),
            'code' => strtoupper(trim($validated['code'])),
            'address' => array_key_exists('address', $validated) ? $validated['address'] : $targetCompany->address,
            'latitude' => $validated['latitude'],
            'longitude' => $validated['longitude'],
            'geofence_radius' => $radius,
            'geofence_radius_meters' => $radius,
            'timezone' => $validated['timezone'],
            'accent_color' => $validated['accent_color'] ?? $targetCompany->accent_color,
            'allowed_email_domain' => array_key_exists('allowed_email_domain', $validated)
                ? $validated['allowed_email_domain']
                : $targetCompany->allowed_email_domain,
        ];

        if ($request->boolean('reset_theme_color')) {
            $updateData['theme_color'] = null;
        } elseif (array_key_exists('theme_color', $validated) && $validated['theme_color'] !== null && $validated['theme_color'] !== '') {
            $updateData['theme_color'] = strtolower((string) $validated['theme_color']);
        }

        if (array_key_exists('photo_retention_months', $validated) && $validated['photo_retention_months'] !== null) {
            $updateData['photo_retention_months'] = (int) $validated['photo_retention_months'];
        }

        if (array_key_exists('auto_logout_minutes', $validated) && $validated['auto_logout_minutes'] !== null) {
            $updateData['auto_logout_minutes'] = (int) $validated['auto_logout_minutes'];
        }

        if ($user->isSuperAdmin() && array_key_exists('storage_limit_mb', $validated) && $validated['storage_limit_mb'] !== null) {
            $updateData['storage_limit_mb'] = (int) $validated['storage_limit_mb'];
        }

        if ($request->has('auto_assign_shift_on_clock_in')) {
            $updateData['auto_assign_shift_on_clock_in'] = $request->boolean('auto_assign_shift_on_clock_in');
        }

        if ($request->filled('logo_cropped')) {
            $updateData['logo_path'] = app(BrandingMediaService::class)->storeCompanyLogo(
                (string) $request->input('logo_cropped'),
                $targetCompany,
                $targetCompany->logo_path
            );
        } elseif ($request->hasFile('logo')) {
            $updateData['logo_path'] = app(BrandingMediaService::class)->storeCompanyLogo(
                $request->file('logo'),
                $targetCompany,
                $targetCompany->logo_path
            );
        }

        $targetCompany->update($updateData);

        if ($request->wantsJson()) {
            return response()->json([
                'success' => true,
                'message' => __('company.updated_successfully'),
                'company' => $targetCompany->fresh(),
            ]);
        }

        return redirect()
            ->route('settings.company')
            ->with('success', __('company.updated_successfully'));
    }

    /**
     * Store a new public holiday or company special event (Admin+ only).
     */
    public function storeHoliday(Request $request): RedirectResponse|JsonResponse
    {
        $user = $request->user();
        if (! $user || ! $user->isAdminOrAbove()) {
            abort(403);
        }

        $company = $this->resolveActiveCompany($request);
        if (! $company) {
            abort(403);
        }

        $validated = $request->validate([
            'holiday_date' => [
                'required',
                'date',
                Rule::unique('public_holidays', 'holiday_date')
                    ->where(fn ($query) => $query->where('company_id', $company->id)),
            ],
            'name' => ['required', 'string', 'max:150'],
            'is_national' => ['nullable', 'boolean'],
            'is_recurring' => ['nullable', 'boolean'],
        ]);

        $dateString = Carbon::parse($validated['holiday_date'])->toDateString();
        $isNational = $request->boolean('is_national', false);
        $isRecurring = $request->has('is_recurring')
            ? $request->boolean('is_recurring')
            : $isNational;

        $holiday = PublicHoliday::withoutGlobalScopes()->create([
            'company_id' => $company->id,
            'holiday_date' => $dateString,
            'name' => trim($validated['name']),
            'is_national' => $isNational,
            'is_recurring' => $isRecurring,
        ]);

        $this->syncAttendancesForHolidayAdded($company->id, $dateString, $user);

        if ($request->wantsJson()) {
            return response()->json([
                'success' => true,
                'message' => __('company.holiday_created_successfully'),
                'holiday' => $holiday,
            ], 201);
        }

        return redirect()
            ->route('settings.company')
            ->with('success', __('company.holiday_created_successfully'));
    }

    /**
     * Update an existing public holiday or company special event (Admin+ only).
     */
    public function updateHoliday(Request $request, PublicHoliday $publicHoliday): RedirectResponse|JsonResponse
    {
        $user = $request->user();
        if (! $user || ! $user->isAdminOrAbove()) {
            abort(403);
        }

        $company = $this->resolveActiveCompany($request);
        if (! $company || (int) $publicHoliday->company_id !== (int) $company->id) {
            abort(403);
        }

        $validated = $request->validate([
            'holiday_date' => [
                'required',
                'date',
                Rule::unique('public_holidays', 'holiday_date')
                    ->where(fn ($query) => $query->where('company_id', $company->id))
                    ->ignore($publicHoliday->id),
            ],
            'name' => ['required', 'string', 'max:150'],
            'is_national' => ['nullable', 'boolean'],
            'is_recurring' => ['nullable', 'boolean'],
        ]);

        $oldDateString = $publicHoliday->holiday_date instanceof Carbon
            ? $publicHoliday->holiday_date->toDateString()
            : Carbon::parse($publicHoliday->holiday_date)->toDateString();

        $newDateString = Carbon::parse($validated['holiday_date'])->toDateString();

        $isNational = $request->has('is_national')
            ? $request->boolean('is_national')
            : (bool) $publicHoliday->is_national;

        $isRecurring = $request->has('is_recurring')
            ? $request->boolean('is_recurring')
            : (bool) $publicHoliday->is_recurring;

        $publicHoliday->update([
            'holiday_date' => $newDateString,
            'name' => trim($validated['name']),
            'is_national' => $isNational,
            'is_recurring' => $isRecurring,
        ]);

        if ($oldDateString !== $newDateString) {
            $this->syncAttendancesForHolidayRemoved($company->id, $oldDateString);
        }

        $this->syncAttendancesForHolidayAdded($company->id, $newDateString, $user);

        if ($request->wantsJson()) {
            return response()->json([
                'success' => true,
                'message' => __('company.holiday_updated_successfully'),
                'holiday' => $publicHoliday->fresh(),
            ]);
        }

        return redirect()
            ->route('settings.company')
            ->with('success', __('company.holiday_updated_successfully'));
    }

    /**
     * Delete an existing public holiday or company special event (Admin+ only).
     */
    public function destroyHoliday(Request $request, PublicHoliday $publicHoliday): RedirectResponse|JsonResponse
    {
        $user = $request->user();
        if (! $user || ! $user->isAdminOrAbove()) {
            abort(403);
        }

        $company = $this->resolveActiveCompany($request);
        if (! $company || (int) $publicHoliday->company_id !== (int) $company->id) {
            abort(403);
        }

        $removedDateString = $publicHoliday->holiday_date instanceof Carbon
            ? $publicHoliday->holiday_date->toDateString()
            : Carbon::parse($publicHoliday->holiday_date)->toDateString();

        $publicHoliday->delete();

        $this->syncAttendancesForHolidayRemoved($company->id, $removedDateString);

        if ($request->wantsJson()) {
            return response()->json([
                'success' => true,
                'message' => __('company.holiday_deleted_successfully'),
            ]);
        }

        return redirect()
            ->route('settings.company')
            ->with('success', __('company.holiday_deleted_successfully'));
    }

    /**
     * Synchronize national holidays for the upcoming 1-year window from Google Calendar ICS feed.
     */
    public function syncHolidays(Request $request, NationalHolidaySyncService $syncService): RedirectResponse|JsonResponse
    {
        $targetCompany = $this->resolveActiveCompany($request);

        if (! $targetCompany) {
            abort(403);
        }

        Gate::authorize('update', $targetCompany);

        $request->validate([
            'include_joint_leave' => ['nullable', 'boolean'],
            'company_id' => ['nullable', 'integer'],
        ]);

        $includeJointLeave = $request->boolean('include_joint_leave', false);
        $redirectParams = ['tab' => 'holidays'];
        if ($request->user()->isSuperAdmin()) {
            $redirectParams['company_id'] = $targetCompany->id;
        }

        try {
            $result = $syncService->sync($targetCompany, $includeJointLeave);
        } catch (Throwable $e) {
            if ($request->wantsJson()) {
                return response()->json([
                    'success' => false,
                    'message' => $e->getMessage(),
                ], 422);
            }

            return redirect()
                ->route('settings.company', $redirectParams)
                ->with('error', $e->getMessage());
        }

        if (in_array($result['window_start'], $result['inserted_dates'], true)) {
            $this->syncAttendancesForHolidayAdded((int) $targetCompany->id, $result['window_start'], $request->user());
        }

        app(AuditTrailService::class)->record(
            'synced',
            $targetCompany,
            null,
            [
                'window_start' => $result['window_start'],
                'window_end' => $result['window_end'],
                'include_joint_leave' => $result['include_joint_leave'],
                'deleted_count' => $result['deleted_count'],
                'inserted_count' => $result['inserted_count'],
                'skipped_collisions' => $result['skipped_collisions'],
            ],
            'Synced national holidays from Google Calendar ICS',
            [],
            $request->user(),
            (int) $targetCompany->id
        );

        $message = $result['skipped_collisions'] > 0
            ? __('company.holiday_sync_success_with_skipped', [
                'inserted' => $result['inserted_count'],
                'skipped' => $result['skipped_collisions'],
            ])
            : __('company.holiday_sync_success', [
                'inserted' => $result['inserted_count'],
                'start' => $result['window_start'],
                'end' => $result['window_end'],
            ]);

        if ($request->wantsJson()) {
            return response()->json([
                'success' => true,
                'message' => $message,
                'summary' => $result,
            ]);
        }

        return redirect()
            ->route('settings.company', $redirectParams)
            ->with('success', $message);
    }

    /**
     * Store a new employee tag for the active company (Admin HR+ only).
     */
    public function storeTag(Request $request): RedirectResponse|JsonResponse
    {
        $user = $request->user();
        if (! $user || ! $user->isAdminOrAbove()) {
            abort(403);
        }

        $company = $this->resolveActiveCompany($request);
        if (! $company) {
            abort(403);
        }

        $validated = $request->validate([
            'name' => ['required', 'string', 'max:100'],
            'code' => ['nullable', 'string', 'max:50', 'regex:/^[A-Za-z0-9_-]+$/'],
            'badge_color' => ['nullable', 'string', 'regex:/^#[0-9A-Fa-f]{6}$/'],
        ]);

        $cleanName = trim($validated['name']);
        $rawCode = trim((string) ($validated['code'] ?? ''));
        $normalizedCode = $rawCode !== ''
            ? strtoupper($rawCode)
            : Str::limit(Str::upper(Str::slug($cleanName, '_')), 50, '');

        if ($normalizedCode === '') {
            $normalizedCode = 'TAG_'.strtoupper(Str::random(6));
        }

        $duplicateExists = Tag::withoutGlobalScopes()
            ->where('company_id', $company->id)
            ->where('code', $normalizedCode)
            ->exists();

        if ($duplicateExists) {
            throw ValidationException::withMessages([
                'code' => [__('company.tag_code_duplicate')],
            ]);
        }

        $tag = Tag::withoutGlobalScopes()->create([
            'company_id' => $company->id,
            'code' => $normalizedCode,
            'system_code' => null,
            'name' => $cleanName,
            'badge_color' => strtoupper((string) ($validated['badge_color'] ?? '#6B7280')),
        ]);

        if ($request->wantsJson()) {
            return response()->json([
                'success' => true,
                'message' => __('company.tag_created_successfully'),
                'tag' => $tag,
            ], 201);
        }

        return redirect()
            ->route('settings.company')
            ->with('success', __('company.tag_created_successfully'));
    }

    /**
     * Update an existing employee tag for the active company (Admin HR+ only).
     */
    public function updateTag(Request $request, Tag $tag): RedirectResponse|JsonResponse
    {
        $user = $request->user();
        if (! $user || ! $user->isAdminOrAbove()) {
            abort(403);
        }

        $company = $this->resolveActiveCompany($request);
        if (! $company || (int) $tag->company_id !== (int) $company->id) {
            abort(403);
        }

        $validated = $request->validate([
            'name' => ['required', 'string', 'max:100'],
            'code' => ['nullable', 'string', 'max:50', 'regex:/^[A-Za-z0-9_-]+$/'],
            'system_code' => ['nullable', 'string', 'max:50'],
            'badge_color' => ['nullable', 'string', 'regex:/^#[0-9A-Fa-f]{6}$/'],
        ]);

        $cleanName = trim($validated['name']);
        $isSystemTag = $tag->isSystemTag();

        if ($isSystemTag && $request->has('system_code') && $request->input('system_code') !== $tag->system_code) {
            throw ValidationException::withMessages([
                'system_code' => [__('company.tag_system_code_immutable')],
            ]);
        }

        if ($isSystemTag) {
            $tag->update([
                'name' => $cleanName,
                'badge_color' => strtoupper((string) ($validated['badge_color'] ?? $tag->badge_color ?? '#6B7280')),
            ]);
        } else {
            $rawCode = trim((string) ($validated['code'] ?? ''));
            $normalizedCode = $rawCode !== '' ? strtoupper($rawCode) : $tag->code;

            $duplicateExists = Tag::withoutGlobalScopes()
                ->where('company_id', $company->id)
                ->where('code', $normalizedCode)
                ->where('id', '!=', $tag->id)
                ->exists();

            if ($duplicateExists) {
                throw ValidationException::withMessages([
                    'code' => [__('company.tag_code_duplicate')],
                ]);
            }

            $tag->update([
                'code' => $normalizedCode,
                'name' => $cleanName,
                'badge_color' => strtoupper((string) ($validated['badge_color'] ?? $tag->badge_color ?? '#6B7280')),
            ]);
        }

        if ($request->wantsJson()) {
            return response()->json([
                'success' => true,
                'message' => __('company.tag_updated_successfully'),
                'tag' => $tag->fresh(),
            ]);
        }

        return redirect()
            ->route('settings.company')
            ->with('success', __('company.tag_updated_successfully'));
    }

    /**
     * Delete an existing employee tag for the active company (Admin HR+ only).
     */
    public function destroyTag(Request $request, Tag $tag): RedirectResponse|JsonResponse
    {
        $user = $request->user();
        if (! $user || ! $user->isAdminOrAbove()) {
            abort(403);
        }

        $company = $this->resolveActiveCompany($request);
        if (! $company || (int) $tag->company_id !== (int) $company->id) {
            abort(403);
        }

        if ($tag->isSystemTag()) {
            throw ValidationException::withMessages([
                'tag' => [__('company.tag_system_cannot_delete')],
            ]);
        }

        DB::transaction(function () use ($tag, $company): void {
            $lockedCompany = Company::withoutGlobalScopes()
                ->lockForUpdate()
                ->find($company->id);

            if ($lockedCompany !== null && is_array($lockedCompany->qr_template_fields)) {
                $originalFields = $lockedCompany->qr_template_fields;
                $cleanedFields = [];
                $modified = false;
                $deletedTagId = (int) $tag->id;

                foreach ($originalFields as $field) {
                    if (! is_array($field) || ($field['type'] ?? null) !== UserQrPayloadResolver::TYPE_TAG) {
                        $cleanedFields[] = $field;
                        continue;
                    }

                    $orderedIds = UserQrPayloadResolver::extractOrderedTagIds($field);
                    $remainingIds = array_values(array_filter(
                        $orderedIds,
                        static fn (int $tid): bool => $tid !== $deletedTagId
                    ));

                    if ($remainingIds === []) {
                        $modified = true;
                        continue;
                    }

                    if (count($remainingIds) !== count($orderedIds)) {
                        $field['tag_ids'] = $remainingIds;
                        unset($field['tag_id']);
                        $modified = true;
                    }

                    $cleanedFields[] = $field;
                }

                if ($modified) {
                    $lockedCompany->qr_template_fields = $cleanedFields;
                    $lockedCompany->save();
                }
            }

            $tag->employees()->detach();
            $tag->delete();
        });

        if ($request->wantsJson()) {
            return response()->json([
                'success' => true,
                'message' => __('company.tag_deleted_successfully'),
            ]);
        }

        return redirect()
            ->route('settings.company')
            ->with('success', __('company.tag_deleted_successfully'));
    }

    /**
     * Idempotently seed default system tags (OJT, HOD, MOD_ELIGIBLE, DW, CAS, VIEW_ALL_SCHEDULES, VIEW_ALL_ATTENDANCES, VIEW_ALL_LEAVES) for the active company (Admin HR+ only).
     */
    public function seedDefaultTags(Request $request): RedirectResponse|JsonResponse
    {
        $user = $request->user();
        if (! $user || ! $user->isAdminOrAbove()) {
            abort(403);
        }

        $company = $this->resolveActiveCompany($request);
        if (! $company) {
            abort(403);
        }

        DefaultTagSeeder::seedForCompany($company);

        $tags = Tag::withoutGlobalScopes()
            ->where('company_id', $company->id)
            ->orderBy('name')
            ->get();

        if ($request->wantsJson()) {
            return response()->json([
                'success' => true,
                'message' => __('company.tag_defaults_seeded_successfully'),
                'tags' => $tags,
            ]);
        }

        return redirect()
            ->route('settings.company')
            ->with('success', __('company.tag_defaults_seeded_successfully'));
    }

    /**
     * Resolve timezone-safe clock_in_at boundaries for a calendar date in the company's timezone.
     *
     * @return array{0: Carbon, 1: Carbon}
     */
    protected function resolveCompanyDayClockInBounds(string $dateString, int $companyId): array
    {
        $company = Company::withoutGlobalScopes()->find($companyId);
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
     * Synchronize same-day or existing uncommitted attendances when a holiday is added/updated.
     */
    protected function syncAttendancesForHolidayAdded(int $companyId, string $dateString, User $actor): void
    {
        $timezone = Company::withoutGlobalScopes()->whereKey($companyId)->value('timezone') ?: 'Asia/Jakarta';
        [$startBound, $endBound] = $this->resolveCompanyDayClockInBounds($dateString, $companyId);

        // 1. Bulk-mark provisional DP in a single UPDATE query
        Attendance::withoutGlobalScopes()
            ->where('company_id', $companyId)
            ->whereBetween('clock_in_at', [$startBound, $endBound])
            ->where('status', '!=', 'rejected')
            ->where('is_provisional_dp', false)
            ->update(['is_provisional_dp' => true]);

        // 2. Fetch only uncommitted clocked-out attendances eligible for Phase 2 DP commit
        $eligibleAttendances = Attendance::withoutGlobalScopes()
            ->where('company_id', $companyId)
            ->whereBetween('clock_in_at', [$startBound, $endBound])
            ->where('status', '!=', 'rejected')
            ->whereNotNull('clock_out_at')
            ->whereNull('dp_committed_at')
            ->whereNull('dp_ledger_entry_id')
            ->get();

        if ($eligibleAttendances->isEmpty()) {
            return;
        }

        $dpService = app(DpCommitService::class);
        $autoDpNotes = $dpService->buildAutoDpNotes($companyId, Carbon::parse($dateString, $timezone));

        foreach ($eligibleAttendances as $attendance) {
            $dpService->attemptCommitFromAttendance($attendance, $actor, $autoDpNotes);
        }
    }

    /**
     * Synchronize uncommitted attendances when a holiday is removed, preserving committed ledger entries.
     */
    protected function syncAttendancesForHolidayRemoved(int $companyId, string $dateString): void
    {
        if (PublicHoliday::isHoliday($dateString, $companyId)) {
            return;
        }

        [$startBound, $endBound] = $this->resolveCompanyDayClockInBounds($dateString, $companyId);

        Attendance::withoutGlobalScopes()
            ->where('company_id', $companyId)
            ->whereBetween('clock_in_at', [$startBound, $endBound])
            ->whereNull('dp_committed_at')
            ->update(['is_provisional_dp' => false]);
    }

    /**
     * Register a new tenant company (Super Admin only: POST /admin/companies).
     */
    public function store(Request $request): RedirectResponse|JsonResponse
    {
        Gate::authorize('create', Company::class);

        if (! $request->has('geofence_radius') && $request->has('geofence_radius_meters')) {
            $request->merge([
                'geofence_radius' => $request->input('geofence_radius_meters'),
            ]);
        }

        $validated = $request->validate([
            'name' => ['required', 'string', 'max:150'],
            'code' => ['required', 'string', 'max:20', Rule::unique('companies', 'code')],
            'address' => ['nullable', 'string', 'max:255'],
            'latitude' => ['required', 'numeric', 'between:-90,90'],
            'longitude' => ['required', 'numeric', 'between:-180,180'],
            'geofence_radius' => ['nullable', 'integer', 'min:20', 'max:1000'],
            'timezone' => ['nullable', 'string', Rule::in(self::VALID_TIMEZONES)],
            'accent_color' => ['nullable', 'string', 'max:20'],
            'theme_color' => ['nullable', 'string', 'regex:/^#[0-9A-Fa-f]{6}$/'],
            'reset_theme_color' => ['nullable', 'boolean'],
            'allowed_email_domain' => ['nullable', 'string', 'max:100'],
            'photo_retention_months' => ['nullable', 'integer', Rule::in([1, 3, 6, 12])],
            'auto_logout_minutes' => ['nullable', 'integer', 'min:5', 'max:1440'],
            'storage_limit_mb' => ['nullable', 'integer', 'min:10', 'max:1048576'],
        ]);

        $radius = (int) ($validated['geofence_radius'] ?? 100);
        $timezone = $validated['timezone'] ?? 'Asia/Jakarta';

        $tenant = Company::create([
            'name' => trim($validated['name']),
            'code' => strtoupper(trim($validated['code'])),
            'address' => $validated['address'] ?? null,
            'latitude' => $validated['latitude'],
            'longitude' => $validated['longitude'],
            'geofence_radius' => $radius,
            'geofence_radius_meters' => $radius,
            'timezone' => $timezone,
            'accent_color' => $validated['accent_color'] ?? '#004F9F',
            'allowed_email_domain' => $validated['allowed_email_domain'] ?? null,
            'photo_retention_months' => (int) ($validated['photo_retention_months'] ?? 3),
            'auto_logout_minutes' => (int) ($validated['auto_logout_minutes'] ?? 30),
            'storage_limit_mb' => (int) ($validated['storage_limit_mb'] ?? 1024),
            'is_active' => true,
        ]);

        if ($request->wantsJson()) {
            return response()->json([
                'success' => true,
                'message' => __('company.tenant_created_successfully'),
                'company' => $tenant,
            ], 201);
        }

        return redirect()
            ->route('settings.company')
            ->with('success', __('company.tenant_created_successfully'));
    }
}
