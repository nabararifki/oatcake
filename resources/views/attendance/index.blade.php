<x-app-layout>
    <x-slot name="header">
        <div class="flex flex-col sm:flex-row sm:items-center sm:justify-between gap-3">
            <div>
                <h1 class="text-lg sm:text-xl font-bold text-ink tracking-tight">
                    {{ __('attendance.history_title') }}
                </h1>
                <p class="text-xs text-ink-muted mt-0.5">
                    {{ __('attendance.audit_log_subtitle') }}
                </p>
            </div>

            <div class="flex flex-wrap items-center gap-2 shrink-0">
                @if (! empty($todayHoliday))
                    <span class="inline-flex items-center gap-1.5 rounded-lg border border-purple-500/30 bg-purple-500/10 px-3 py-1.5 text-xs font-semibold text-purple-700 dark:text-purple-300">
                        <svg class="w-3.5 h-3.5 shrink-0" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                            <path d="M9.813 15.904L9 18.75l-.813-2.846a4.5 4.5 0 00-3.09-3.09L2.25 12l2.846-.813a4.5 4.5 0 003.09-3.09L9 5.25l.813 2.846a4.5 4.5 0 003.09 3.09L15.75 12l-2.846.813a4.5 4.5 0 00-3.09 3.09z" />
                        </svg>
                        <span>{{ __('attendance.holiday_detected') }}: {{ $todayHoliday->name }}</span>
                    </span>
                @endif

                @if ($todaySchedule && ! $todaySchedule->isOff())
                    <span class="inline-flex items-center gap-1.5 rounded-lg px-3 py-1.5 text-xs font-bold text-white shadow-2xs"
                          style="background-color: {{ $todaySchedule->shift?->color_badge ?? '#64748B' }};">
                        <span>{{ $todaySchedule->shift?->code ?? __('dashboard.custom_shift_code') }} — {{ $todaySchedule->shift?->name ?? __('dashboard.custom_shift_name') }}</span>
                        <span class="font-mono opacity-90">({{ substr($todaySchedule->getEffectiveStartTime(), 0, 5) }}–{{ substr($todaySchedule->getEffectiveEndTime(), 0, 5) }})</span>
                    </span>
                @endif

                <span class="inline-flex items-center gap-1.5 rounded-lg bg-surface-muted px-3 py-1.5 text-xs font-mono font-semibold text-ink border border-line">
                    <svg class="w-3.5 h-3.5 text-accent" xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24" stroke-width="2" stroke="currentColor">
                        <path stroke-linecap="round" stroke-linejoin="round" d="M15 10.5a3 3 0 1 1-6 0 3 3 0 0 1 6 0Z" />
                        <path stroke-linecap="round" stroke-linejoin="round" d="M19.5 10.5c0 7.142-7.5 11.25-7.5 11.25S4.5 17.642 4.5 10.5a7.5 7.5 0 1 1 15 0Z" />
                    </svg>
                    {{ __('attendance.radius_limit_label') }}: {{ $currentCompany?->geofence_radius ?? 100 }}m
                </span>
            </div>
        </div>
    </x-slot>

    <div class="space-y-5" x-data="{
        edit: { action: '', clockIn: '', clockOut: '', status: 'on_time', name: '', notes: '' },
        del: { action: '', name: '' },
        inspectPhoto: { url: '', title: '', name: '', time: '', distance: '' },
        exportBaseUrl: @js(route('attendance.export')),
        activeExportFilters: @js(array_filter(request()->only(['date_from', 'date_to', 'start_date', 'end_date', 'department_id', 'status', 'search']), static fn ($v) => $v !== null && $v !== '')),
        exportModal: {
            format: 'csv',
            includeDayOff: false,
            includeLeave: false,
            loading: false,
            error: '',
            dateFrom: '',
            dateTo: '',
            departmentLabel: '',
            statusLabel: '',
            search: ''
        },
        readActiveFilters() {
            const filters = {};
            const dateFromEl = document.getElementById('filter_date_from');
            const dateToEl = document.getElementById('filter_date_to');
            const deptEl = document.getElementById('filter_department_id');
            const statusEl = document.getElementById('filter_status');
            const searchEl = document.getElementById('filter_search');

            const rawFrom = dateFromEl ? dateFromEl.value.trim() : (this.activeExportFilters.date_from || this.activeExportFilters.start_date || '');
            const rawTo = dateToEl ? dateToEl.value.trim() : (this.activeExportFilters.date_to || this.activeExportFilters.end_date || '');
            const rawDept = deptEl ? deptEl.value.trim() : (this.activeExportFilters.department_id || '');
            const rawStatus = statusEl ? statusEl.value.trim() : (this.activeExportFilters.status || 'all');
            const rawSearch = searchEl ? searchEl.value.trim() : (this.activeExportFilters.search || '');

            if (rawFrom) filters.date_from = rawFrom;
            if (rawTo) filters.date_to = rawTo;
            if (rawDept) filters.department_id = rawDept;
            if (rawStatus && rawStatus !== 'all') filters.status = rawStatus;
            if (rawSearch) filters.search = rawSearch;

            this.exportModal.dateFrom = rawFrom;
            this.exportModal.dateTo = rawTo;
            this.exportModal.departmentLabel = deptEl && deptEl.selectedIndex >= 0
                ? deptEl.options[deptEl.selectedIndex].text.trim()
                : @js(__('attendance.filter_all_departments'));
            this.exportModal.statusLabel = statusEl && statusEl.selectedIndex >= 0
                ? statusEl.options[statusEl.selectedIndex].text.trim()
                : @js(__('attendance.filter_all_statuses'));
            this.exportModal.search = rawSearch;

            return filters;
        },
        openExportModal() {
            this.exportModal.format = 'csv';
            this.exportModal.includeDayOff = false;
            this.exportModal.includeLeave = false;
            this.exportModal.loading = false;
            this.exportModal.error = '';
            this.readActiveFilters();
            this.$dispatch('open-modal', 'attendance-export-modal');
        },
        async submitExport() {
            if (this.exportModal.loading) return;
            this.exportModal.loading = true;
            this.exportModal.error = '';

            try {
                const params = new URLSearchParams(this.readActiveFilters());
                params.set('format', this.exportModal.format || 'csv');
                params.set('include_day_off', this.exportModal.includeDayOff ? '1' : '0');
                params.set('include_leave', this.exportModal.includeLeave ? '1' : '0');

                const url = this.exportBaseUrl + '?' + params.toString();
                const response = await fetch(url, {
                    method: 'GET',
                    headers: {
                        'Accept': 'application/json, text/csv, application/pdf',
                        'X-Requested-With': 'XMLHttpRequest'
                    },
                    credentials: 'same-origin'
                });

                if (!response.ok) {
                    const fallbackServerMessage = @js(__('attendance.err_server_response', ['status' => '__STATUS__'])).replace('__STATUS__', String(response.status));
                    let message = fallbackServerMessage;
                    const contentType = response.headers.get('content-type') || '';

                    if (response.status === 401 || response.status === 419) {
                        message = @js(__('attendance.err_session_expired'));
                    } else if (contentType.includes('application/json')) {
                        try {
                            const data = await response.json();
                            if (data && data.errors) {
                                const firstKey = Object.keys(data.errors)[0];
                                if (firstKey && Array.isArray(data.errors[firstKey]) && data.errors[firstKey][0]) {
                                    message = data.errors[firstKey][0];
                                } else if (data.message) {
                                    message = data.message;
                                }
                            } else if (data && data.message) {
                                message = data.message;
                            }
                        } catch (_) {
                            message = fallbackServerMessage;
                        }
                    }

                    this.exportModal.error = message;
                    return;
                }

                const blob = await response.blob();
                const disposition = response.headers.get('content-disposition') || '';
                const filenameMatch = disposition.match(/filename\*?=(?:UTF-8'')?\x22?([^\x22;\n]+)\x22?/i)
                    || disposition.match(/filename=([^;\n]+)/i);
                let filename = 'attendance-report.' + (this.exportModal.format || 'csv');
                if (filenameMatch && filenameMatch[1]) {
                    filename = filenameMatch[1].trim().replace(/^['\x22]+|['\x22]+$/g, '');
                }

                const blobUrl = URL.createObjectURL(blob);
                const link = document.createElement('a');
                link.href = blobUrl;
                link.download = filename;
                document.body.appendChild(link);
                link.click();
                link.remove();
                setTimeout(() => URL.revokeObjectURL(blobUrl), 1500);

                this.$dispatch('close-modal', 'attendance-export-modal');
            } catch (err) {
                this.exportModal.error = @js(__('attendance.err_network'));
            } finally {
                this.exportModal.loading = false;
            }
        }
    }">
        @if (session('success'))
            <div class="bg-emerald-500/10 border border-emerald-500/20 text-emerald-700 dark:text-emerald-300 rounded-xl p-3.5 text-sm">
                {{ session('success') }}
            </div>
        @endif

        @if ($errors->any())
            <div class="bg-red-500/10 border border-red-500/20 text-red-700 dark:text-red-300 rounded-xl p-3.5 text-sm space-y-1">
                @foreach ($errors->all() as $error)
                    <p>{{ $error }}</p>
                @endforeach
            </div>
        @endif

        <!-- Bilah Filter Log Audit Presensi -->
        <div class="rounded-2xl border border-line bg-surface p-4 sm:p-5 shadow-2xs">
            <form method="GET" action="{{ route('attendance.index') }}" class="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-12 gap-3.5 items-end">
                <!-- Rentang Tanggal: Dari -->
                <div class="{{ $canSearchStaff ? 'lg:col-span-2' : 'lg:col-span-3' }} space-y-1">
                    <label for="filter_date_from" class="block text-2xs font-semibold uppercase tracking-wider text-ink-muted">
                        {{ __('attendance.filter_date_from') }}
                    </label>
                    <input type="date"
                           id="filter_date_from"
                           name="date_from"
                           value="{{ $filterDateFrom }}"
                           class="w-full rounded-xl border border-line bg-surface-muted px-3 py-2 text-xs font-mono text-ink focus:outline-none focus:ring-2 focus:ring-accent" />
                </div>

                <!-- Rentang Tanggal: Sampai -->
                <div class="{{ $canSearchStaff ? 'lg:col-span-2' : 'lg:col-span-3' }} space-y-1">
                    <label for="filter_date_to" class="block text-2xs font-semibold uppercase tracking-wider text-ink-muted">
                        {{ __('attendance.filter_date_to') }}
                    </label>
                    <input type="date"
                           id="filter_date_to"
                           name="date_to"
                           value="{{ $filterDateTo }}"
                           class="w-full rounded-xl border border-line bg-surface-muted px-3 py-2 text-xs font-mono text-ink focus:outline-none focus:ring-2 focus:ring-accent" />
                </div>

                <!-- Filter Departemen (Admin/SuperUser: Bebas pilih; Manager: Terkunci pada departemennya; User: Disembunyikan) -->
                @if ($canFilterDepartment)
                    <div class="lg:col-span-2 space-y-1">
                        <label for="filter_department_id" class="block text-2xs font-semibold uppercase tracking-wider text-ink-muted">
                            {{ __('attendance.filter_department') }}
                        </label>
                        <select id="filter_department_id"
                                name="department_id"
                                class="w-full rounded-xl border border-line bg-surface-muted px-3 py-2 text-xs text-ink focus:outline-none focus:ring-2 focus:ring-accent">
                            <option value="">{{ __('attendance.filter_all_departments') }}</option>
                            @foreach ($departments as $dept)
                                <option value="{{ $dept->id }}" @selected((string) $filterDepartmentId === (string) $dept->id)>
                                    {{ $dept->code }} — {{ $dept->name }}
                                </option>
                            @endforeach
                        </select>
                    </div>
                @elseif ($isManagerTier && $employee?->department)
                    <div class="lg:col-span-2 space-y-1">
                        <label class="block text-2xs font-semibold uppercase tracking-wider text-ink-muted">
                            {{ __('attendance.filter_department') }}
                        </label>
                        <select disabled
                                aria-label="{{ __('attendance.filter_department') }}"
                                class="w-full rounded-xl border border-line bg-surface-muted/60 px-3 py-2 text-xs font-semibold text-ink-muted cursor-not-allowed">
                            <option selected>{{ $employee->department->code }} — {{ $employee->department->name }}</option>
                        </select>
                    </div>
                @endif

                <!-- Filter Status Kehadiran -->
                <div class="{{ $canSearchStaff ? 'lg:col-span-2' : 'lg:col-span-4' }} space-y-1">
                    <label for="filter_status" class="block text-2xs font-semibold uppercase tracking-wider text-ink-muted">
                        {{ __('attendance.filter_status') }}
                    </label>
                    <select id="filter_status"
                            name="status"
                            class="w-full rounded-xl border border-line bg-surface-muted px-3 py-2 text-xs text-ink focus:outline-none focus:ring-2 focus:ring-accent">
                        <option value="all" @selected($filterStatus === 'all')>{{ __('attendance.filter_all_statuses') }}</option>
                        <option value="on_time" @selected($filterStatus === 'on_time')>{{ __('attendance.status_on_time') }}</option>
                        <option value="late" @selected($filterStatus === 'late')>{{ __('attendance.status_late') }}</option>
                        <option value="early_leave" @selected($filterStatus === 'early_leave')>{{ __('attendance.status_early_leave') }}</option>
                        <option value="pending_verification" @selected($filterStatus === 'pending_verification')>{{ __('attendance.status_pending_verification') }}</option>
                        <option value="rejected" @selected($filterStatus === 'rejected')>{{ __('attendance.status_rejected') }}</option>
                    </select>
                </div>

                <!-- Filter Pencarian Nama Staf (Hanya Manager / Admin / Super User / Super Admin) -->
                @if ($canSearchStaff)
                    <div class="lg:col-span-2 space-y-1">
                        <label for="filter_search" class="block text-2xs font-semibold uppercase tracking-wider text-ink-muted">
                            {{ __('attendance.filter_search_staff') }}
                        </label>
                        <input type="text"
                               id="filter_search"
                               name="search"
                               value="{{ $filterSearch }}"
                               placeholder="{{ __('attendance.filter_search_placeholder') }}"
                               class="w-full rounded-xl border border-line bg-surface-muted px-3 py-2 text-xs text-ink placeholder:text-ink-muted/70 focus:outline-none focus:ring-2 focus:ring-accent" />
                    </div>
                @endif

                <!-- Tombol Aksi Filter -->
                <div class="lg:col-span-2 flex items-center gap-2">
                    <button type="submit"
                            class="flex-1 inline-flex items-center justify-center gap-1.5 rounded-xl bg-accent px-3.5 py-2 text-xs font-bold text-white shadow-2xs hover:opacity-90 transition cursor-pointer">
                        <span>{{ __('attendance.btn_filter') }}</span>
                    </button>
                    <a href="{{ route('attendance.index') }}"
                       class="inline-flex items-center justify-center rounded-xl border border-line bg-surface px-3 py-2 text-xs font-semibold text-ink-muted hover:text-ink hover:bg-surface-muted transition">
                        {{ __('attendance.btn_reset_filter') }}
                    </a>
                </div>
            </form>

            <!-- Bar Utilitas Ekspor Laporan (CSV / PDF dengan Opsi Day Off & Cuti) -->
            <div class="mt-3 pt-3 border-t border-line flex flex-wrap items-center justify-between gap-2">
                <p class="text-2xs text-ink-muted">
                    {{ __('attendance.export_report') }}
                </p>
                <button type="button"
                        id="btn-open-attendance-export"
                        @click="openExportModal()"
                        class="inline-flex items-center justify-center gap-1.5 rounded-xl border border-accent/30 bg-accent/10 px-3.5 py-2 text-xs font-bold text-accent hover:bg-accent/15 transition cursor-pointer">
                    <svg class="w-4 h-4 shrink-0" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2" aria-hidden="true">
                        <path stroke-linecap="round" stroke-linejoin="round" d="M4 16v1a3 3 0 003 3h10a3 3 0 003-3v-1m-4-4l-4 4m0 0l-4-4m4 4V4" />
                    </svg>
                    <span>{{ __('attendance.btn_export') }}</span>
                </button>
            </div>
        </div>

        <!-- Tabel Log Audit Riwayat Presensi (.o-table) -->
        <div class="rounded-2xl border border-line bg-surface p-4 sm:p-5 shadow-2xs space-y-4">
            <x-ui.table :striped="true">
                <x-slot name="header">
                    <th>{{ __('attendance.col_date') }}</th>
                    @if ($showEmployeeColumn)
                        <th>{{ __('attendance.col_employee') }}</th>
                    @endif
                    <th>{{ __('attendance.filter_department') }}</th>
                    <th>{{ __('attendance.col_shift') }}</th>
                    <th>{{ __('attendance.col_clock_in') }}</th>
                    <th>{{ __('attendance.col_clock_out') }}</th>
                    <th>{{ __('attendance.col_photo_attendance') }}</th>
                    <th>{{ __('attendance.col_duration') }}</th>
                    <th>{{ __('attendance.col_status') }}</th>
                    <th>{{ __('attendance.col_distance') }}</th>
                    @if ($canManageAttendance ?? false)
                        <th>{{ __('attendance.col_actions_admin') }}</th>
                    @endif
                </x-slot>

                @forelse ($attendances as $record)
                    <tr>
                        <td class="font-mono text-xs text-ink whitespace-nowrap">
                            {{ $record->clock_in_at?->timezone('Asia/Jakarta')->format('Y-m-d') ?? '-' }}
                        </td>

                        @if ($showEmployeeColumn)
                            <td>
                                <div class="font-semibold text-xs text-ink">
                                    {{ $record->employee?->user?->name ?? '-' }}
                                </div>
                                <div class="text-2xs text-ink-muted">
                                    {{ $record->employee?->position ?? '-' }}
                                </div>
                            </td>
                        @endif

                        <td class="text-xs text-ink whitespace-nowrap">
                            @if ($record->employee?->department)
                                <span class="inline-flex items-center gap-1 rounded-md bg-surface-muted px-2 py-0.5 text-2xs font-mono font-bold text-ink border border-line">
                                    {{ $record->employee->department->code }}
                                </span>
                                <span class="text-2xs text-ink-muted ml-1 hidden sm:inline">
                                    {{ $record->employee->department->name }}
                                </span>
                            @else
                                <span class="text-ink-muted">—</span>
                            @endif
                        </td>

                        <td class="text-xs text-ink whitespace-nowrap">
                            @if ($record->workSchedule && ! $record->workSchedule->isOff())
                                <span class="inline-flex items-center gap-1.5 font-semibold">
                                    <span class="h-2 w-2 rounded-full shrink-0" style="background-color: {{ $record->workSchedule->shift?->color_badge ?? '#64748B' }};"></span>
                                    <span>{{ $record->workSchedule->shift?->code ?? __('dashboard.custom_shift_code') }}</span>
                                    <span class="font-mono text-2xs text-ink-muted">({{ substr($record->workSchedule->getEffectiveStartTime(), 0, 5) }}–{{ substr($record->workSchedule->getEffectiveEndTime(), 0, 5) }})</span>
                                </span>
                            @else
                                <span class="text-ink-muted">—</span>
                            @endif
                        </td>

                        <td class="font-mono text-xs text-ink whitespace-nowrap">
                            {{ $record->clock_in_at?->timezone('Asia/Jakarta')->format('H:i:s') ?? '-' }}
                        </td>

                        <td class="font-mono text-xs text-ink whitespace-nowrap">
                            {{ $record->clock_out_at?->timezone('Asia/Jakarta')->format('H:i:s') ?? '—' }}
                        </td>

                        <td class="whitespace-nowrap">
                            <div class="inline-flex items-center gap-2">
                                <!-- Swafoto Masuk -->
                                @if ($record->clock_in_photo_path || $record->proof_photo_path)
                                    <button type="button"
                                            @click="inspectPhoto = {
                                                url: {{ Js::from(route('attendance.proof', ['attendance' => $record->uuid, 'type' => 'clock_in'])) }},
                                                title: {{ Js::from(__('attendance.col_selfie_in')) }},
                                                name: {{ Js::from($record->employee?->user?->name ?? '-') }},
                                                time: {{ Js::from($record->clock_in_at?->timezone('Asia/Jakarta')->format('d/m/Y H:i:s') ?? '-') }},
                                                distance: {{ Js::from($record->clock_in_distance_meters !== null ? $record->clock_in_distance_meters . 'm' : '-') }}
                                            }; $dispatch('open-modal', 'inspect-attendance-photo-modal')"
                                            class="group inline-flex flex-col items-center cursor-pointer focus:outline-none"
                                            title="{{ __('attendance.col_selfie_in') }}">
                                        <img src="{{ route('attendance.proof', ['attendance' => $record->uuid, 'type' => 'clock_in']) }}"
                                             alt="{{ __('attendance.col_selfie_in') }}"
                                             loading="lazy"
                                             class="w-7 h-7 sm:w-8 sm:h-8 rounded-lg object-cover border border-line shadow-2xs group-hover:scale-105 transition" />
                                        <span class="text-3xs font-medium text-ink-muted mt-0.5">{{ __('attendance.col_selfie_in') }}</span>
                                    </button>
                                @elseif ($record->clock_in_at)
                                    <div class="inline-flex flex-col items-center" title="{{ __('attendance.photo_expired') }}">
                                        <span class="inline-flex items-center justify-center w-7 h-7 sm:w-8 sm:h-8 rounded-lg bg-surface-muted border border-line text-3xs text-ink-muted">
                                            <svg class="w-3.5 h-3.5" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.75" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                                                <path d="M18.364 18.364A9 9 0 005.636 5.636m12.728 12.728A9 9 0 015.636 5.636m12.728 12.728L5.636 5.636" />
                                            </svg>
                                        </span>
                                        <span class="text-3xs text-ink-muted mt-0.5">{{ __('attendance.col_selfie_in') }}</span>
                                    </div>
                                @endif

                                <!-- Swafoto Pulang -->
                                @if ($record->clock_out_photo_path)
                                    <button type="button"
                                            @click="inspectPhoto = {
                                                url: {{ Js::from(route('attendance.proof', ['attendance' => $record->uuid, 'type' => 'clock_out'])) }},
                                                title: {{ Js::from(__('attendance.col_selfie_out')) }},
                                                name: {{ Js::from($record->employee?->user?->name ?? '-') }},
                                                time: {{ Js::from($record->clock_out_at?->timezone('Asia/Jakarta')->format('d/m/Y H:i:s') ?? '-') }},
                                                distance: {{ Js::from($record->clock_out_distance_meters !== null ? $record->clock_out_distance_meters . 'm' : ($record->clock_in_distance_meters !== null ? $record->clock_in_distance_meters . 'm' : '-')) }}
                                            }; $dispatch('open-modal', 'inspect-attendance-photo-modal')"
                                            class="group inline-flex flex-col items-center cursor-pointer focus:outline-none"
                                            title="{{ __('attendance.col_selfie_out') }}">
                                        <img src="{{ route('attendance.proof', ['attendance' => $record->uuid, 'type' => 'clock_out']) }}"
                                             alt="{{ __('attendance.col_selfie_out') }}"
                                             loading="lazy"
                                             class="w-7 h-7 sm:w-8 sm:h-8 rounded-lg object-cover border border-line shadow-2xs group-hover:scale-105 transition" />
                                        <span class="text-3xs font-medium text-ink-muted mt-0.5">{{ __('attendance.col_selfie_out') }}</span>
                                    </button>
                                @elseif ($record->clock_out_at)
                                    <div class="inline-flex flex-col items-center" title="{{ __('attendance.photo_expired') }}">
                                        <span class="inline-flex items-center justify-center w-7 h-7 sm:w-8 sm:h-8 rounded-lg bg-surface-muted border border-line text-3xs text-ink-muted">
                                            <svg class="w-3.5 h-3.5" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.75" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                                                <path d="M18.364 18.364A9 9 0 005.636 5.636m12.728 12.728A9 9 0 015.636 5.636m12.728 12.728L5.636 5.636" />
                                            </svg>
                                        </span>
                                        <span class="text-3xs text-ink-muted mt-0.5">{{ __('attendance.col_selfie_out') }}</span>
                                    </div>
                                @endif
                            </div>
                        </td>

                        <td class="font-mono text-xs text-ink whitespace-nowrap">
                            {{ $record->clock_out_at ? $record->getWorkDurationInHours() . 'h' : '—' }}
                        </td>

                        <td class="whitespace-nowrap">
                            <div class="inline-flex flex-wrap items-center gap-1">
                                @if ($record->status === 'on_time')
                                    <span class="inline-flex items-center rounded-md bg-emerald-500/10 px-2 py-0.5 text-2xs font-semibold text-emerald-600 dark:text-emerald-400 border border-emerald-500/30">
                                        {{ __('attendance.status_on_time') }}
                                    </span>
                                @elseif ($record->status === 'late')
                                    <span class="inline-flex items-center gap-1 rounded-md bg-amber-500/10 px-2 py-0.5 text-2xs font-semibold text-amber-600 dark:text-amber-400 border border-amber-500/30">
                                        {{ __('attendance.status_late') }}
                                        @if ($record->late_minutes > 0)
                                            <span>({{ $record->late_minutes }}m)</span>
                                        @endif
                                    </span>
                                @elseif ($record->status === 'early_leave')
                                    <span class="inline-flex items-center rounded-md bg-amber-500/10 px-2 py-0.5 text-2xs font-semibold text-amber-600 dark:text-amber-400 border border-amber-500/30">
                                        {{ __('attendance.status_early_leave') }}
                                    </span>
                                @elseif ($record->status === 'pending_verification')
                                    <span class="inline-flex items-center gap-1 rounded-md bg-amber-500/10 px-2 py-0.5 text-2xs font-semibold text-amber-600 dark:text-amber-400 border border-amber-500/30">
                                        {{ __('attendance.status_pending_verification') }}
                                    </span>
                                @else
                                    <span class="inline-flex items-center rounded-md bg-red-500/10 px-2 py-0.5 text-2xs font-semibold text-red-600 dark:text-red-400 border border-red-500/30">
                                        {{ __('attendance.status_rejected') }}
                                    </span>
                                @endif

                                @if ($record->is_provisional_dp)
                                    @if ($record->isDpCommitted())
                                        <span title="{{ __('attendance.tooltip_dp_committed') }}"
                                              class="inline-flex items-center gap-1 px-2 py-0.5 rounded-full text-3xs font-semibold bg-emerald-500/10 text-emerald-700 dark:text-emerald-300 border border-emerald-500/20">
                                            <svg class="w-3.5 h-3.5 shrink-0" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                                                <path d="M9.813 15.904L9 18.75l-.813-2.846a4.5 4.5 0 00-3.09-3.09L2.25 12l2.846-.813a4.5 4.5 0 003.09-3.09L9 5.25l.813 2.846a4.5 4.5 0 003.09 3.09L15.75 12l-2.846.813a4.5 4.5 0 00-3.09 3.09z" />
                                            </svg>
                                            <span>{{ __('attendance.badge_dp_committed') }}</span>
                                        </span>
                                    @else
                                        <span title="{{ __('attendance.tooltip_provisional_dp') }}"
                                              class="inline-flex items-center gap-1 px-2 py-0.5 rounded-full text-3xs font-semibold bg-purple-500/10 text-purple-700 dark:text-purple-300 border border-purple-500/20">
                                            <svg class="w-3.5 h-3.5 shrink-0" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                                                <path d="M9.813 15.904L9 18.75l-.813-2.846a4.5 4.5 0 00-3.09-3.09L2.25 12l2.846-.813a4.5 4.5 0 003.09-3.09L9 5.25l.813 2.846a4.5 4.5 0 003.09 3.09L15.75 12l-2.846.813a4.5 4.5 0 00-3.09 3.09z" />
                                            </svg>
                                            <span>{{ __('attendance.badge_provisional_dp') }}</span>
                                        </span>
                                    @endif
                                @endif
                            </div>
                        </td>

                        <td class="font-mono text-xs text-ink-muted whitespace-nowrap">
                            @if ($record->clock_in_distance_meters !== null)
                                <span class="{{ $record->is_outside_geofence ? 'text-amber-600 dark:text-amber-400 font-semibold' : 'text-ink-muted' }}">
                                    {{ $record->clock_in_distance_meters }}m
                                </span>
                            @else
                                <span>—</span>
                            @endif
                        </td>

                        @if ($canManageAttendance ?? false)
                            <td class="whitespace-nowrap">
                                <div class="inline-flex items-center gap-1.5">
                                    <button type="button"
                                            @click="edit = {
                                                action: {{ Js::from(route('attendance.update', $record->uuid)) }},
                                                clockIn: {{ Js::from($record->clock_in_at?->timezone('Asia/Jakarta')->format('Y-m-d\TH:i:s')) }},
                                                clockOut: {{ Js::from($record->clock_out_at?->timezone('Asia/Jakarta')->format('Y-m-d\TH:i:s') ?? '') }},
                                                status: {{ Js::from($record->status) }},
                                                name: {{ Js::from($record->employee?->user?->name ?? '') }},
                                                notes: ''
                                            }; $dispatch('open-modal', 'edit-attendance-modal')"
                                            class="rounded-lg border border-line bg-surface px-2.5 py-1 text-2xs font-semibold text-ink hover:bg-surface-muted transition cursor-pointer">
                                        {{ __('attendance.btn_edit') }}
                                    </button>
                                    <button type="button"
                                            @click="del = {
                                                action: {{ Js::from(route('attendance.destroy', $record->uuid)) }},
                                                name: {{ Js::from($record->employee?->user?->name ?? '') }}
                                            }; $dispatch('open-modal', 'delete-attendance-modal')"
                                            class="rounded-lg border border-red-500/30 bg-red-500/10 px-2.5 py-1 text-2xs font-semibold text-red-600 dark:text-red-400 hover:bg-red-500/20 transition cursor-pointer">
                                        {{ __('attendance.btn_delete') }}
                                    </button>
                                </div>
                            </td>
                        @endif
                    </tr>
                @empty
                    <tr>
                        <td colspan="{{ ($showEmployeeColumn ? 10 : 9) + (($canManageAttendance ?? false) ? 1 : 0) }}" class="py-8 text-center text-xs text-ink-muted">
                            {{ __('attendance.history_empty') }}
                        </td>
                    </tr>
                @endforelse
            </x-ui.table>

            @if ($attendances->hasPages())
                <div class="pt-3 border-t border-line">
                    {{ $attendances->links() }}
                </div>
            @endif
        </div>

        @if ($canManageAttendance ?? false)
            <x-ui.modal name="edit-attendance-modal" :title="__('attendance.modal_edit_attendance_title')" maxWidth="lg">
                <form method="POST" :action="edit.action" class="space-y-4">
                    @csrf
                    @method('PUT')
                    <p class="text-xs font-semibold text-ink" x-text="edit.name"></p>

                    <div class="space-y-1.5">
                        <label class="block text-xs font-semibold text-ink">{{ __('attendance.col_clock_in') }}</label>
                        <input type="datetime-local" step="1" x-model="edit.clockIn" required
                               class="w-full rounded-xl border border-line bg-surface-muted px-3 py-2 text-xs font-mono text-ink focus:outline-none focus:ring-2 focus:ring-accent" />
                        <input type="hidden" name="clock_in_at" :value="edit.clockIn ? (() => { const v = edit.clockIn.replace('T', ' ').replace(/\.\d+$/, ''); return v.length === 16 ? v + ':00' : v; })() : ''" />
                    </div>

                    <div class="space-y-1.5">
                        <label class="block text-xs font-semibold text-ink">{{ __('attendance.col_clock_out') }}</label>
                        <input type="datetime-local" step="1" x-model="edit.clockOut"
                               class="w-full rounded-xl border border-line bg-surface-muted px-3 py-2 text-xs font-mono text-ink focus:outline-none focus:ring-2 focus:ring-accent" />
                        <input type="hidden" name="clock_out_at" :value="edit.clockOut ? (() => { const v = edit.clockOut.replace('T', ' ').replace(/\.\d+$/, ''); return v.length === 16 ? v + ':00' : v; })() : ''" />
                    </div>

                    <div class="space-y-1.5">
                        <label for="edit_attendance_status" class="block text-xs font-semibold text-ink">{{ __('attendance.col_status') }}</label>
                        <select id="edit_attendance_status" name="status" x-model="edit.status" required
                                class="w-full rounded-xl border border-line bg-surface-muted px-3 py-2 text-xs text-ink focus:outline-none focus:ring-2 focus:ring-accent">
                            <option value="on_time">{{ __('attendance.status_on_time') }}</option>
                            <option value="late">{{ __('attendance.status_late') }}</option>
                            <option value="early_leave">{{ __('attendance.status_early_leave') }}</option>
                            <option value="pending_verification">{{ __('attendance.status_pending_verification') }}</option>
                            <option value="rejected">{{ __('attendance.status_rejected') }}</option>
                        </select>
                    </div>

                    <div class="space-y-1.5">
                        <label for="edit_attendance_notes" class="block text-xs font-semibold text-ink">{{ __('attendance.correction_notes_label') }}</label>
                        <textarea id="edit_attendance_notes" name="notes" x-model="edit.notes" rows="3" maxlength="500"
                                  class="w-full rounded-xl border border-line bg-surface-muted px-3 py-2 text-xs text-ink focus:outline-none focus:ring-2 focus:ring-accent"></textarea>
                    </div>

                    <div class="pt-2 flex items-center justify-end gap-2">
                        <button type="button" @click="$dispatch('close-modal', 'edit-attendance-modal')"
                                class="rounded-xl border border-line bg-surface px-4 py-2 text-xs font-semibold text-ink hover:bg-surface-muted transition cursor-pointer">
                            {{ __('common.cancel') }}
                        </button>
                        <button type="submit"
                                class="rounded-xl bg-accent px-4 py-2 text-xs font-bold text-white shadow-sm hover:opacity-95 transition cursor-pointer">
                            {{ __('attendance.btn_save_correction') }}
                        </button>
                    </div>
                </form>
            </x-ui.modal>

            <x-ui.modal name="delete-attendance-modal" :title="__('attendance.modal_delete_attendance_title')" maxWidth="md">
                <form method="POST" :action="del.action" class="space-y-4">
                    @csrf
                    @method('DELETE')
                    <p class="text-xs font-semibold text-ink" x-text="del.name"></p>
                    <p class="text-sm text-red-600 dark:text-red-400">{{ __('attendance.modal_delete_attendance_desc') }}</p>
                    <div class="pt-2 flex items-center justify-end gap-2">
                        <button type="button" @click="$dispatch('close-modal', 'delete-attendance-modal')"
                                class="rounded-xl border border-line bg-surface px-4 py-2 text-xs font-semibold text-ink hover:bg-surface-muted transition cursor-pointer">
                            {{ __('common.cancel') }}
                        </button>
                        <button type="submit"
                                class="rounded-xl bg-red-600 px-4 py-2 text-xs font-bold text-white shadow-sm hover:bg-red-700 transition cursor-pointer">
                            {{ __('attendance.btn_delete') }}
                        </button>
                    </div>
                </form>
            </x-ui.modal>
        @endif

        <!-- Modal Ekspor Riwayat Presensi (CSV & PDF) -->
        <x-ui.modal name="attendance-export-modal" :title="__('attendance.modal_export_title')" maxWidth="lg">
            <form @submit.prevent="submitExport()" class="space-y-4">
                <p class="text-xs text-ink-muted">
                    {{ __('attendance.modal_export_desc') }}
                </p>

                <!-- Ringkasan Filter Aktif -->
                <div class="rounded-xl border border-line bg-surface-muted/60 p-3 space-y-1.5 text-xs">
                    <div class="text-2xs font-bold uppercase tracking-wider text-ink-muted">
                        {{ __('attendance.export_active_filters_label') }}
                    </div>
                    <div class="grid grid-cols-1 sm:grid-cols-2 gap-1.5 text-2xs text-ink">
                        <div>
                            <span class="text-ink-muted">{{ __('attendance.pdf_period_label') }}:</span>
                            <span class="font-mono font-semibold" x-text="(exportModal.dateFrom || exportModal.dateTo) ? ((exportModal.dateFrom || '…') + ' — ' + (exportModal.dateTo || '…')) : @js(__('attendance.pdf_all_dates'))"></span>
                        </div>
                        <div>
                            <span class="text-ink-muted">{{ __('attendance.pdf_department_label') }}:</span>
                            <span class="font-semibold" x-text="exportModal.departmentLabel"></span>
                        </div>
                        <div>
                            <span class="text-ink-muted">{{ __('attendance.pdf_status_label') }}:</span>
                            <span class="font-semibold" x-text="exportModal.statusLabel"></span>
                        </div>
                        <template x-if="exportModal.search">
                            <div>
                                <span class="text-ink-muted">{{ __('attendance.filter_search_staff') }}:</span>
                                <span class="font-semibold" x-text="exportModal.search"></span>
                            </div>
                        </template>
                    </div>
                    <p class="text-2xs text-ink-muted pt-1 border-t border-line/60">
                        {{ __('attendance.export_current_month_note') }}
                    </p>
                </div>

                <!-- Pilihan Format: CSV (Default) / PDF -->
                <div class="space-y-2">
                    <div class="text-xs font-semibold text-ink">
                        {{ __('attendance.export_format_label') }}
                    </div>
                    <div class="grid grid-cols-1 sm:grid-cols-2 gap-2.5">
                        <label :class="exportModal.format === 'csv' ? 'border-accent bg-accent/10 ring-1 ring-accent/40' : 'border-line bg-surface hover:bg-surface-muted/60'"
                               class="flex items-start gap-2.5 rounded-xl border p-3 cursor-pointer transition">
                            <input type="radio"
                                   name="export_format"
                                   value="csv"
                                   x-model="exportModal.format"
                                   class="mt-0.5 border-line-strong text-accent focus:ring-accent" />
                            <span class="min-w-0">
                                <span class="block text-xs font-bold text-ink">{{ __('attendance.export_format_csv_title') }}</span>
                                <span class="block text-2xs text-ink-muted mt-0.5">{{ __('attendance.export_format_csv_desc') }}</span>
                            </span>
                        </label>

                        <label :class="exportModal.format === 'pdf' ? 'border-accent bg-accent/10 ring-1 ring-accent/40' : 'border-line bg-surface hover:bg-surface-muted/60'"
                               class="flex items-start gap-2.5 rounded-xl border p-3 cursor-pointer transition">
                            <input type="radio"
                                   name="export_format"
                                   value="pdf"
                                   x-model="exportModal.format"
                                   class="mt-0.5 border-line-strong text-accent focus:ring-accent" />
                            <span class="min-w-0">
                                <span class="block text-xs font-bold text-ink">{{ __('attendance.export_format_pdf_title') }}</span>
                                <span class="block text-2xs text-ink-muted mt-0.5">{{ __('attendance.export_format_pdf_desc', ['max' => \App\Services\AttendanceExportService::MAX_PDF_ROWS]) }}</span>
                            </span>
                        </label>
                    </div>
                </div>

                <!-- Opsi Checkbox Tambahan (Default Tidak Tercentang) -->
                <div class="space-y-2">
                    <div class="text-xs font-semibold text-ink">
                        {{ __('attendance.export_options_label') }}
                    </div>

                    <label class="flex items-start gap-2.5 rounded-xl border border-line bg-surface hover:bg-surface-muted/50 p-3 cursor-pointer transition">
                        <input type="checkbox"
                               id="export_include_day_off"
                               name="include_day_off"
                               x-model="exportModal.includeDayOff"
                               class="mt-0.5 rounded border-line-strong bg-surface text-accent focus:ring-accent" />
                        <span class="min-w-0">
                            <span class="block text-xs font-semibold text-ink">{{ __('attendance.export_include_day_off_label') }}</span>
                            <span class="block text-2xs text-ink-muted mt-0.5">{{ __('attendance.export_include_day_off_desc') }}</span>
                        </span>
                    </label>

                    <label class="flex items-start gap-2.5 rounded-xl border border-line bg-surface hover:bg-surface-muted/50 p-3 cursor-pointer transition">
                        <input type="checkbox"
                               id="export_include_leave"
                               name="include_leave"
                               x-model="exportModal.includeLeave"
                               class="mt-0.5 rounded border-line-strong bg-surface text-accent focus:ring-accent" />
                        <span class="min-w-0">
                            <span class="block text-xs font-semibold text-ink">{{ __('attendance.export_include_leave_label') }}</span>
                            <span class="block text-2xs text-ink-muted mt-0.5">{{ __('attendance.export_include_leave_desc') }}</span>
                        </span>
                    </label>
                </div>

                <!-- Alert Validasi / Error HTTP 422 -->
                <template x-if="exportModal.error">
                    <div role="alert"
                         class="rounded-xl border border-red-500/30 bg-red-500/10 px-3.5 py-2.5 text-xs font-medium text-red-700 dark:text-red-300"
                         x-text="exportModal.error"></div>
                </template>

                <div class="pt-2 border-t border-line flex items-center justify-end gap-2">
                    <button type="button"
                            @click="$dispatch('close-modal', 'attendance-export-modal')"
                            :disabled="exportModal.loading"
                            class="rounded-xl border border-line bg-surface px-4 py-2 text-xs font-semibold text-ink hover:bg-surface-muted disabled:opacity-50 transition cursor-pointer">
                        {{ __('common.cancel') }}
                    </button>
                    <button type="submit"
                            :disabled="exportModal.loading"
                            class="inline-flex items-center gap-1.5 rounded-xl bg-accent px-4 py-2 text-xs font-bold text-white shadow-sm hover:opacity-95 disabled:opacity-60 transition cursor-pointer">
                        <template x-if="exportModal.loading">
                            <svg class="w-3.5 h-3.5 animate-spin shrink-0" xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24" aria-hidden="true">
                                <circle class="opacity-25" cx="12" cy="12" r="10" stroke="currentColor" stroke-width="4"></circle>
                                <path class="opacity-75" fill="currentColor" d="M4 12a8 8 0 018-8V0C5.373 0 0 5.373 0 12h4zm2 5.291A7.962 7.962 0 014 12H0c0 3.042 1.135 5.824 3 7.938l3-2.647z"></path>
                            </svg>
                        </template>
                        <span x-text="exportModal.loading ? @js(__('attendance.export_downloading')) : @js(__('attendance.btn_download_export'))"></span>
                    </button>
                </div>
            </form>
        </x-ui.modal>

        <!-- Modal Inspeksi Swafoto Resolusi Penuh -->
        <x-ui.modal name="inspect-attendance-photo-modal" :title="__('attendance.modal_inspect_selfie_title')" maxWidth="md">
            <div class="space-y-4">
                <div class="text-center">
                    <template x-if="inspectPhoto.url">
                        <img :src="inspectPhoto.url"
                             :alt="inspectPhoto.title"
                             class="mx-auto max-h-80 w-auto rounded-2xl object-cover border border-line shadow-md" />
                    </template>
                </div>

                <div class="rounded-xl bg-surface-muted/60 border border-line p-3 text-xs space-y-1.5">
                    <div class="flex items-center justify-between">
                        <span class="text-ink-muted font-medium">{{ __('attendance.col_employee') }}</span>
                        <span class="font-bold text-ink" x-text="inspectPhoto.name"></span>
                    </div>
                    <div class="flex items-center justify-between">
                        <span class="text-ink-muted font-medium" x-text="inspectPhoto.title"></span>
                        <span class="font-mono text-ink" x-text="inspectPhoto.time"></span>
                    </div>
                    <div class="flex items-center justify-between">
                        <span class="text-ink-muted font-medium">{{ __('attendance.col_distance') }}</span>
                        <span class="font-mono text-ink" x-text="inspectPhoto.distance"></span>
                    </div>
                </div>

                <div class="pt-2 flex justify-end">
                    <button type="button"
                            @click="$dispatch('close-modal', 'inspect-attendance-photo-modal')"
                            class="rounded-xl border border-line bg-surface px-4 py-2 text-xs font-semibold text-ink hover:bg-surface-muted transition cursor-pointer">
                        {{ __('common.close') }}
                    </button>
                </div>
            </div>
        </x-ui.modal>
    </div>
</x-app-layout>
