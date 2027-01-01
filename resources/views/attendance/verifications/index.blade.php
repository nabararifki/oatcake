<x-app-layout>
    <x-slot name="header">
        <div class="flex flex-col sm:flex-row sm:items-center sm:justify-between gap-3">
            <div>
                <h1 class="text-lg sm:text-xl font-bold text-ink tracking-tight">
                    {{ __('attendance.verifications_title') }}
                </h1>
                <p class="text-xs text-ink-muted mt-0.5">
                    {{ __('attendance.verifications_subtitle') }}
                </p>
            </div>

            <!-- Statistik Ringkas Verifikasi -->
            <div class="flex flex-wrap items-center gap-2 shrink-0">
                <div class="inline-flex items-center gap-2 rounded-xl border border-amber-500/30 bg-amber-500/10 px-3 py-1.5 text-xs">
                    <span class="font-medium text-amber-700 dark:text-amber-300">{{ __('attendance.stat_pending') }}:</span>
                    <span class="font-mono font-bold text-amber-700 dark:text-amber-300">{{ $stats['pending'] ?? 0 }}</span>
                </div>
                <div class="inline-flex items-center gap-2 rounded-xl border border-emerald-500/30 bg-emerald-500/10 px-3 py-1.5 text-xs">
                    <span class="font-medium text-emerald-700 dark:text-emerald-300">{{ __('attendance.stat_approved_today') }}:</span>
                    <span class="font-mono font-bold text-emerald-700 dark:text-emerald-300">{{ $stats['approved_today'] ?? 0 }}</span>
                </div>
                <div class="inline-flex items-center gap-2 rounded-xl border border-red-500/30 bg-red-500/10 px-3 py-1.5 text-xs">
                    <span class="font-medium text-red-700 dark:text-red-300">{{ __('attendance.stat_rejected_today') }}:</span>
                    <span class="font-mono font-bold text-red-700 dark:text-red-300">{{ $stats['rejected_today'] ?? 0 }}</span>
                </div>
            </div>
        </div>
    </x-slot>

    @php
        $companyLat = (float) ($currentCompany?->latitude ?? -7.9048250);
        $companyLon = (float) ($currentCompany?->longitude ?? 110.0572110);
        $radiusLimit = (int) ($currentCompany?->geofence_radius ?? $currentCompany?->geofence_radius_meters ?? 100);
        $companyName = $currentCompany?->name ?? 'Novotel YIA';
    @endphp

    <div x-data="attendanceVerificationConsole({
            companyLat: {{ Js::from($companyLat) }},
            companyLon: {{ Js::from($companyLon) }},
            radiusLimit: {{ Js::from($radiusLimit) }},
            companyName: {{ Js::from($companyName) }},
            csrfToken: {{ Js::from(csrf_token()) }},
            hotelCenterLabel: {{ Js::from(__('attendance.hotel_center_label')) }},
            staffLocationLabel: {{ Js::from(__('attendance.staff_location_label')) }},
            eventClockInLabel: {{ Js::from(__('attendance.event_clock_in')) }},
            eventClockOutLabel: {{ Js::from(__('attendance.event_clock_out')) }},
            errVerificationFailed: {{ Js::from(__('attendance.err_verification_failed')) }},
            errValidation: {{ Js::from(__('attendance.err_validation')) }},
            errNetwork: {{ Js::from(__('attendance.err_network')) }},
        })"
        class="space-y-5">

        <!-- Feedback Alert Banner -->
        <div x-show="feedbackMessage !== ''"
             x-cloak
             x-transition
             :class="feedbackSuccess
                 ? 'border-emerald-500/30 bg-emerald-500/10 text-emerald-700 dark:text-emerald-300'
                 : 'border-red-500/30 bg-red-500/10 text-red-700 dark:text-red-300'"
             class="rounded-xl border px-4 py-3 text-xs sm:text-sm font-medium flex items-center justify-between gap-3">
            <span x-text="feedbackMessage"></span>
            <button type="button" @click="feedbackMessage = ''" class="text-ink-muted hover:text-ink">
                <svg class="w-4 h-4" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                    <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M6 18L18 6M6 6l12 12" />
                </svg>
            </button>
        </div>

        <!-- Bilah Filter Antrean Verifikasi -->
        <div class="rounded-2xl border border-line bg-surface p-4 shadow-2xs">
            <form method="GET" action="{{ route('attendance.verifications.index') }}" class="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-5 gap-3 items-end">
                <div>
                    <label for="status" class="block text-2xs font-semibold text-ink-muted uppercase tracking-wider mb-1">
                        {{ __('attendance.filter_status') }}
                    </label>
                    <select id="status" name="status" class="w-full rounded-xl border border-line bg-surface-muted px-3 py-2 text-xs text-ink focus:outline-none focus:ring-1 focus:ring-accent">
                        <option value="pending_verification" @selected(($filters['status'] ?? '') === 'pending_verification')>
                            {{ __('attendance.status_pending_verification') }}
                        </option>
                        <option value="all" @selected(($filters['status'] ?? '') === 'all')>
                            {{ __('attendance.filter_status_all') }}
                        </option>
                        <option value="rejected" @selected(($filters['status'] ?? '') === 'rejected')>
                            {{ __('attendance.status_rejected') }}
                        </option>
                    </select>
                </div>

                @if (! auth()->user()->isSupervisorOrManager())
                    <div>
                        <label for="department_id" class="block text-2xs font-semibold text-ink-muted uppercase tracking-wider mb-1">
                            {{ __('attendance.filter_department') }}
                        </label>
                        <select id="department_id" name="department_id" class="w-full rounded-xl border border-line bg-surface-muted px-3 py-2 text-xs text-ink focus:outline-none focus:ring-1 focus:ring-accent">
                            <option value="">{{ __('attendance.filter_all_departments') }}</option>
                            @foreach ($departments as $dept)
                                <option value="{{ $dept->id }}" @selected((int) ($filters['department_id'] ?? 0) === (int) $dept->id)>
                                    {{ $dept->code }} — {{ $dept->name }}
                                </option>
                            @endforeach
                        </select>
                    </div>
                @endif

                <div>
                    <label for="date_from" class="block text-2xs font-semibold text-ink-muted uppercase tracking-wider mb-1">
                        {{ __('attendance.filter_date_from') }}
                    </label>
                    <input type="date" id="date_from" name="date_from" value="{{ $filters['date_from'] ?? '' }}"
                           class="w-full rounded-xl border border-line bg-surface-muted px-3 py-2 text-xs text-ink focus:outline-none focus:ring-1 focus:ring-accent" />
                </div>

                <div>
                    <label for="date_to" class="block text-2xs font-semibold text-ink-muted uppercase tracking-wider mb-1">
                        {{ __('attendance.filter_date_to') }}
                    </label>
                    <input type="date" id="date_to" name="date_to" value="{{ $filters['date_to'] ?? '' }}"
                           class="w-full rounded-xl border border-line bg-surface-muted px-3 py-2 text-xs text-ink focus:outline-none focus:ring-1 focus:ring-accent" />
                </div>

                <div>
                    <button type="submit" class="w-full rounded-xl bg-accent px-4 py-2 text-xs font-bold text-accent-fg shadow-2xs hover:opacity-95 transition cursor-pointer">
                        {{ __('attendance.btn_filter') }}
                    </button>
                </div>
            </form>
        </div>

        <!-- Tabel Antrean Presensi Dinas Luar -->
        <div class="rounded-2xl border border-line bg-surface p-4 sm:p-5 shadow-2xs">
            <x-ui.table :striped="true">
                <x-slot name="header">
                    <th>{{ __('attendance.col_photo') }}</th>
                    <th>{{ __('attendance.col_employee') }}</th>
                    <th>{{ __('attendance.col_department_shift') }}</th>
                    <th>{{ __('attendance.col_submitted_at') }}</th>
                    <th>{{ __('attendance.col_outside_assignment') }}</th>
                    <th>{{ __('attendance.col_geodesic_deviation') }}</th>
                    <th>{{ __('attendance.col_status') }}</th>
                    <th>{{ __('attendance.col_actions') }}</th>
                </x-slot>

                @forelse ($attendances as $item)
                    @php
                        $modalPayload = $verificationPayloads[$item->id];
                        $empName = $modalPayload['employee_name'];
                        $empPos = $modalPayload['employee_position'];
                        $deptName = $item->employee?->department?->name ?? '—';
                        $deptCode = $item->employee?->department?->code ?? '';
                        $shiftLabel = $modalPayload['shift_label'];
                        $categoryLabel = $modalPayload['category_label'];
                        $violationSource = $modalPayload['violation_source'];
                        $violationBadgeLabel = $modalPayload['violation_badge_label'];
                        $primaryTime = $modalPayload['primary_time'];
                        $primaryEventLabel = $modalPayload['primary_event_label'];
                        $primaryDistanceLabel = $modalPayload['primary_distance_label'];
                        $primaryPhotoUrl = $modalPayload['primary_photo_url'];
                        $hasProofPhoto = filled($primaryPhotoUrl);
                        $violationBadgeClasses = in_array($violationSource, ['clock_out', 'both'], true)
                            ? 'bg-red-500/10 text-red-700 dark:text-red-300 border-red-500/30'
                            : 'bg-amber-500/10 text-amber-700 dark:text-amber-300 border-amber-500/30';
                    @endphp
                    <tr>
                        <td>
                            <button type="button"
                                    @click="openSpatialModal({{ Js::from($modalPayload) }})"
                                    class="flex items-center justify-center w-11 h-11 rounded-lg overflow-hidden border border-line bg-surface-muted hover:ring-2 hover:ring-accent transition cursor-pointer">
                                @if ($hasProofPhoto)
                                    <img src="{{ $primaryPhotoUrl }}"
                                         alt="{{ $empName }} — {{ $primaryEventLabel }}"
                                         loading="lazy"
                                         class="w-full h-full object-cover" />
                                @else
                                    <svg class="w-5 h-5 text-ink-muted" xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24" stroke-width="1.75" stroke="currentColor" aria-hidden="true">
                                        <path stroke-linecap="round" stroke-linejoin="round" d="M12 6v6h4.5m4.5 0a9 9 0 1 1-18 0 9 9 0 0 1 18 0Z" />
                                    </svg>
                                @endif
                            </button>
                        </td>
                        <td>
                            <div class="font-semibold text-xs text-ink">{{ $empName }}</div>
                            <div class="text-2xs text-ink-muted">{{ $empPos }}</div>
                        </td>
                        <td>
                            <div class="text-xs font-semibold text-ink">{{ $deptCode ?: $deptName }}</div>
                            <div class="text-2xs font-mono text-ink-muted">{{ $shiftLabel }}</div>
                            @if ($item->is_provisional_dp)
                                @if ($item->isDpCommitted())
                                    <span title="{{ __('attendance.tooltip_dp_committed') }}"
                                          class="inline-flex items-center gap-1 px-2 py-0.5 rounded-full text-3xs font-semibold bg-emerald-500/10 text-emerald-700 dark:text-emerald-300 border border-emerald-500/20 mt-1">
                                        <svg class="w-3.5 h-3.5 shrink-0" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                                            <path d="M9.813 15.904L9 18.75l-.813-2.846a4.5 4.5 0 00-3.09-3.09L2.25 12l2.846-.813a4.5 4.5 0 003.09-3.09L9 5.25l.813 2.846a4.5 4.5 0 003.09 3.09L15.75 12l-2.846.813a4.5 4.5 0 00-3.09 3.09z" />
                                        </svg>
                                        <span>{{ __('attendance.badge_dp_committed') }}</span>
                                    </span>
                                @else
                                    <span title="{{ __('attendance.tooltip_provisional_dp') }}"
                                          class="inline-flex items-center gap-1 px-2 py-0.5 rounded-full text-3xs font-semibold bg-purple-500/10 text-purple-700 dark:text-purple-300 border border-purple-500/20 mt-1">
                                        <svg class="w-3.5 h-3.5 shrink-0" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                                            <path d="M9.813 15.904L9 18.75l-.813-2.846a4.5 4.5 0 00-3.09-3.09L2.25 12l2.846-.813a4.5 4.5 0 003.09-3.09L9 5.25l.813 2.846a4.5 4.5 0 003.09 3.09L15.75 12l-2.846.813a4.5 4.5 0 00-3.09 3.09z" />
                                        </svg>
                                        <span>{{ __('attendance.badge_provisional_dp') }}</span>
                                    </span>
                                @endif
                            @endif
                        </td>
                        <td class="font-mono text-xs text-ink">
                            <div>{{ $primaryTime }}</div>
                            @if (in_array($violationSource, ['clock_out', 'both'], true) && $modalPayload['clock_in_at_formatted'])
                                <span class="block text-2xs font-sans text-ink-muted">
                                    {{ __('attendance.event_clock_in') }}: <span class="font-mono">{{ substr($modalPayload['clock_in_at_formatted'], 11, 8) }}</span>
                                </span>
                            @endif
                            @if ($item->late_minutes > 0)
                                <span class="block text-2xs text-amber-600 dark:text-amber-400">
                                    (+{{ $item->late_minutes }}m)
                                </span>
                            @endif
                        </td>
                        <td>
                            <div class="text-xs font-semibold text-ink">{{ $item->outside_location_name ?? '—' }}</div>
                            <div class="text-2xs text-ink-muted">{{ $categoryLabel }}</div>
                        </td>
                        <td>
                            <div class="flex flex-col items-start gap-1">
                                <span class="inline-flex items-center rounded-md bg-surface-muted px-2 py-0.5 font-mono text-2xs font-semibold text-ink border border-line">
                                    {{ $primaryDistanceLabel }}
                                </span>
                                <span class="inline-flex items-center rounded-md border px-2 py-0.5 text-3xs font-semibold {{ $violationBadgeClasses }}">
                                    {{ $violationBadgeLabel }}
                                </span>
                                @if ($violationSource === 'both' && $modalPayload['clock_in_distance_label'])
                                    <span class="text-3xs font-mono text-ink-muted">
                                        {{ __('attendance.event_clock_in') }}: {{ $modalPayload['clock_in_distance_label'] }}
                                    </span>
                                @endif
                            </div>
                        </td>
                        <td>
                            @if ($item->status === 'pending_verification')
                                <span class="inline-flex items-center rounded-md bg-amber-500/10 px-2 py-0.5 text-2xs font-semibold text-amber-600 dark:text-amber-400 border border-amber-500/30">
                                    {{ __('attendance.status_pending_verification') }}
                                </span>
                            @elseif ($item->status === 'on_time')
                                <span class="inline-flex items-center rounded-md bg-emerald-500/10 px-2 py-0.5 text-2xs font-semibold text-emerald-600 dark:text-emerald-400 border border-emerald-500/30">
                                    {{ __('attendance.status_on_time') }}
                                </span>
                            @elseif ($item->status === 'late')
                                <span class="inline-flex items-center rounded-md bg-amber-500/10 px-2 py-0.5 text-2xs font-semibold text-amber-600 dark:text-amber-400 border border-amber-500/30">
                                    {{ __('attendance.status_late') }} ({{ $item->late_minutes }}m)
                                </span>
                            @else
                                <span class="inline-flex items-center rounded-md bg-red-500/10 px-2 py-0.5 text-2xs font-semibold text-red-600 dark:text-red-400 border border-red-500/30">
                                    {{ __('attendance.status_rejected') }}
                                </span>
                            @endif
                        </td>
                        <td>
                            <button type="button"
                                    @click="openSpatialModal({{ Js::from($modalPayload) }})"
                                    class="inline-flex items-center gap-1.5 rounded-lg border border-line bg-surface-muted px-3 py-1.5 text-xs font-semibold text-ink hover:bg-surface hover:border-accent transition cursor-pointer">
                                <svg class="w-3.5 h-3.5 text-accent" xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24" stroke-width="2" stroke="currentColor">
                                    <path stroke-linecap="round" stroke-linejoin="round" d="M9 6.75V15m6-6v8.25m.503 3.498 4.875-2.437c.381-.19.622-.58.622-1.006V4.82c0-.836-.88-1.38-1.628-1.006l-3.869 1.934c-.317.159-.69.159-1.006 0L9.503 3.252a1.125 1.125 0 0 0-1.006 0L3.622 5.689C3.24 5.88 3 6.27 3 6.695V19.18c0 .836.88 1.38 1.628 1.006l3.869-1.934c.317-.159.69-.159 1.006 0l4.994 2.497c.317.158.69.158 1.006 0Z" />
                                </svg>
                                <span>{{ __('attendance.btn_inspect_map') }}</span>
                            </button>
                        </td>
                    </tr>
                @empty
                    <tr>
                        <td colspan="8" class="py-10 text-center text-xs text-ink-muted">
                            {{ __('attendance.verifications_empty') }}
                        </td>
                    </tr>
                @endforelse
            </x-ui.table>

            @if ($attendances instanceof \Illuminate\Contracts\Pagination\Paginator && $attendances->hasPages())
                <div class="pt-3 border-t border-line">
                    {{ $attendances->links() }}
                </div>
            @endif
        </div>

        <!-- Modal Inspeksi Spasial & Bukti Swafoto (Leaflet.js) -->
        <x-ui.modal name="spatial-inspection-modal" :title="__('attendance.modal_inspect_title')" maxWidth="4xl">
            <div class="grid grid-cols-1 lg:grid-cols-12 gap-5">
                <!-- Panel Kiri / Atas (7/12): Peta Digital Interaktif Leaflet.js -->
                <div class="lg:col-span-7 space-y-3">
                    <div x-show="mapLoadError !== ''"
                         x-cloak
                         role="alert"
                         class="rounded-xl border border-red-500/30 bg-red-500/10 px-3 py-2 text-2xs font-medium text-red-700 dark:text-red-300"
                         x-text="mapLoadError"></div>

                    <div class="isolate relative z-0 w-full h-80 rounded-xl border border-line bg-surface-muted overflow-hidden">
                        <div id="attendance-map" class="geofence-map-canvas w-full h-full z-0"></div>

                        <div x-show="mapLoading && mapLoadError === ''"
                             x-cloak
                             class="pointer-events-none absolute inset-0 z-10 flex items-center justify-center bg-surface-muted/85 text-xs font-medium text-ink-muted">
                            <svg class="w-4 h-4 animate-spin text-accent shrink-0" xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24" aria-hidden="true">
                                <circle class="opacity-25" cx="12" cy="12" r="10" stroke="currentColor" stroke-width="3"></circle>
                                <path class="opacity-75" fill="currentColor" d="M4 12a8 8 0 0 1 8-8V0C5.373 0 0 5.373 0 12h4Z"></path>
                            </svg>
                        </div>
                    </div>

                    <div class="rounded-xl border border-line bg-surface-muted/40 p-3 space-y-2 text-2xs text-ink-muted">
                        <div class="flex flex-wrap items-center justify-between gap-2">
                            <div class="flex items-center gap-2">
                                <span class="h-2.5 w-2.5 rounded-full bg-accent inline-block shrink-0"></span>
                                <span>{{ __('attendance.hotel_center_label') }} ({{ $radiusLimit }}m)</span>
                            </div>
                            <div class="flex items-center gap-2 font-mono text-ink" x-show="activeItem">
                                <span class="h-2.5 w-2.5 rounded-full inline-block shrink-0"
                                      :class="activeItem && (activeItem.violation_source === 'clock_out' || activeItem.violation_source === 'both') ? 'bg-red-600' : 'bg-amber-600'"></span>
                                <span class="font-sans font-semibold" x-text="activeItem ? activeItem.primary_event_label + ':' : ''"></span>
                                <span x-text="activeItem && activeItem.primary_has_coords ? Number(activeItem.primary_latitude).toFixed(6) + ', ' + Number(activeItem.primary_longitude).toFixed(6) : @js(__('attendance.gps_unavailable_short'))"></span>
                                <span class="font-bold" x-text="activeItem ? '(' + activeItem.primary_distance_label + ')' : ''"></span>
                            </div>
                        </div>

                        <template x-if="activeItem && companionPointSummary">
                            <div class="flex flex-wrap items-center justify-between gap-2 pt-2 border-t border-line/60">
                                <div class="flex items-center gap-2">
                                    <span class="h-2.5 w-2.5 rounded-full inline-block shrink-0"
                                          :class="companionPointSummary.isOutside ? 'bg-amber-600' : 'bg-emerald-600'"></span>
                                    <span class="font-semibold text-ink" x-text="companionPointSummary.label"></span>
                                </div>
                                <div class="font-mono text-ink-muted">
                                    <span x-text="companionPointSummary.coordsText"></span>
                                    <span class="font-semibold text-ink" x-text="companionPointSummary.distanceLabel ? '(' + companionPointSummary.distanceLabel + ')' : ''"></span>
                                </div>
                            </div>
                        </template>
                    </div>
                </div>

                <!-- Panel Kanan / Bawah (5/12): Bukti Swafoto & Aksi Keputusan -->
                <div class="lg:col-span-5 flex flex-col justify-between space-y-4">
                    <div class="space-y-3">
                        <template x-if="activeItem">
                            <div class="space-y-3">
                                <!-- Switcher Foto Clock-Out / Clock-In (saat kedua foto tersedia) -->
                                <div x-show="activeItem.clock_in_photo_url && activeItem.clock_out_photo_url"
                                     x-cloak
                                     class="inline-flex w-full rounded-xl border border-line bg-surface-muted p-1 gap-1">
                                    <button type="button"
                                            @click="activePhotoTab = 'clock_out'"
                                            :class="activePhotoTab === 'clock_out'
                                                ? 'bg-surface text-ink shadow-2xs border border-line'
                                                : 'text-ink-muted hover:text-ink border border-transparent'"
                                            class="flex-1 rounded-lg px-2.5 py-1.5 text-2xs font-semibold transition cursor-pointer">
                                        {{ __('attendance.btn_photo_clock_out') }}
                                    </button>
                                    <button type="button"
                                            @click="activePhotoTab = 'clock_in'"
                                            :class="activePhotoTab === 'clock_in'
                                                ? 'bg-surface text-ink shadow-2xs border border-line'
                                                : 'text-ink-muted hover:text-ink border border-transparent'"
                                            class="flex-1 rounded-lg px-2.5 py-1.5 text-2xs font-semibold transition cursor-pointer">
                                        {{ __('attendance.btn_photo_clock_in') }}
                                    </button>
                                </div>

                                <!-- Foto Swafoto Asli Beresolusi Optimal -->
                                <div class="relative rounded-xl overflow-hidden border border-line bg-surface-muted aspect-4/3 flex items-center justify-center">
                                    <template x-if="activePhotoUrl">
                                        <img :src="activePhotoUrl"
                                             :alt="activeItem.employee_name + ' — ' + activePhotoEventLabel"
                                             class="w-full h-full object-cover max-h-56" />
                                    </template>
                                    <template x-if="!activePhotoUrl">
                                        <div class="flex flex-col items-center justify-center gap-2 p-6 text-ink-muted">
                                            <svg class="w-10 h-10" xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24" stroke-width="1.5" stroke="currentColor" aria-hidden="true">
                                                <path stroke-linecap="round" stroke-linejoin="round" d="M12 6v6h4.5m4.5 0a9 9 0 1 1-18 0 9 9 0 0 1 18 0Z" />
                                            </svg>
                                        </div>
                                    </template>
                                    <span x-show="activePhotoUrl"
                                          class="absolute bottom-2 left-2 inline-flex items-center gap-1.5 rounded-lg border border-line bg-surface/90 px-2 py-1 text-3xs font-semibold text-ink shadow-2xs">
                                        <span x-text="activePhotoEventLabel"></span>
                                        <span class="font-mono text-ink-muted" x-show="activePhotoTime" x-text="activePhotoTime"></span>
                                    </span>
                                </div>

                                <!-- Rincian Penugasan Staf -->
                                <div class="rounded-xl border border-line bg-surface-muted/40 p-3.5 space-y-2 text-xs">
                                    <div class="flex items-start justify-between gap-2 border-b border-line/60 pb-2">
                                        <div>
                                            <div class="font-bold text-ink" x-text="activeItem.employee_name"></div>
                                            <div class="text-2xs text-ink-muted" x-text="activeItem.department_label"></div>
                                        </div>
                                        <span class="inline-flex items-center rounded-md border px-2 py-0.5 text-3xs font-semibold shrink-0"
                                              :class="(activeItem.violation_source === 'clock_out' || activeItem.violation_source === 'both')
                                                  ? 'bg-red-500/10 text-red-700 dark:text-red-300 border-red-500/30'
                                                  : 'bg-amber-500/10 text-amber-700 dark:text-amber-300 border-amber-500/30'"
                                              x-text="activeItem.violation_badge_label"></span>
                                    </div>

                                    <div class="grid grid-cols-1 sm:grid-cols-2 gap-2 text-2xs">
                                        <div class="rounded-lg border px-2.5 py-1.5"
                                             :class="activeItem.is_clock_in_outside
                                                 ? 'border-amber-500/30 bg-amber-500/10'
                                                 : 'border-line bg-surface/60'">
                                            <div class="font-semibold text-ink">{{ __('attendance.event_clock_in') }}</div>
                                            <div class="font-mono text-ink-muted" x-text="activeItem.clock_in_at_formatted || '—'"></div>
                                            <div class="font-mono font-semibold text-ink" x-show="activeItem.clock_in_distance_label" x-text="activeItem.clock_in_distance_label"></div>
                                        </div>

                                        <div class="rounded-lg border px-2.5 py-1.5"
                                             :class="activeItem.is_clock_out_outside
                                                 ? 'border-red-500/30 bg-red-500/10'
                                                 : 'border-line bg-surface/60'">
                                            <div class="font-semibold text-ink">{{ __('attendance.event_clock_out') }}</div>
                                            <div class="font-mono text-ink-muted" x-text="activeItem.clock_out_at_formatted || '—'"></div>
                                            <div class="font-mono font-semibold text-ink" x-show="activeItem.clock_out_distance_label" x-text="activeItem.clock_out_distance_label"></div>
                                        </div>
                                    </div>

                                    <div>
                                        <span class="text-2xs text-ink-muted block">{{ __('attendance.outside_category') }}</span>
                                        <span class="font-semibold text-ink" x-text="activeItem.category_label"></span>
                                    </div>

                                    <div>
                                        <span class="text-2xs text-ink-muted block">{{ __('attendance.outside_location_name') }}</span>
                                        <span class="font-semibold text-ink" x-text="activeItem.location_name"></span>
                                    </div>

                                    <div>
                                        <span class="text-2xs text-ink-muted block">{{ __('attendance.outside_notes_label') }}</span>
                                        <p class="text-ink whitespace-pre-line" x-text="activeItem.notes"></p>
                                    </div>
                                </div>
                            </div>
                        </template>
                    </div>

                    <!-- Kontrol Keputusan Manajer (Setujui / Tolak) -->
                    <template x-if="activeItem && activeItem.status === 'pending_verification' && activeItem.can_verify">
                        <div class="space-y-3 pt-2 border-t border-line">
                            <div x-show="showRejectInput" x-cloak class="space-y-2">
                                <label for="modal_rejection_reason" class="block text-xs font-semibold text-ink">
                                    {{ __('attendance.rejection_reason_label') }} <span class="text-red-500">*</span>
                                </label>
                                <textarea id="modal_rejection_reason"
                                          x-model="rejectionReason"
                                          rows="2"
                                          minlength="5"
                                          maxlength="500"
                                          placeholder="{{ __('attendance.rejection_reason_placeholder') }}"
                                          class="w-full rounded-xl border border-line bg-surface-muted px-3 py-2 text-xs text-ink focus:outline-none focus:ring-2 focus:ring-red-500"></textarea>
                            </div>

                            <div class="flex items-center gap-2">
                                <button type="button"
                                        x-show="!showRejectInput"
                                        @click="approveAttendance()"
                                        :disabled="processingAction"
                                        class="flex-1 bg-emerald-600 hover:bg-emerald-700 text-accent-fg font-semibold rounded-xl px-4 py-2 text-xs transition cursor-pointer disabled:opacity-50">
                                    {{ __('attendance.btn_approve') }}
                                </button>

                                <button type="button"
                                        x-show="!showRejectInput"
                                        @click="showRejectInput = true"
                                        :disabled="processingAction"
                                        class="flex-1 bg-red-600 hover:bg-red-700 text-accent-fg font-semibold rounded-xl px-4 py-2 text-xs transition cursor-pointer disabled:opacity-50">
                                    {{ __('attendance.btn_reject') }}
                                </button>

                                <button type="button"
                                        x-show="showRejectInput"
                                        x-cloak
                                        @click="showRejectInput = false"
                                        :disabled="processingAction"
                                        class="rounded-xl border border-line bg-surface px-3 py-2 text-xs font-semibold text-ink hover:bg-surface-muted cursor-pointer">
                                    {{ __('common.cancel') }}
                                </button>

                                <button type="button"
                                        x-show="showRejectInput"
                                        x-cloak
                                        @click="rejectAttendance()"
                                        :disabled="processingAction"
                                        class="flex-1 bg-red-600 hover:bg-red-700 text-accent-fg font-semibold rounded-xl px-4 py-2 text-xs transition cursor-pointer disabled:opacity-50">
                                    {{ __('attendance.confirm_reject') }}
                                </button>
                            </div>
                        </div>
                    </template>
                </div>
            </div>
        </x-ui.modal>
    </div>

    <script>
        document.addEventListener('alpine:init', () => {
            Alpine.data('attendanceVerificationConsole', (config) => {
                // Keep all Leaflet references strictly outside Alpine's reactive Proxy.
                let mapInstance = null;
                let mapLayerGroup = null;
                let tileLayer = null;
                let mapOpenTimerId = null;

                return {
                    companyLat: Number(config.companyLat),
                    companyLon: Number(config.companyLon),
                    radiusLimit: Number(config.radiusLimit),
                    companyName: config.companyName,
                    csrfToken: config.csrfToken,
                    hotelCenterLabel: config.hotelCenterLabel,
                    staffLocationLabel: config.staffLocationLabel,
                    eventClockInLabel: config.eventClockInLabel,
                    eventClockOutLabel: config.eventClockOutLabel,
                    errVerificationFailed: config.errVerificationFailed,
                    errValidation: config.errValidation,
                    errNetwork: config.errNetwork,

                    activeItem: null,
                    activePhotoTab: 'clock_in',
                    mapRequestSeq: 0,
                    mapLoading: false,
                    mapLoadError: '',
                    showRejectInput: false,
                    rejectionReason: '',
                    processingAction: false,
                    feedbackMessage: '',
                    feedbackSuccess: false,

                    get activePhotoUrl() {
                        if (!this.activeItem) return null;
                        if (this.activePhotoTab === 'clock_out') {
                            return this.activeItem.clock_out_photo_url || this.activeItem.clock_in_photo_url || null;
                        }
                        return this.activeItem.clock_in_photo_url || this.activeItem.clock_out_photo_url || null;
                    },

                    get activePhotoEventLabel() {
                        if (!this.activeItem) return '';
                        if (this.activePhotoTab === 'clock_out' && this.activeItem.clock_out_photo_url) {
                            return this.eventClockOutLabel;
                        }
                        if (this.activePhotoTab === 'clock_in' && this.activeItem.clock_in_photo_url) {
                            return this.eventClockInLabel;
                        }
                        return this.activeItem.primary_event_label || '';
                    },

                    get activePhotoTime() {
                        if (!this.activeItem) return '';
                        if (this.activePhotoTab === 'clock_out' && this.activeItem.clock_out_photo_url) {
                            return this.activeItem.clock_out_at_formatted || '';
                        }
                        if (this.activePhotoTab === 'clock_in' && this.activeItem.clock_in_photo_url) {
                            return this.activeItem.clock_in_at_formatted || '';
                        }
                        return this.activeItem.primary_time || '';
                    },

                    get companionPointSummary() {
                        const item = this.activeItem;
                        if (!item) return null;

                        if (item.primary_event === 'clock_out') {
                            if (item.clock_in_latitude === null || item.clock_in_longitude === null) {
                                return null;
                            }
                            return {
                                label: this.eventClockInLabel + ':',
                                coordsText: `${Number(item.clock_in_latitude).toFixed(6)}, ${Number(item.clock_in_longitude).toFixed(6)}`,
                                distanceLabel: item.clock_in_distance_label || '',
                                isOutside: Boolean(item.is_clock_in_outside),
                            };
                        }

                        if (item.clock_out_latitude === null || item.clock_out_longitude === null) {
                            return null;
                        }
                        return {
                            label: this.eventClockOutLabel + ':',
                            coordsText: `${Number(item.clock_out_latitude).toFixed(6)}, ${Number(item.clock_out_longitude).toFixed(6)}`,
                            distanceLabel: item.clock_out_distance_label || '',
                            isOutside: Boolean(item.is_clock_out_outside),
                        };
                    },

                    init() {
                        window.addEventListener('close-modal', (ev) => {
                            if (!ev.detail || ev.detail === 'spatial-inspection-modal') {
                                this.teardownLeafletMap();
                            }
                        });
                        window.addEventListener('pagehide', () => this.teardownLeafletMap());
                        window.addEventListener('beforeunload', () => this.teardownLeafletMap());
                    },

                    teardownLeafletMap() {
                        ++this.mapRequestSeq;
                        if (mapOpenTimerId !== null) {
                            clearTimeout(mapOpenTimerId);
                            mapOpenTimerId = null;
                        }
                        this.mapLoading = false;
                        if (mapInstance) {
                            try {
                                mapInstance.remove();
                            } catch (e) {
                                console.error('[attendanceVerificationConsole] Failed to remove map:', e);
                            }
                            mapInstance = null;
                        }
                        mapLayerGroup = null;
                        tileLayer = null;
                    },

                    openSpatialModal(item) {
                        if (mapOpenTimerId !== null) {
                            clearTimeout(mapOpenTimerId);
                            mapOpenTimerId = null;
                        }

                        const reqId = ++this.mapRequestSeq;
                        this.activeItem = item;
                        this.activePhotoTab = item.primary_photo_type || (item.violation_source === 'clock_out' ? 'clock_out' : 'clock_in');
                        this.showRejectInput = false;
                        this.rejectionReason = '';
                        this.mapLoadError = '';
                        this.mapLoading = true;

                        window.dispatchEvent(new CustomEvent('open-modal', { detail: 'spatial-inspection-modal' }));

                        mapOpenTimerId = setTimeout(() => {
                            mapOpenTimerId = null;
                            this.renderLeafletMap(reqId);
                        }, 120);
                    },

                    async renderLeafletMap(reqId = this.mapRequestSeq) {
                        if (reqId !== this.mapRequestSeq || !this.activeItem) {
                            return;
                        }

                        let L = null;
                        try {
                            L = window.L || (typeof window.loadLeaflet === 'function' ? await window.loadLeaflet() : null);
                        } catch (e) {
                            console.error('[attendanceVerificationConsole] Failed to load Leaflet:', e);
                            if (reqId === this.mapRequestSeq) {
                                this.mapLoadError = this.errNetwork;
                                this.mapLoading = false;
                            }
                            return;
                        }

                        if (reqId !== this.mapRequestSeq || !this.activeItem) {
                            return;
                        }

                        if (!L) {
                            console.error('[attendanceVerificationConsole] Leaflet library unavailable after load attempt.');
                            this.mapLoadError = this.errNetwork;
                            this.mapLoading = false;
                            return;
                        }

                        const mapContainer = document.getElementById('attendance-map');
                        if (!mapContainer) {
                            this.mapLoading = false;
                            return;
                        }

                        try {
                            const hotelCoords = [Number(this.companyLat), Number(this.companyLon)];

                            if (!mapInstance) {
                                if (mapContainer._leaflet_id) {
                                    delete mapContainer._leaflet_id;
                                }

                                mapInstance = L.map(mapContainer, {
                                    zoomControl: true,
                                }).setView(hotelCoords, 17);

                                tileLayer = L.tileLayer('https://tile.openstreetmap.org/{z}/{x}/{y}.png', {
                                    maxZoom: 19,
                                    attribution: '&copy; OpenStreetMap contributors',
                                });

                                tileLayer.on('tileerror', () => {
                                    if (reqId === this.mapRequestSeq) {
                                        this.mapLoadError = this.errNetwork;
                                    }
                                });

                                tileLayer.addTo(mapInstance);
                                mapLayerGroup = L.layerGroup().addTo(mapInstance);
                            }

                            mapInstance.invalidateSize({ pan: false });
                            mapLayerGroup.clearLayers();

                            const item = this.activeItem;
                            const brandHex = getComputedStyle(document.documentElement).getPropertyValue('--color-brand-hex').trim()
                                || getComputedStyle(document.documentElement).getPropertyValue('--primary-accent').trim()
                                || '#1A5FB4';

                            // 1. Marker Pusat Hotel
                            const hotelIcon = typeof window.createGeofencePinIcon === 'function'
                                ? window.createGeofencePinIcon(L, brandHex)
                                : undefined;
                            const hotelMarker = L.marker(hotelCoords, hotelIcon ? { icon: hotelIcon } : {})
                                .bindTooltip(`${this.companyName} (${this.hotelCenterLabel})`, { permanent: false, direction: 'top' });
                            mapLayerGroup.addLayer(hotelMarker);

                            // 2. Lingkaran Radius Perusahaan
                            const geofenceCircle = L.circle(hotelCoords, {
                                radius: this.radiusLimit,
                                color: brandHex,
                                fillColor: brandHex,
                                fillOpacity: 0.15,
                                weight: 2,
                            });
                            mapLayerGroup.addLayer(geofenceCircle);

                            const boundsPoints = [hotelCoords];
                            let primaryMarker = null;

                            // 3. Pin Pelanggaran Utama (Clock-Out saat violation_source clock_out/both, else Clock-In)
                            const primaryIsClockOut = item.primary_event === 'clock_out';
                            const primaryLat = Number(item.primary_latitude);
                            const primaryLon = Number(item.primary_longitude);
                            const hasPrimaryCoords = Boolean(item.primary_has_coords) && Number.isFinite(primaryLat) && Number.isFinite(primaryLon);
                            const primaryColor = (item.violation_source === 'clock_out' || item.violation_source === 'both') ? '#DC2626' : '#D97706';

                            if (hasPrimaryCoords) {
                                const primaryCoords = [primaryLat, primaryLon];
                                const primaryIcon = typeof window.createGeofencePinIcon === 'function'
                                    ? window.createGeofencePinIcon(L, primaryColor)
                                    : undefined;
                                const popupLabel = `${item.primary_event_label}: ${item.primary_distance_label}`;

                                primaryMarker = L.marker(primaryCoords, primaryIcon ? { icon: primaryIcon } : {})
                                    .bindPopup(popupLabel, { closeButton: false, autoClose: false });
                                mapLayerGroup.addLayer(primaryMarker);

                                const primaryLine = L.polyline([hotelCoords, primaryCoords], {
                                    color: primaryColor,
                                    weight: 3,
                                    dashArray: '6, 6',
                                });
                                mapLayerGroup.addLayer(primaryLine);
                                boundsPoints.push(primaryCoords);
                            }

                            // 4. Pin Sekunder / Pasangan (misal Clock-In valid 7 m saat Clock-Out melanggar 74 m)
                            const companionLat = primaryIsClockOut ? item.clock_in_latitude : item.clock_out_latitude;
                            const companionLon = primaryIsClockOut ? item.clock_in_longitude : item.clock_out_longitude;
                            const companionIsOutside = primaryIsClockOut ? Boolean(item.is_clock_in_outside) : Boolean(item.is_clock_out_outside);
                            const companionLabel = primaryIsClockOut ? this.eventClockInLabel : this.eventClockOutLabel;
                            const companionDistanceLabel = primaryIsClockOut ? item.clock_in_distance_label : item.clock_out_distance_label;

                            if (companionLat !== null && companionLon !== null && Number.isFinite(Number(companionLat)) && Number.isFinite(Number(companionLon))) {
                                const companionCoords = [Number(companionLat), Number(companionLon)];
                                const companionColor = companionIsOutside ? '#D97706' : '#059669';
                                const companionIcon = typeof window.createGeofencePinIcon === 'function'
                                    ? window.createGeofencePinIcon(L, companionColor)
                                    : undefined;
                                const companionText = companionDistanceLabel
                                    ? `${companionLabel}: ${companionDistanceLabel}`
                                    : companionLabel;

                                const companionMarker = L.marker(companionCoords, companionIcon ? { icon: companionIcon } : {})
                                    .bindTooltip(companionText, { permanent: false, direction: 'top' })
                                    .bindPopup(companionText, { closeButton: false });
                                mapLayerGroup.addLayer(companionMarker);

                                if (companionIsOutside) {
                                    const companionLine = L.polyline([hotelCoords, companionCoords], {
                                        color: companionColor,
                                        weight: 2,
                                        dashArray: '4, 6',
                                    });
                                    mapLayerGroup.addLayer(companionLine);
                                }

                                boundsPoints.push(companionCoords);
                            }

                            // 5. Auto-fit bounds mencakup lingkaran radius hotel & seluruh pin
                            let bounds = L.latLngBounds(boundsPoints);
                            try {
                                const circleBounds = geofenceCircle.getBounds();
                                if (circleBounds && typeof circleBounds.isValid === 'function' && circleBounds.isValid()) {
                                    bounds.extend(circleBounds);
                                }
                            } catch (circleBoundsErr) {
                                console.error('[attendanceVerificationConsole] Failed to extend circle bounds:', circleBoundsErr);
                            }

                            if (bounds && typeof bounds.isValid === 'function' && bounds.isValid()) {
                                mapInstance.fitBounds(bounds, {
                                    padding: [36, 36],
                                    maxZoom: 18,
                                });
                            }

                            if (primaryMarker) {
                                primaryMarker.openPopup();
                            }

                            this.mapLoading = false;
                            this.$nextTick(() => {
                                if (mapInstance && reqId === this.mapRequestSeq) {
                                    mapInstance.invalidateSize({ pan: false });
                                }
                            });
                        } catch (e) {
                            console.error('[attendanceVerificationConsole] Failed to render Leaflet map:', e);
                            if (reqId === this.mapRequestSeq) {
                                this.mapLoadError = this.errNetwork;
                                this.mapLoading = false;
                            }
                        }
                    },

                    async approveAttendance() {
                        if (!this.activeItem) return;
                        this.processingAction = true;

                        try {
                            const response = await fetch(this.activeItem.approve_url, {
                                method: 'POST',
                                headers: {
                                    'Accept': 'application/json',
                                    'Content-Type': 'application/json',
                                    'X-Requested-With': 'XMLHttpRequest',
                                    'X-CSRF-TOKEN': this.csrfToken,
                                },
                                body: JSON.stringify({}),
                            });

                            const contentType = response.headers.get('content-type') || '';
                            const result = contentType.includes('application/json')
                                ? await response.json()
                                : { success: false, message: this.errNetwork };

                            if (response.ok && result.success) {
                                this.feedbackSuccess = true;
                                this.feedbackMessage = result.message;
                                window.dispatchEvent(new CustomEvent('close-modal', { detail: 'spatial-inspection-modal' }));
                                setTimeout(() => window.location.reload(), 500);
                            } else {
                                this.feedbackSuccess = false;
                                this.feedbackMessage = result.message || this.errVerificationFailed;
                                this.processingAction = false;
                            }
                        } catch (error) {
                            this.feedbackSuccess = false;
                            this.feedbackMessage = error.message || this.errNetwork;
                            this.processingAction = false;
                        }
                    },

                    async rejectAttendance() {
                        if (!this.activeItem) return;
                        this.processingAction = true;

                        try {
                            const response = await fetch(this.activeItem.reject_url, {
                                method: 'POST',
                                headers: {
                                    'Accept': 'application/json',
                                    'Content-Type': 'application/json',
                                    'X-Requested-With': 'XMLHttpRequest',
                                    'X-CSRF-TOKEN': this.csrfToken,
                                },
                                body: JSON.stringify({
                                    rejection_reason: this.rejectionReason,
                                }),
                            });

                            const contentType = response.headers.get('content-type') || '';
                            const result = contentType.includes('application/json')
                                ? await response.json()
                                : { success: false, message: this.errNetwork };

                            if (response.ok && result.success) {
                                this.feedbackSuccess = true;
                                this.feedbackMessage = result.message;
                                window.dispatchEvent(new CustomEvent('close-modal', { detail: 'spatial-inspection-modal' }));
                                setTimeout(() => window.location.reload(), 500);
                            } else {
                                this.feedbackSuccess = false;
                                this.feedbackMessage = result.message || this.errValidation;
                                this.processingAction = false;
                            }
                        } catch (error) {
                            this.feedbackSuccess = false;
                            this.feedbackMessage = error.message || this.errNetwork;
                            this.processingAction = false;
                        }
                    },
                };
            });
        });
    </script>
</x-app-layout>
