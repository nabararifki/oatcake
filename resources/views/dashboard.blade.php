<x-app-layout>
    <x-slot name="header">
        <div class="flex flex-col sm:flex-row sm:items-center sm:justify-between gap-2">
            <div>
                <h2 class="font-bold text-xl text-ink leading-tight">
                    {{ __('nav.dashboard') }}
                </h2>
                <p class="text-xs text-ink-muted mt-0.5">
                    @if ($user->isSuperAdmin() && ! $activeCompany)
                        {{ __('common.platform_admin_subtitle') }}
                    @else
                        {{ $activeCompany?->name ?? __('common.tenant_workspace') }} &mdash; {{ __('common.active_role') }}: <span class="font-semibold uppercase">{{ str_replace('_', ' ', $user->role) }}</span>
                    @endif
                </p>
            </div>

            <div class="flex flex-wrap items-center gap-2">
                <button type="button"
                        @click="$dispatch('open-modal', 'today-schedules-modal')"
                        class="rounded-xl bg-green-600 hover:bg-green-700 text-white text-xs font-semibold px-3.5 py-2 shadow-sm flex items-center gap-2 cursor-pointer transition-colors">
                    <svg class="h-4 w-4 text-white shrink-0" xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24" stroke-width="2" stroke="currentColor">
                        <path stroke-linecap="round" stroke-linejoin="round" d="M6.75 3v2.25M17.25 3v2.25M3 18.75V7.5a2.25 2.25 0 0 1 2.25-2.25h13.5A2.25 2.25 0 0 1 21 7.5v11.25m-18 0A2.25 2.25 0 0 0 5.25 21h13.5A2.25 2.25 0 0 0 21 18.75m-18 0v-7.5A2.25 2.25 0 0 1 5.25 9h13.5A2.25 2.25 0 0 1 21 11.25v7.5" />
                    </svg>
                    <span>{{ __('dashboard.btn_view_today_schedule') }}</span>
                    @if (($todaySchedules ?? collect())->isNotEmpty())
                        <span class="inline-flex items-center justify-center rounded-full bg-white/20 px-1.5 py-0.5 text-[10px] font-bold leading-none">{{ $todayUniqueStaffCount ?? $todaySchedules->pluck('employee_id')->filter()->unique()->count() }}</span>
                    @endif
                </button>

                @if ($company?->qr_enabled ?? ($activeCompany?->qr_enabled ?? false))
                    <button type="button"
                            id="btn-open-dashboard-qr"
                            @click="$dispatch('open-dashboard-qr')"
                            class="inline-flex items-center justify-center gap-2 min-w-[6.5rem] rounded-xl bg-brand hover:opacity-95 px-5 py-2 text-xs font-semibold text-[var(--color-brand-fg,#ffffff)] shadow-sm transition-all cursor-pointer">
                        <svg class="h-4 w-4 shrink-0" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                            <rect x="3" y="3" width="7" height="7" rx="1" />
                            <rect x="14" y="3" width="7" height="7" rx="1" />
                            <rect x="3" y="14" width="7" height="7" rx="1" />
                            <path d="M14 14h3v3h-3zM20 14v.01M20 20h.01M14 20h3" />
                        </svg>
                        <span>{{ __('dashboard.btn_qr') }}</span>
                    </button>
                @endif
            </div>
        </div>
    </x-slot>

    <div class="space-y-8">
        @if (session('status'))
            <div class="bg-emerald-500/10 border border-emerald-500/20 text-emerald-700 dark:text-emerald-300 rounded-xl p-3.5 text-sm">
                <span>{{ session('status') }}</span>
            </div>
        @endif

        {{-- =====================================================================
             WIDGET 0: MINIMALIST QUICK ATTENDANCE WIDGET (ALL EMPLOYEES EXCEPT PURE SUPER ADMIN)
             ===================================================================== --}}
        @php
            $isSuperAdmin = $isSuperAdmin ?? auth()->user()->isSuperAdmin();
            $employee = $employee ?? auth()->user()->employee;
            $companyTarget = $company ?? $activeCompany ?? $employee?->company ?? $user->company;
            $companyLat = (float) ($companyTarget?->latitude ?? -7.9048250);
            $companyLon = (float) ($companyTarget?->longitude ?? 110.0572110);
            $radiusLimit = (int) ($companyTarget?->geofence_radius ?? 100);
            $isClosedWithoutClockOut = (bool) ($isTodayAttendanceClosedWithoutClockOut ?? ($todayAttendance?->isAutoClosedMissingClockOut() ?? false));
            $hasActiveClockIn = isset($todayAttendance) && $todayAttendance !== null && $todayAttendance->clock_out_at === null && ! $isClosedWithoutClockOut;
            $isWaitingNextSession = (bool) ($todaySessionsState['is_waiting_next_session'] ?? false);
            $nextSessionStartTime = (string) ($todaySessionsState['next_session_start_time'] ?? '');
            $guardSchedule = ($hasActiveClockIn && $todayAttendance->workSchedule && ! $todayAttendance->workSchedule->isOff())
                ? $todayAttendance->workSchedule
                : null;
            $effectiveEndDt = $guardSchedule?->getEffectiveEndDateTime();
            $effectiveEndTime = $effectiveEndDt ? $effectiveEndDt->format('H:i') . ' WIB' : '';
            $hasCompletedToday = isset($todayAttendance) && $todayAttendance !== null && ($todayAttendance->clock_out_at !== null || $isClosedWithoutClockOut) && ! $isWaitingNextSession;
        @endphp

        @if (! $isSuperAdmin && $employee)
            <section id="dashboard-attendance-widget"
                     aria-label="{{ __('dashboard.attendance_widget_label') }}"
                     x-data="dashboardAttendanceWidget({
                         companyLat: {{ Js::from($companyLat) }},
                         companyLon: {{ Js::from($companyLon) }},
                         radiusLimit: {{ Js::from($radiusLimit) }},
                         maxAccuracyBuffer: {{ Js::from(\App\Services\AttendanceGeofenceService::MAX_ACCURACY_BUFFER_METERS) }},
                         maxReliableGpsAccuracy: {{ Js::from(\App\Services\AttendanceGeofenceService::MAX_RELIABLE_GPS_ACCURACY_METERS) }},
                         clockInUrl: {{ Js::from(route('attendance.clockIn')) }},
                         outsideClockInUrl: {{ Js::from(route('attendance.clockInOutside')) }},
                         clockOutUrl: {{ Js::from(route('attendance.clockOut')) }},
                         outsideClockOutUrl: {{ Js::from(route('attendance.clock-out-outside')) }},
                         csrfToken: {{ Js::from(csrf_token()) }},
                         hasActiveClockIn: {{ Js::from($hasActiveClockIn) }},
                         hasCompletedToday: {{ Js::from($hasCompletedToday) }},
                         isClockInBlockedByUnscheduledPolicy: {{ Js::from((bool) ($isClockInBlockedByUnscheduledPolicy ?? false)) }},
                         shiftEndIso: {{ Js::from($effectiveEndDt?->toIso8601String()) }},
                         i18n: {
                             earlyRemaining: {{ Js::from(__('attendance.early_clockout_remaining', ['remaining' => ':remaining'])) }},
                             gpsLocating: {{ Js::from(__('dashboard.gps_detecting')) }},
                             gpsChecking: {{ Js::from(__('attendance.gps_verifying_location')) }},
                             gpsVerifyingShort: {{ Js::from(__('attendance.gps_verifying_short')) }},
                             gpsLockedShort: {{ Js::from(__('attendance.gps_locked_wait_short')) }},
                             gpsUnsupported: {{ Js::from(__('attendance.err_gps_unsupported')) }},
                             gpsRequired: {{ Js::from(__('attendance.err_gps_required_for_action')) }},
                             gpsPermissionDeniedGuide: {{ Js::from(__('attendance.gps_permission_denied_guide')) }},
                             gpsDenied: {{ Js::from(__('attendance.err_gps_permission_denied')) }},
                             errInsecureContext: {{ Js::from(__('attendance.err_insecure_context')) }},
                             errGpsPermissionDenied: {{ Js::from(__('attendance.err_gps_permission_denied')) }},
                             errGpsUnavailable: {{ Js::from(__('attendance.err_gps_unavailable')) }},
                             errGpsTimeout: {{ Js::from(__('attendance.err_gps_timeout')) }},
                             selfieRequired: {{ Js::from(__('attendance.selfie_required')) }},
                             btnRetryGps: {{ Js::from(__('attendance.btn_retry_gps')) }},
                             errGpsGeneric: {{ Js::from(__('attendance.err_gps_generic')) }},
                             errValidation: {{ Js::from(__('attendance.err_validation')) }},
                             errNetwork: {{ Js::from(__('attendance.err_network')) }},
                             errUploadTimeout: {{ Js::from(__('attendance.err_upload_timeout')) }},
                             errSessionExpired: {{ Js::from(__('attendance.err_session_expired')) }},
                             errPayloadTooLarge: {{ Js::from(__('attendance.err_payload_too_large')) }},
                             errPhotoProcessingFailed: {{ Js::from(__('attendance.err_photo_processing_failed')) }},
                             errServerResponse: {{ Js::from(__('attendance.err_server_response')) }},
                             offlineAttendanceWarning: {{ Js::from(__('pwa.attendance_offline_warning')) }},
                             unscheduledDisabled: {{ Js::from(__('attendance.unscheduled_clock_in_disabled')) }},
                             cameraFront: {{ Js::from(__('attendance.camera_front_label')) }},
                             errCameraUnavailable: {{ Js::from(__('attendance.err_camera_unavailable')) }},
                             gpsAccuracyLabel: {{ Js::from(__('attendance.gps_accuracy_label', ['accuracy' => ':accuracy'])) }},
                             gpsWeakSignalHint: {{ Js::from(__('attendance.gps_weak_signal_hint', ['accuracy' => ':accuracy'])) }},
                             btnRefreshGps: {{ Js::from(__('attendance.btn_refresh_gps')) }},
                             clockOutOutsideRadiusBanner: {{ Js::from(__('attendance.clock_out_outside_radius_banner', ['radius' => ':radius', 'distance' => ':distance'])) }},
                             clockOutOutsideReasonMinHint: {{ Js::from(__('attendance.clock_out_outside_reason_min_hint')) }},
                         }
                     })"
                     class="bg-surface border border-line rounded-2xl p-4 sm:p-5 shadow-sm space-y-4">

                <!-- Peringatan Mode Offline: Presensi GPS & Swafoto Wajib Online -->
                <div x-show="!isOnline"
                     x-cloak
                     x-transition
                     role="alert"
                     class="rounded-xl border border-amber-500/40 bg-amber-500/10 px-3.5 py-2.5 text-xs text-amber-900 dark:text-amber-200 flex items-start gap-2.5">
                    <svg class="w-4 h-4 shrink-0 mt-0.5 text-amber-600 dark:text-amber-300" xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24" stroke-width="2" stroke="currentColor" aria-hidden="true">
                        <path stroke-linecap="round" stroke-linejoin="round" d="m3 3 18 18M8.288 15.038a5.25 5.25 0 0 1 7.424 0M5.106 11.856c1.547-1.547 3.504-2.463 5.565-2.747m3.68.389a9.723 9.723 0 0 1 4.543 2.358M12 18.75h.008v.008H12v-.008ZM1.924 8.674a14.22 14.22 0 0 1 4.86-3.192m3.84-.894a14.23 14.23 0 0 1 11.452 4.086" />
                    </svg>
                    <p class="font-medium leading-relaxed">{{ __('pwa.attendance_offline_warning') }}</p>
                </div>

                <!-- Feedback Alert Banner -->
                <div x-show="feedbackMessage !== ''"
                     x-cloak
                     x-transition
                     :class="feedbackSuccess
                         ? 'border-emerald-500/30 bg-emerald-500/10 text-emerald-700 dark:text-emerald-300'
                         : 'border-red-500/30 bg-red-500/10 text-red-700 dark:text-red-300'"
                     class="rounded-xl border px-3.5 py-2.5 text-xs font-medium flex items-center justify-between gap-2">
                    <span x-text="feedbackMessage"></span>
                    <button type="button" @click="feedbackMessage = ''" class="text-ink-muted hover:text-ink cursor-pointer">
                        <svg class="w-4 h-4" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                            <path d="M6 18L18 6M6 6l12 12" />
                        </svg>
                    </button>
                </div>

                <!-- Banner Diagnostik Error GPS Laptop/Browser (HTTPS / Permission / Network Timeout) -->
                <div x-show="isGpsFailed && gpsErrorMessage !== ''"
                     x-cloak
                     x-transition
                     role="alert"
                     :class="gpsErrorType === 'INSECURE_CONTEXT' || gpsState === 'denied' || gpsState === 'unsupported'
                         ? 'border-red-500/40 bg-red-500/10 text-red-700 dark:text-red-300'
                         : 'border-amber-500/40 bg-amber-500/10 text-amber-800 dark:text-amber-300'"
                     class="rounded-xl border px-3.5 py-2.5 text-xs flex flex-wrap items-center justify-between gap-2.5">
                    <div class="flex items-start gap-2 min-w-0 flex-1">
                        <svg class="w-4 h-4 shrink-0 mt-0.5" xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24" stroke-width="2" stroke="currentColor" aria-hidden="true">
                            <path stroke-linecap="round" stroke-linejoin="round" d="M12 9v3.75m-9.303 3.376c-.866 1.5.217 3.374 1.948 3.374h14.71c1.73 0 2.813-1.874 1.948-3.374L13.949 3.378c-.866-1.5-3.032-1.5-3.898 0L2.697 16.126ZM12 15.75h.007v.008H12v-.008Z" />
                        </svg>
                        <div class="space-y-1">
                            <p class="font-semibold" x-text="gpsErrorMessage"></p>
                            <p x-show="gpsState === 'denied' || gpsPermissionState === 'denied'" x-cloak class="text-2xs opacity-90 leading-relaxed">
                                {{ __('attendance.gps_permission_denied_guide') }}
                            </p>
                            @if (! app()->isProduction())
                                <p x-show="gpsErrorType === 'INSECURE_CONTEXT'" class="text-2xs opacity-85 font-mono">
                                    {{ __('attendance.tip_dev_local') }}
                                </p>
                            @endif
                        </div>
                    </div>

                    <div class="flex flex-wrap items-center gap-1.5 shrink-0">
                        <button type="button"
                                @click="retryGps()"
                                :disabled="isGpsChecking"
                                class="inline-flex items-center gap-1 rounded-lg bg-surface px-2.5 py-1 text-2xs font-bold text-ink border border-line hover:bg-surface-muted transition cursor-pointer disabled:opacity-50 disabled:cursor-not-allowed">
                            <svg class="w-3.5 h-3.5 text-accent" xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24" stroke-width="2" stroke="currentColor" aria-hidden="true">
                                <path stroke-linecap="round" stroke-linejoin="round" d="M16.023 9.348h4.992v-.001M2.985 19.644v-4.992m0 0h4.992m-4.993 0 3.181 3.183a8.25 8.25 0 0 0 13.803-3.7M4.031 9.865a8.25 8.25 0 0 1 13.803-3.7l3.181 3.182m0-4.991v4.99" />
                            </svg>
                            <span>{{ __('attendance.btn_retry_gps') }}</span>
                        </button>

                        @if (! app()->isProduction())
                            <button type="button"
                                    @click="simulateCoordinates(companyLat, companyLon)"
                                    class="inline-flex items-center gap-1 rounded-lg bg-accent px-2.5 py-1 text-2xs font-bold text-white hover:opacity-90 transition cursor-pointer">
                                <span>{{ __('attendance.btn_simulate_gps_dev') }}</span>
                            </button>
                        @endif
                    </div>
                </div>

                <div class="flex flex-col lg:flex-row lg:items-center lg:justify-between gap-4">
                    <!-- Baris Atas / Kiri: Waktu Digital WIB, Pill Shift Hari Ini, Pill Radius GPS Dinamis & Badge Provisional DP -->
                    <div class="flex flex-wrap items-center gap-2 sm:gap-2.5">
                        <!-- Waktu Digital WIB Real-Time (Jam:Menit) -->
                        <div class="inline-flex items-baseline gap-1.5 rounded-xl bg-surface-muted border border-line px-3 py-1.5">
                            <span class="h-2 w-2 rounded-full bg-emerald-500 animate-pulse self-center mr-0.5"></span>
                            <span x-text="currentTimeDisplay" class="text-base sm:text-lg font-mono font-bold tracking-tight text-ink">
                                {{ \Carbon\Carbon::now('Asia/Jakarta')->format('H:i') }}
                            </span>
                            <span class="text-2xs font-mono font-semibold text-ink-muted">WIB</span>
                        </div>

                        <!-- Pill Status Shift Hari Ini -->
                        @if (isset($todaySchedule) && $todaySchedule && ! $todaySchedule->isOff())
                            <span class="inline-flex items-center gap-1.5 rounded-full px-3 py-1 text-xs font-bold text-white shadow-2xs"
                                  style="background-color: {{ $todaySchedule->shift?->color_badge ?? '#64748B' }};">
                                <span>{{ $todaySchedule->shift?->code ?? __('dashboard.custom_shift_code') }}</span>
                                <span class="font-mono opacity-95">{{ substr($todaySchedule->getEffectiveStartTime(), 0, 5) }}–{{ substr($todaySchedule->getEffectiveEndTime(), 0, 5) }}</span>
                            </span>
                        @else
                            <span class="inline-flex items-center gap-1.5 rounded-full bg-surface-muted border border-line px-3 py-1 text-xs font-semibold text-ink-muted">
                                {{ __('dashboard.no_shift_today') }}
                            </span>
                        @endif

                        <!-- Pill Radius GPS Dinamis -->
                        <span x-show="isGpsVerified && isInsideGeofence"
                              x-cloak
                              class="inline-flex items-center gap-1.5 rounded-full bg-emerald-500/10 border border-emerald-500/20 px-3 py-1 text-xs font-semibold text-emerald-700 dark:text-emerald-300">
                            <span class="h-2 w-2 rounded-full bg-emerald-500 shrink-0"></span>
                            <span>{{ __('dashboard.gps_inside_hotel') }}</span>
                            <span class="font-mono text-2xs opacity-80" x-text="'(' + distanceMeters + 'm' + (gpsAccuracyMeters !== null && isGpsWeakAccuracy ? ', ±' + gpsAccuracyMeters + 'm' : '') + ')'"></span>
                            <button type="button"
                                    @click="retryGps()"
                                    :disabled="isGpsChecking"
                                    aria-label="{{ __('attendance.btn_refresh_gps') }}"
                                    title="{{ __('attendance.btn_refresh_gps') }}"
                                    class="ml-0.5 inline-flex items-center justify-center rounded-full p-0.5 hover:bg-emerald-500/20 transition cursor-pointer disabled:opacity-50 disabled:cursor-not-allowed">
                                <svg class="w-3 h-3 shrink-0" xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24" stroke-width="2" stroke="currentColor" aria-hidden="true">
                                    <path stroke-linecap="round" stroke-linejoin="round" d="M16.023 9.348h4.992v-.001M2.985 19.644v-4.992m0 0h4.992m-4.993 0 3.181 3.183a8.25 8.25 0 0 0 13.803-3.7M4.031 9.865a8.25 8.25 0 0 1 13.803-3.7l3.181 3.182m0-4.991v4.99" />
                                </svg>
                            </button>
                        </span>

                        <span x-show="isGpsVerified && !isInsideGeofence"
                              x-cloak
                              class="inline-flex items-center gap-1.5 rounded-full bg-amber-500/10 border border-amber-500/30 px-3 py-1 text-xs font-semibold text-amber-700 dark:text-amber-300">
                            <svg class="w-3.5 h-3.5 shrink-0" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                                <path d="M12 9v3.75m-9.303 3.376c-.866 1.5.217 3.374 1.948 3.374h14.71c1.73 0 2.813-1.874 1.948-3.374L13.949 3.378c-.866-1.5-3.032-1.5-3.898 0L2.697 16.126ZM12 15.75h.007v.008H12v-.008Z" />
                            </svg>
                            <span>{{ __('dashboard.gps_outside_hotel') }}</span>
                            <span class="font-mono text-2xs opacity-80" x-text="'(' + distanceMeters + 'm' + (gpsAccuracyMeters !== null ? ', ±' + gpsAccuracyMeters + 'm' : '') + ')'"></span>
                            <button type="button"
                                    @click="retryGps()"
                                    :disabled="isGpsChecking"
                                    aria-label="{{ __('attendance.btn_refresh_gps') }}"
                                    title="{{ __('attendance.btn_refresh_gps') }}"
                                    class="ml-0.5 inline-flex items-center justify-center rounded-full p-0.5 hover:bg-amber-500/20 transition cursor-pointer disabled:opacity-50 disabled:cursor-not-allowed">
                                <svg class="w-3 h-3 shrink-0" xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24" stroke-width="2" stroke="currentColor" aria-hidden="true">
                                    <path stroke-linecap="round" stroke-linejoin="round" d="M16.023 9.348h4.992v-.001M2.985 19.644v-4.992m0 0h4.992m-4.993 0 3.181 3.183a8.25 8.25 0 0 0 13.803-3.7M4.031 9.865a8.25 8.25 0 0 1 13.803-3.7l3.181 3.182m0-4.991v4.99" />
                                </svg>
                            </button>
                        </span>

                        <span x-show="isGpsVerified && isGpsWeakAccuracy"
                              x-cloak
                              role="status"
                              class="inline-flex items-center gap-1.5 rounded-full border border-amber-500/30 bg-amber-500/10 px-3 py-1 text-2xs font-medium text-amber-800 dark:text-amber-300">
                            <span x-text="i18n.gpsWeakSignalHint.replace(':accuracy', gpsAccuracyMeters)"></span>
                        </span>

                        <span x-show="isGpsChecking"
                              class="inline-flex items-center gap-1.5 rounded-full bg-surface-muted border border-line px-3 py-1 text-xs font-medium text-ink-muted">
                            <svg class="w-3.5 h-3.5 animate-spin text-accent shrink-0" xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24" aria-hidden="true">
                                <circle class="opacity-25" cx="12" cy="12" r="10" stroke="currentColor" stroke-width="3"></circle>
                                <path class="opacity-75" fill="currentColor" d="M4 12a8 8 0 0 1 8-8V0C5.373 0 0 5.373 0 12h4Z"></path>
                            </svg>
                            <span>{{ __('attendance.gps_verifying_location') }}</span>
                        </span>

                        <button type="button"
                                x-show="isGpsFailed"
                                x-cloak
                                @click="retryGps()"
                                class="inline-flex items-center gap-1.5 rounded-full bg-red-500/10 border border-red-500/30 px-3 py-1 text-xs font-semibold text-red-700 dark:text-red-300 hover:bg-red-500/15 cursor-pointer transition">
                            <svg class="w-3.5 h-3.5 shrink-0" xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24" stroke-width="2" stroke="currentColor" aria-hidden="true">
                                <path stroke-linecap="round" stroke-linejoin="round" d="M16.023 9.348h4.992v-.001M2.985 19.644v-4.992m0 0h4.992m-4.993 0 3.181 3.183a8.25 8.25 0 0 0 13.803-3.7M4.031 9.865a8.25 8.25 0 0 1 13.803-3.7l3.181 3.182m0-4.991v4.99" />
                            </svg>
                            <span>{{ __('attendance.btn_retry_gps') }}</span>
                        </button>

                        <!-- Badge Provisional DP (Jika Hari Libur Nasional / Tanggal Merah) -->
                        @if (($isHoliday ?? false) || ($todayAttendance?->is_provisional_dp ?? false))
                            @if ($todayAttendance?->isDpCommitted())
                                <span title="{{ __('attendance.tooltip_dp_committed') }}"
                                      class="inline-flex items-center gap-1 px-2.5 py-1 rounded-full text-2xs font-semibold bg-emerald-500/10 text-emerald-700 dark:text-emerald-300 border border-emerald-500/20">
                                    <svg class="w-3.5 h-3.5 shrink-0" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                                        <path d="M9.813 15.904L9 18.75l-.813-2.846a4.5 4.5 0 00-3.09-3.09L2.25 12l2.846-.813a4.5 4.5 0 003.09-3.09L9 5.25l.813 2.846a4.5 4.5 0 003.09 3.09L15.75 12l-2.846.813a4.5 4.5 0 00-3.09 3.09z" />
                                    </svg>
                                    <span>{{ __('attendance.badge_dp_committed') }}</span>
                                </span>
                            @else
                                <span title="{{ __('attendance.tooltip_provisional_dp') }}"
                                      class="inline-flex items-center gap-1 px-2.5 py-1 rounded-full text-2xs font-semibold bg-purple-500/10 text-purple-700 dark:text-purple-300 border border-purple-500/20">
                                    <svg class="w-3.5 h-3.5 shrink-0" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                                        <path d="M9.813 15.904L9 18.75l-.813-2.846a4.5 4.5 0 00-3.09-3.09L2.25 12l2.846-.813a4.5 4.5 0 003.09-3.09L9 5.25l.813 2.846a4.5 4.5 0 003.09 3.09L15.75 12l-2.846.813a4.5 4.5 0 00-3.09 3.09z" />
                                    </svg>
                                    <span>{{ __('attendance.badge_provisional_dp') }}</span>
                                </span>
                            @endif
                        @endif

                        <!-- Ringkasan Kompak Saldo Cuti Tahunan (AL) & Saldo DP Aktif (DP) -->
                        <span class="inline-flex items-center gap-1.5 rounded-full bg-surface-muted border border-line px-3 py-1 text-2xs font-semibold text-ink">
                            <span class="text-ink-muted">{{ __('dashboard.al_balance_label') }}:</span>
                            <span class="font-mono font-bold text-ink">{{ (int) ($annualLeaveBalance ?? 0) }} {{ __('dashboard.days_short') }}</span>
                        </span>

                        <span class="inline-flex items-center gap-1.5 rounded-full bg-surface-muted border border-line px-3 py-1 text-2xs font-semibold text-ink">
                            <span class="text-ink-muted">{{ __('dashboard.dp_balance_label') }}:</span>
                            <span class="font-mono font-bold text-ink">{{ (int) ($dpBalance ?? 0) }} {{ __('dashboard.days_short') }}</span>
                        </span>

                        <span class="inline-flex items-center gap-1.5 rounded-full bg-surface-muted border border-line px-3 py-1 text-2xs font-semibold text-ink">
                            <span class="text-ink-muted">{{ __('dashboard.eo_balance_label') }}:</span>
                            <span class="font-mono font-bold text-ink">{{ (int) ($eoBalance ?? 0) }} {{ __('dashboard.days_short') }}</span>
                        </span>
                    </div>

                    <!-- Baris Tindakan Cepat (One-Touch Action) -->
                    <div class="flex flex-col gap-2.5 w-full lg:w-auto lg:min-w-[20rem] shrink-0">
                        @if ($isClockInBlockedByUnscheduledPolicy ?? false)
                            <div role="status"
                                 class="rounded-xl border border-amber-500/40 bg-amber-500/10 px-3.5 py-2.5 text-xs font-medium text-amber-900 dark:text-amber-200 flex items-start gap-2">
                                <svg class="w-4 h-4 shrink-0 mt-0.5 text-amber-600 dark:text-amber-300" xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24" stroke-width="2" stroke="currentColor" aria-hidden="true">
                                    <path stroke-linecap="round" stroke-linejoin="round" d="M16.5 10.5V6.75a4.5 4.5 0 1 0-9 0v3.75m-.75 11.25h10.5a2.25 2.25 0 0 0 2.25-2.25v-6.75a2.25 2.25 0 0 0-2.25-2.25H6.75a2.25 2.25 0 0 0-2.25 2.25v6.75a2.25 2.25 0 0 0 2.25 2.25Z" />
                                </svg>
                                <span>{{ __('attendance.unscheduled_clock_in_policy_notice') }}</span>
                            </div>
                        @endif

                        @if ($isWaitingNextSession)
                            {{-- Kondisi Split Shift: Sesi 1 Selesai, Menunggu / Siap Clock-In Sesi Berikutnya --}}
                            <div class="inline-flex items-center gap-2 rounded-xl bg-amber-500/10 border border-amber-500/30 px-3.5 py-2.5 text-xs font-semibold text-amber-800 dark:text-amber-300">
                                <span class="h-2 w-2 rounded-full bg-amber-500 shrink-0"></span>
                                <span>{{ __('attendance.split_session_1_done_waiting', ['time' => $nextSessionStartTime ?: '--:--']) }}</span>
                            </div>

                            <button type="button"
                                    x-show="!isGpsVerified || isInsideGeofence"
                                    @click="startClockIn()"
                                    disabled
                                    :disabled="isClockInLocked"
                                    class="bg-accent hover:opacity-95 text-white w-full py-4 px-6 text-base sm:text-lg font-bold rounded-2xl shadow-md transition-all active:scale-[0.99] flex items-center justify-center gap-3 cursor-pointer disabled:opacity-50 disabled:cursor-not-allowed">
                                <svg x-show="isGpsChecking" class="w-5 h-5 shrink-0 animate-spin" xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24" aria-hidden="true">
                                    <circle class="opacity-25" cx="12" cy="12" r="10" stroke="currentColor" stroke-width="3"></circle>
                                    <path class="opacity-75" fill="currentColor" d="M4 12a8 8 0 0 1 8-8V0C5.373 0 0 5.373 0 12h4Z"></path>
                                </svg>
                                <svg x-show="!isGpsChecking" x-cloak class="w-6 h-6 shrink-0" xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24" stroke-width="2" stroke="currentColor" aria-hidden="true">
                                    <path stroke-linecap="round" stroke-linejoin="round" d="M15.75 9V5.25A2.25 2.25 0 0 0 13.5 3h-6a2.25 2.25 0 0 0-2.25 2.25v13.5A2.25 2.25 0 0 0 7.5 21h6a2.25 2.25 0 0 0 2.25-2.25V15m3 0 3-3m0 0-3-3m3 3H9" />
                                </svg>
                                <span x-text="isGpsChecking ? i18n.gpsVerifyingShort : '{{ __('dashboard.clock_in_now') }}'">{{ __('dashboard.clock_in_now') }}</span>
                            </button>

                            <button type="button"
                                    x-show="isGpsVerified && !isInsideGeofence"
                                    x-cloak
                                    @click="openOutsideModal()"
                                    disabled
                                    :disabled="isClockInLocked"
                                    class="bg-accent hover:opacity-95 text-white w-full py-4 px-6 text-base sm:text-lg font-bold rounded-2xl shadow-md transition-all active:scale-[0.99] flex items-center justify-center gap-3 cursor-pointer disabled:opacity-50 disabled:cursor-not-allowed">
                                <svg class="w-6 h-6 shrink-0" xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24" stroke-width="2" stroke="currentColor" aria-hidden="true">
                                    <path stroke-linecap="round" stroke-linejoin="round" d="M6.827 6.175A2.31 2.31 0 0 1 5.186 7.23c-.38.054-.757.112-1.134.175C2.999 7.58 2.25 8.507 2.25 9.574V18a2.25 2.25 0 0 0 2.25 2.25h15A2.25 2.25 0 0 0 21.75 18V9.574c0-1.067-.75-1.994-1.802-2.169a47.865 47.865 0 0 0-1.134-.175 2.31 2.31 0 0 1-1.64-1.055l-.822-1.316a2.192 2.192 0 0 0-1.736-1.039 48.774 48.774 0 0 0-5.232 0 2.192 2.192 0 0 0-1.736 1.039l-.821 1.316Z" />
                                    <path stroke-linecap="round" stroke-linejoin="round" d="M16.5 12.75a4.5 4.5 0 1 1-9 0 4.5 4.5 0 0 1 9 0ZM18.75 10.5h.008v.008h-.008V10.5Z" />
                                </svg>
                                <span>{{ __('dashboard.outside_duty_prompt') }}</span>
                            </button>
                        @elseif (! isset($todayAttendance) || ! $todayAttendance)
                            {{-- Kondisi 1: Belum Presensi Masuk --}}
                            <button type="button"
                                    x-show="!isGpsVerified || isInsideGeofence"
                                    @click="startClockIn()"
                                    disabled
                                    :disabled="isClockInLocked"
                                    class="bg-accent hover:opacity-95 text-white w-full py-4 px-6 text-base sm:text-lg font-bold rounded-2xl shadow-md transition-all active:scale-[0.99] flex items-center justify-center gap-3 cursor-pointer disabled:opacity-50 disabled:cursor-not-allowed">
                                <svg x-show="isGpsChecking" class="w-5 h-5 shrink-0 animate-spin" xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24" aria-hidden="true">
                                    <circle class="opacity-25" cx="12" cy="12" r="10" stroke="currentColor" stroke-width="3"></circle>
                                    <path class="opacity-75" fill="currentColor" d="M4 12a8 8 0 0 1 8-8V0C5.373 0 0 5.373 0 12h4Z"></path>
                                </svg>
                                <svg x-show="!isGpsChecking" x-cloak class="w-6 h-6 shrink-0" xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24" stroke-width="2" stroke="currentColor" aria-hidden="true">
                                    <path stroke-linecap="round" stroke-linejoin="round" d="M15.75 9V5.25A2.25 2.25 0 0 0 13.5 3h-6a2.25 2.25 0 0 0-2.25 2.25v13.5A2.25 2.25 0 0 0 7.5 21h6a2.25 2.25 0 0 0 2.25-2.25V15m3 0 3-3m0 0-3-3m3 3H9" />
                                </svg>
                                <span x-text="isGpsChecking ? i18n.gpsVerifyingShort : '{{ __('dashboard.clock_in_now') }}'">{{ __('dashboard.clock_in_now') }}</span>
                            </button>

                            <button type="button"
                                    x-show="isGpsVerified && !isInsideGeofence"
                                    x-cloak
                                    @click="openOutsideModal()"
                                    disabled
                                    :disabled="isClockInLocked"
                                    class="bg-accent hover:opacity-95 text-white w-full py-4 px-6 text-base sm:text-lg font-bold rounded-2xl shadow-md transition-all active:scale-[0.99] flex items-center justify-center gap-3 cursor-pointer disabled:opacity-50 disabled:cursor-not-allowed">
                                <svg class="w-6 h-6 shrink-0" xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24" stroke-width="2" stroke="currentColor" aria-hidden="true">
                                    <path stroke-linecap="round" stroke-linejoin="round" d="M6.827 6.175A2.31 2.31 0 0 1 5.186 7.23c-.38.054-.757.112-1.134.175C2.999 7.58 2.25 8.507 2.25 9.574V18a2.25 2.25 0 0 0 2.25 2.25h15A2.25 2.25 0 0 0 21.75 18V9.574c0-1.067-.75-1.994-1.802-2.169a47.865 47.865 0 0 0-1.134-.175 2.31 2.31 0 0 1-1.64-1.055l-.822-1.316a2.192 2.192 0 0 0-1.736-1.039 48.774 48.774 0 0 0-5.232 0 2.192 2.192 0 0 0-1.736 1.039l-.821 1.316Z" />
                                    <path stroke-linecap="round" stroke-linejoin="round" d="M16.5 12.75a4.5 4.5 0 1 1-9 0 4.5 4.5 0 0 1 9 0ZM18.75 10.5h.008v.008h-.008V10.5Z" />
                                </svg>
                                <span>{{ __('dashboard.outside_duty_prompt') }}</span>
                            </button>
                        @elseif (! $todayAttendance->clock_out_at && $isClosedWithoutClockOut)
                            {{-- Kondisi 2b: Shift ditutup otomatis oleh sistem setelah 12 jam (tanpa Clock-Out) --}}
                            @php
                                $clockInTimeStr = $todayAttendance->clock_in_at?->timezone('Asia/Jakarta')->format('H:i') ?? '--:--';
                                $clockInStatusLabel = match ($todayAttendance->status) {
                                    'late' => __('attendance.status_late') . ($todayAttendance->late_minutes > 0 ? " ({$todayAttendance->late_minutes}m)" : ''),
                                    'early_leave' => __('attendance.status_early_leave'),
                                    'pending_verification' => __('attendance.status_pending_verification'),
                                    'rejected' => __('attendance.status_rejected'),
                                    default => __('attendance.status_on_time'),
                                };
                            @endphp
                            <div class="inline-flex items-center gap-2 rounded-xl bg-surface-muted border border-line px-3.5 py-2.5 text-xs font-semibold text-ink">
                                <span class="h-2 w-2 rounded-full bg-amber-500 shrink-0"></span>
                                <span>{{ __('dashboard.clocked_in_summary', ['time' => $clockInTimeStr, 'status' => $clockInStatusLabel]) }}</span>
                            </div>

                            <div class="inline-flex items-start gap-2.5 rounded-xl bg-amber-500/10 border border-amber-500/20 px-4 py-3 text-xs sm:text-sm font-medium text-amber-800 dark:text-amber-300">
                                <svg class="w-4 h-4 mt-0.5 shrink-0 text-amber-500" xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24" stroke-width="2" stroke="currentColor">
                                    <path stroke-linecap="round" stroke-linejoin="round" d="M12 9v3.75m9-.75a9 9 0 1 1-18 0 9 9 0 0 1 18 0Zm-9 3.75h.008v.008H12v-.008Z" />
                                </svg>
                                <span>{{ __('attendance.system_note_forgot_clock_out') }}</span>
                            </div>
                        @elseif (! $todayAttendance->clock_out_at)
                            {{-- Kondisi 2: Sudah Clock-In, Belum Clock-Out --}}
                            @php
                                $clockInTimeStr = $todayAttendance->clock_in_at?->timezone('Asia/Jakarta')->format('H:i') ?? '--:--';
                                $clockInStatusLabel = match ($todayAttendance->status) {
                                    'late' => __('attendance.status_late') . ($todayAttendance->late_minutes > 0 ? " ({$todayAttendance->late_minutes}m)" : ''),
                                    'pending_verification' => __('attendance.status_pending_verification'),
                                    'rejected' => __('attendance.status_rejected'),
                                    default => __('attendance.status_on_time'),
                                };
                            @endphp
                            <div class="inline-flex items-center gap-2 rounded-xl bg-surface-muted border border-line px-3.5 py-2.5 text-xs font-semibold text-ink">
                                <span class="h-2 w-2 rounded-full bg-emerald-500 shrink-0"></span>
                                <span>{{ __('dashboard.clocked_in_summary', ['time' => $clockInTimeStr, 'status' => $clockInStatusLabel]) }}</span>
                            </div>

                            <button type="button"
                                    @click="startClockOut()"
                                    disabled
                                    :disabled="isClockOutLocked"
                                    class="bg-surface-raised border-2 border-line hover:bg-surface-muted text-ink dark:text-zinc-100 w-full py-4 px-6 text-base sm:text-lg font-bold rounded-2xl shadow-md transition-all active:scale-[0.99] flex items-center justify-center gap-3 cursor-pointer disabled:opacity-50 disabled:cursor-not-allowed">
                                <svg x-show="isGpsChecking" class="w-5 h-5 shrink-0 animate-spin text-accent" xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24" aria-hidden="true">
                                    <circle class="opacity-25" cx="12" cy="12" r="10" stroke="currentColor" stroke-width="3"></circle>
                                    <path class="opacity-75" fill="currentColor" d="M4 12a8 8 0 0 1 8-8V0C5.373 0 0 5.373 0 12h4Z"></path>
                                </svg>
                                <svg x-show="!isGpsChecking" x-cloak class="w-6 h-6 shrink-0" xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24" stroke-width="2" stroke="currentColor" aria-hidden="true">
                                    <path stroke-linecap="round" stroke-linejoin="round" d="M8.25 9V5.25A2.25 2.25 0 0 1 10.5 3h6a2.25 2.25 0 0 1 2.25 2.25v13.5A2.25 2.25 0 0 1 16.5 21h-6a2.25 2.25 0 0 1-2.25-2.25V15m-3 0-3-3m0 0 3-3m-3 3H15" />
                                </svg>
                                <span x-text="isGpsChecking ? i18n.gpsVerifyingShort : '{{ __('dashboard.clock_out_now') }}'">{{ __('dashboard.clock_out_now') }}</span>
                            </button>

                            <div x-show="isGpsVerified && !isInsideGeofence"
                                 x-cloak
                                 role="status"
                                 class="rounded-xl border border-amber-500/40 bg-amber-500/10 px-3.5 py-2.5 text-2xs font-medium text-amber-800 dark:text-amber-300 leading-relaxed"
                                 x-text="i18n.clockOutOutsideRadiusBanner.replace(':radius', radiusLimit).replace(':distance', distanceMeters)"></div>

                            <button type="button"
                                    x-show="isGpsVerified && !isInsideGeofence"
                                    x-cloak
                                    @click="startOutsideClockOut()"
                                    :disabled="isOutsideClockOutLocked"
                                    class="bg-amber-600 hover:bg-amber-700 text-white w-full py-3.5 px-5 text-sm sm:text-base font-bold rounded-2xl shadow-md transition-all active:scale-[0.99] flex items-center justify-center gap-2.5 cursor-pointer disabled:opacity-50 disabled:cursor-not-allowed">
                                <svg class="w-5 h-5 shrink-0" xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24" stroke-width="2" stroke="currentColor" aria-hidden="true">
                                    <path stroke-linecap="round" stroke-linejoin="round" d="M6.827 6.175A2.31 2.31 0 0 1 5.186 7.23c-.38.054-.757.112-1.134.175C2.999 7.58 2.25 8.507 2.25 9.574V18a2.25 2.25 0 0 0 2.25 2.25h15A2.25 2.25 0 0 0 21.75 18V9.574c0-1.067-.75-1.994-1.802-2.169a47.865 47.865 0 0 0-1.134-.175 2.31 2.31 0 0 1-1.64-1.055l-.822-1.316a2.192 2.192 0 0 0-1.736-1.039 48.774 48.774 0 0 0-5.232 0 2.192 2.192 0 0 0-1.736 1.039l-.821 1.316Z" />
                                    <path stroke-linecap="round" stroke-linejoin="round" d="M16.5 12.75a4.5 4.5 0 1 1-9 0 4.5 4.5 0 0 1 9 0ZM18.75 10.5h.008v.008h-.008V10.5Z" />
                                </svg>
                                <span>{{ __('attendance.btn_clock_out_outside') }}</span>
                            </button>
                        @else
                            {{-- Kondisi 3: Sudah Clock-Out --}}
                            @php
                                $clockInTimeStr = $todayAttendance->clock_in_at?->timezone('Asia/Jakarta')->format('H:i') ?? '--:--';
                                $clockOutTimeStr = $todayAttendance->clock_out_at?->timezone('Asia/Jakarta')->format('H:i') ?? '--:--';
                                $workHours = $todayAttendance->getWorkDurationInHours();
                            @endphp
                            <div class="inline-flex items-center gap-2 rounded-xl bg-emerald-500/10 border border-emerald-500/20 px-4 py-2.5 text-xs sm:text-sm font-semibold text-emerald-700 dark:text-emerald-300">
                                <svg class="w-4 h-4 shrink-0 text-emerald-500" xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24" stroke-width="2" stroke="currentColor">
                                    <path stroke-linecap="round" stroke-linejoin="round" d="M9 12.75 11.25 15 15 9.75M21 12a9 9 0 1 1-18 0 9 9 0 0 1 18 0Z" />
                                </svg>
                                <span>{{ __('dashboard.today_completed', ['in' => $clockInTimeStr, 'out' => $clockOutTimeStr, 'hours' => $workHours]) }}</span>
                            </div>
                        @endif

                        @if ($isWaitingNextSession || ! isset($todayAttendance) || ! $todayAttendance || (! $todayAttendance->clock_out_at && ! $isClosedWithoutClockOut))
                            <div x-show="isGpsChecking || isGpsFailed"
                                 x-cloak
                                 class="rounded-xl border border-line bg-surface-muted px-3 py-2 text-2xs text-ink-muted flex items-center justify-between gap-2">
                                <span x-text="isGpsChecking ? i18n.gpsChecking : i18n.gpsLockedShort">{{ __('attendance.gps_locked_wait_short') }}</span>
                                <button type="button"
                                        x-show="isGpsFailed"
                                        x-cloak
                                        @click="retryGps()"
                                        class="inline-flex items-center gap-1 rounded-lg bg-surface px-2.5 py-1 text-2xs font-bold text-ink border border-line hover:bg-surface-raised transition cursor-pointer shrink-0">
                                    {{ __('attendance.btn_retry_gps') }}
                                </button>
                            </div>
                        @endif
                    </div>
                </div>

                <!-- Panduan Kalibrasi GPS Kontekstual (Lintasan Angka 8) -->
                <div id="gps-calibration-guide"
                     x-show="showGpsCalibrationGuide"
                     x-cloak
                     x-transition
                     role="region"
                     aria-label="{{ __('attendance.gps_calibration_title') }}"
                     class="rounded-2xl border border-amber-500/30 bg-surface-muted/60 px-4 py-3 flex flex-col sm:flex-row sm:items-center gap-3.5">
                    <div class="w-16 h-10 rounded-xl border border-line bg-surface flex items-center justify-center shrink-0">
                        <svg viewBox="0 0 64 32" class="w-12 h-6" fill="none" aria-hidden="true">
                            <path d="M16 16c0-5.5 4.2-9 9-9 5.8 0 8.5 5 14 9s8.2 9 14 9c4.8 0 9-3.5 9-9s-4.2-9-9-9c-5.8 0-8.5 5-14 9s-8.2 9-14 9c-4.8 0-9-3.5-9-9Z"
                                  stroke="rgb(var(--c-line-strong))"
                                  stroke-width="2.5"
                                  stroke-linecap="round"
                                  stroke-linejoin="round"
                                  transform="translate(-6 0)" />
                            <path class="gps-figure8-trace"
                                  d="M16 16c0-5.5 4.2-9 9-9 5.8 0 8.5 5 14 9s8.2 9 14 9c4.8 0 9-3.5 9-9s-4.2-9-9-9c-5.8 0-8.5 5-14 9s-8.2 9-14 9c-4.8 0-9-3.5-9-9Z"
                                  stroke="var(--primary-accent)"
                                  stroke-width="2.5"
                                  stroke-linecap="round"
                                  stroke-linejoin="round"
                                  transform="translate(-6 0)" />
                        </svg>
                    </div>

                    <div class="min-w-0 flex-1 space-y-0.5">
                        <p class="text-xs font-bold text-ink">{{ __('attendance.gps_calibration_title') }}</p>
                        <p class="text-2xs text-ink-muted leading-relaxed">{{ __('attendance.gps_calibration_desc') }}</p>
                    </div>

                    <div class="flex items-center gap-2 shrink-0">
                        <button type="button"
                                @click="retryGps()"
                                :disabled="isGpsChecking"
                                class="inline-flex items-center gap-1.5 rounded-xl border border-line bg-surface px-3 py-1.5 text-2xs font-bold text-ink hover:bg-surface-muted transition cursor-pointer disabled:opacity-50 disabled:cursor-not-allowed">
                            <svg class="w-3.5 h-3.5 text-accent shrink-0" xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24" stroke-width="2" stroke="currentColor" aria-hidden="true">
                                <path stroke-linecap="round" stroke-linejoin="round" d="M16.023 9.348h4.992v-.001M2.985 19.644v-4.992m0 0h4.992m-4.993 0 3.181 3.183a8.25 8.25 0 0 0 13.803-3.7M4.031 9.865a8.25 8.25 0 0 1 13.803-3.7l3.181 3.182m0-4.991v4.99" />
                            </svg>
                            <span>{{ __('attendance.btn_refresh_gps') }}</span>
                        </button>
                        <button type="button"
                                @click="gpsCalibrationDismissed = true"
                                aria-label="{{ __('attendance.gps_calibration_dismiss') }}"
                                title="{{ __('attendance.gps_calibration_dismiss') }}"
                                class="inline-flex items-center justify-center rounded-xl border border-transparent p-1.5 text-ink-muted hover:text-ink hover:bg-surface transition cursor-pointer">
                            <svg class="w-4 h-4" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                                <path d="M6 18L18 6M6 6l12 12" />
                            </svg>
                        </button>
                    </div>
                </div>

                <!-- Modal Konfirmasi Pulang Lebih Awal (Early Clock-Out Guard) -->
                <x-ui.modal name="early-clockout-confirm-modal" :title="__('attendance.modal_early_clockout_title')" maxWidth="md">
                    <div class="space-y-4">
                        <p class="text-sm text-ink">{{ __('attendance.modal_early_clockout_desc', ['time' => $effectiveEndTime]) }}</p>
                        <p class="text-xs font-semibold text-amber-700 dark:text-amber-300" x-text="earlyRemainingText"></p>
                        <div class="pt-2 flex items-center justify-end gap-2">
                            <button type="button"
                                    @click="$dispatch('close-modal', 'early-clockout-confirm-modal')"
                                    class="rounded-xl border border-line bg-surface px-4 py-2 text-xs font-semibold text-ink hover:bg-surface-muted transition cursor-pointer">
                                {{ __('common.cancel') }}
                            </button>
                            <button type="button"
                                    @click="$dispatch('close-modal', 'early-clockout-confirm-modal'); pendingClockOutMode === 'outside' ? openOutsideClockOutModal() : openClockOutSelfieModal()"
                                    class="rounded-xl bg-accent px-4 py-2 text-xs font-bold text-white shadow-sm hover:opacity-95 transition cursor-pointer">
                                {{ __('attendance.btn_confirm_early_clockout') }}
                            </button>
                        </div>
                    </div>
                </x-ui.modal>

                <!-- Modal Swafoto Presensi Masuk (Clock-In) -->
                <x-ui.modal name="clock-in-selfie-modal" :title="__('attendance.modal_clock_in_selfie_title')" maxWidth="md">
                    <form @submit.prevent="submitSelfieAttendance('clock-in')" class="space-y-4">
                        <div x-show="gpsErrorMessage !== ''"
                             x-cloak
                             role="alert"
                             :class="gpsErrorType === 'INSECURE_CONTEXT'
                                 ? 'border-red-500/40 bg-red-500/10 text-red-700 dark:text-red-300'
                                 : 'border-amber-500/40 bg-amber-500/10 text-amber-800 dark:text-amber-300'"
                             class="rounded-xl border px-3.5 py-2.5 text-xs flex flex-wrap items-center justify-between gap-2">
                            <span class="font-medium flex-1 min-w-0" x-text="gpsErrorMessage"></span>
                            <button type="button"
                                    @click="retryGps()"
                                    class="inline-flex items-center gap-1 rounded-lg bg-surface px-2.5 py-1 text-2xs font-bold text-ink border border-line hover:bg-surface-muted transition cursor-pointer shrink-0">
                                {{ __('attendance.btn_retry_gps') }}
                            </button>
                        </div>

                        <div x-show="feedbackMessage && !feedbackSuccess"
                             x-cloak
                             role="alert"
                             class="rounded-xl border border-red-500/30 bg-red-500/10 px-3.5 py-2.5 text-xs font-medium text-red-700 dark:text-red-300 flex items-center justify-between gap-2">
                            <span x-text="feedbackMessage"></span>
                            <button type="button" @click="feedbackMessage = ''" class="text-red-600/80 hover:text-red-700 dark:text-red-300 cursor-pointer shrink-0">
                                <svg class="w-4 h-4" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                                    <path d="M6 18L18 6M6 6l12 12" />
                                </svg>
                            </button>
                        </div>

                        <div class="space-y-2">
                            <div class="flex items-center justify-between gap-2">
                                <label class="block text-xs font-semibold text-ink">
                                    {{ __('attendance.take_selfie') }} <span class="text-red-500">*</span>
                                </label>
                                <span x-show="cameraActive && cameraContext === 'clock-in' && !selfieInPreviewUrl"
                                      x-cloak
                                      class="inline-flex items-center rounded-md border border-line bg-surface-muted px-2 py-0.5 text-2xs font-semibold text-ink-muted">{{ __('attendance.camera_front_label') }}</span>
                            </div>

                            <input type="file"
                                   name="photo"
                                   accept="image/*"
                                   capture="user"
                                   @change="handleSelfieInCapture($event)"
                                   class="sr-only"
                                   id="clock-in-camera-input">

                            <div class="rounded-xl border border-dashed border-line bg-surface-muted/40 p-4 text-center space-y-3">
                                <div x-show="Boolean(selfieInPreviewUrl)" x-cloak class="space-y-3">
                                    <img x-show="Boolean(selfieInPreviewUrl)"
                                         :src="selfieInPreviewUrl"
                                         alt="{{ __('attendance.selfie_preview_alt') }}"
                                         class="mx-auto max-h-56 rounded-xl object-cover border border-line shadow-sm" />
                                    <div class="flex flex-wrap items-center justify-center gap-2">
                                        <button type="button"
                                                @click="retakeSelfie('clock-in')"
                                                class="inline-flex items-center gap-1.5 rounded-lg border border-line bg-surface px-3 py-1.5 text-xs font-semibold text-ink hover:bg-surface-muted cursor-pointer transition">
                                            <span>{{ __('attendance.retake_selfie') }}</span>
                                        </button>
                                        <label for="clock-in-camera-input"
                                               class="inline-flex items-center gap-1.5 rounded-lg border border-line bg-surface-muted px-3 py-1.5 text-2xs font-medium text-ink-muted hover:text-ink cursor-pointer transition">
                                            <span>{{ __('attendance.camera_fallback_file') }}</span>
                                        </label>
                                    </div>
                                </div>

                                <div x-show="!selfieInPreviewUrl && cameraActive && cameraContext === 'clock-in'" x-cloak class="space-y-3">
                                    <div class="relative mx-auto max-w-xs overflow-hidden rounded-xl border border-line bg-black aspect-[3/4]">
                                        <video id="clock-in-video"
                                               x-ref="clockInVideo"
                                               x-show="!selfieInPreviewUrl"
                                               autoplay
                                               playsinline
                                               muted
                                               class="w-full h-full object-cover -scale-x-100"></video>
                                    </div>
                                    <div class="flex flex-wrap items-center justify-center gap-2">
                                        <button type="button"
                                                @click="captureCameraPhoto('clock-in')"
                                                class="inline-flex items-center gap-2 rounded-xl bg-accent px-4 py-2 text-xs font-bold text-white shadow-sm hover:opacity-95 cursor-pointer transition">
                                            <span>{{ __('attendance.btn_capture_photo') }}</span>
                                        </button>
                                        <label for="clock-in-camera-input"
                                               class="inline-flex items-center gap-1.5 rounded-xl border border-line bg-surface-muted px-3 py-2 text-2xs font-medium text-ink-muted hover:text-ink cursor-pointer transition">
                                            <span>{{ __('attendance.camera_fallback_file') }}</span>
                                        </label>
                                    </div>
                                </div>

                                <template x-if="!selfieInPreviewUrl && (!cameraActive || cameraContext !== 'clock-in')">
                                    <div class="py-6 space-y-2.5">
                                        <p x-show="cameraError" x-cloak x-text="cameraError" class="text-2xs font-medium text-amber-700 dark:text-amber-300"></p>
                                        <div class="flex flex-wrap items-center justify-center gap-2">
                                            <button type="button"
                                                    x-show="cameraSupported"
                                                    @click="startCamera('clock-in')"
                                                    class="inline-flex items-center gap-2 rounded-xl bg-accent px-4 py-2.5 text-xs font-bold text-white shadow-sm hover:opacity-95 cursor-pointer transition">
                                                <svg class="w-4 h-4 shrink-0" xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24" stroke-width="2" stroke="currentColor">
                                                    <path stroke-linecap="round" stroke-linejoin="round" d="M6.827 6.175A2.31 2.31 0 0 1 5.186 7.23c-.38.054-.757.112-1.134.175C2.999 7.58 2.25 8.507 2.25 9.574V18a2.25 2.25 0 0 0 2.25 2.25h15A2.25 2.25 0 0 0 21.75 18V9.574c0-1.067-.75-1.994-1.802-2.169a47.865 47.865 0 0 0-1.134-.175 2.31 2.31 0 0 1-1.64-1.055l-.822-1.316a2.192 2.192 0 0 0-1.736-1.039 48.774 48.774 0 0 0-5.232 0 2.192 2.192 0 0 0-1.736 1.039l-.821 1.316Z" />
                                                    <path stroke-linecap="round" stroke-linejoin="round" d="M16.5 12.75a4.5 4.5 0 1 1-9 0 4.5 4.5 0 0 1 9 0ZM18.75 10.5h.008v.008h-.008V10.5Z" />
                                                </svg>
                                                <span>{{ __('attendance.take_selfie') }}</span>
                                            </button>
                                            <label for="clock-in-camera-input"
                                                   :class="cameraSupported ? 'border border-line bg-surface text-ink hover:bg-surface-muted' : 'bg-accent text-white hover:opacity-95 shadow-sm'"
                                                   class="inline-flex items-center gap-2 rounded-xl px-4 py-2.5 text-xs font-bold cursor-pointer transition">
                                                <span x-text="cameraSupported ? @js(__('attendance.camera_fallback_file')) : @js(__('attendance.take_selfie'))"></span>
                                            </label>
                                        </div>
                                        <p class="text-2xs text-ink-muted">
                                            {{ __('attendance.camera_direct_hint') }}
                                        </p>
                                    </div>
                                </template>
                            </div>
                        </div>

                        <div class="pt-2 flex items-center justify-end gap-2">
                            <button type="button"
                                    @click="stopCamera(); $dispatch('close-modal', 'clock-in-selfie-modal')"
                                    :disabled="submitting"
                                    class="rounded-xl border border-line bg-surface px-4 py-2 text-xs font-semibold text-ink hover:bg-surface-muted transition cursor-pointer">
                                {{ __('common.cancel') }}
                            </button>

                            <button type="submit"
                                    :disabled="submitting || !selfieInFile || !isOnline || !isGpsVerified"
                                    class="inline-flex items-center gap-2 rounded-xl bg-accent px-4 py-2 text-xs font-bold text-white shadow-sm hover:opacity-95 disabled:opacity-50 disabled:cursor-not-allowed transition cursor-pointer">
                                <span x-text="submitting ? '{{ __('attendance.compressing_uploading') }}' : '{{ __('attendance.btn_submit_clock_in') }}'"></span>
                            </button>
                        </div>
                    </form>
                </x-ui.modal>

                <!-- Modal Swafoto Presensi Pulang (Clock-Out) -->
                <x-ui.modal name="clock-out-selfie-modal" :title="__('attendance.modal_clock_out_selfie_title')" maxWidth="md">
                    <form @submit.prevent="submitSelfieAttendance('clock-out')" class="space-y-4">
                        <div x-show="distanceMeters !== null && !isInsideGeofence"
                             x-cloak
                             role="status"
                             class="rounded-xl border border-amber-500/30 bg-amber-500/10 px-3.5 py-2.5 text-xs font-medium text-amber-800 dark:text-amber-300 flex flex-wrap items-center justify-between gap-2">
                            <div class="flex items-center gap-2 min-w-0">
                                <svg class="w-4 h-4 shrink-0" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                                    <path d="M12 9v3.75m-9.303 3.376c-.866 1.5.217 3.374 1.948 3.374h14.71c1.73 0 2.813-1.874 1.948-3.374L13.949 3.378c-.866-1.5-3.032-1.5-3.898 0L2.697 16.126ZM12 15.75h.007v.008H12v-.008Z" />
                                </svg>
                                <span>{{ __('dashboard.gps_outside_hotel') }}</span>
                                <span class="font-mono text-2xs opacity-85" x-text="'(' + distanceMeters + 'm' + (gpsAccuracyMeters !== null ? ', ±' + gpsAccuracyMeters + 'm' : '') + ')'"></span>
                            </div>
                            <button type="button"
                                    @click="retryGps()"
                                    :disabled="isGpsChecking"
                                    class="inline-flex items-center gap-1 rounded-lg bg-surface px-2.5 py-1 text-2xs font-bold text-ink border border-line hover:bg-surface-muted transition cursor-pointer shrink-0 disabled:opacity-50 disabled:cursor-not-allowed">
                                {{ __('attendance.btn_refresh_gps') }}
                            </button>
                        </div>

                        <div x-show="gpsErrorMessage !== ''"
                             x-cloak
                             role="alert"
                             :class="gpsErrorType === 'INSECURE_CONTEXT'
                                 ? 'border-red-500/40 bg-red-500/10 text-red-700 dark:text-red-300'
                                 : 'border-amber-500/40 bg-amber-500/10 text-amber-800 dark:text-amber-300'"
                             class="rounded-xl border px-3.5 py-2.5 text-xs flex flex-wrap items-center justify-between gap-2">
                            <span class="font-medium flex-1 min-w-0" x-text="gpsErrorMessage"></span>
                            <button type="button"
                                    @click="retryGps()"
                                    class="inline-flex items-center gap-1 rounded-lg bg-surface px-2.5 py-1 text-2xs font-bold text-ink border border-line hover:bg-surface-muted transition cursor-pointer shrink-0">
                                {{ __('attendance.btn_retry_gps') }}
                            </button>
                        </div>

                        <div x-show="feedbackMessage && !feedbackSuccess"
                             x-cloak
                             role="alert"
                             class="rounded-xl border border-red-500/30 bg-red-500/10 px-3.5 py-2.5 text-xs font-medium text-red-700 dark:text-red-300 flex items-center justify-between gap-2">
                            <span x-text="feedbackMessage"></span>
                            <button type="button" @click="feedbackMessage = ''" class="text-red-600/80 hover:text-red-700 dark:text-red-300 cursor-pointer shrink-0">
                                <svg class="w-4 h-4" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                                    <path d="M6 18L18 6M6 6l12 12" />
                                </svg>
                            </button>
                        </div>

                        <div class="space-y-2">
                            <div class="flex items-center justify-between gap-2">
                                <label class="block text-xs font-semibold text-ink">
                                    {{ __('attendance.take_selfie') }} <span class="text-red-500">*</span>
                                </label>
                                <span x-show="cameraActive && cameraContext === 'clock-out' && !selfieOutPreviewUrl"
                                      x-cloak
                                      class="inline-flex items-center rounded-md border border-line bg-surface-muted px-2 py-0.5 text-2xs font-semibold text-ink-muted">{{ __('attendance.camera_front_label') }}</span>
                            </div>

                            <input type="file"
                                   name="photo"
                                   accept="image/*"
                                   capture="user"
                                   @change="handleSelfieOutCapture($event)"
                                   class="sr-only"
                                   id="clock-out-camera-input">

                            <div class="rounded-xl border border-dashed border-line bg-surface-muted/40 p-4 text-center space-y-3">
                                <div x-show="Boolean(selfieOutPreviewUrl)" x-cloak class="space-y-3">
                                    <img x-show="Boolean(selfieOutPreviewUrl)"
                                         :src="selfieOutPreviewUrl"
                                         alt="{{ __('attendance.selfie_preview_alt') }}"
                                         class="mx-auto max-h-56 rounded-xl object-cover border border-line shadow-sm" />
                                    <div class="flex flex-wrap items-center justify-center gap-2">
                                        <button type="button"
                                                @click="retakeSelfie('clock-out')"
                                                class="inline-flex items-center gap-1.5 rounded-lg border border-line bg-surface px-3 py-1.5 text-xs font-semibold text-ink hover:bg-surface-muted cursor-pointer transition">
                                            <span>{{ __('attendance.retake_selfie') }}</span>
                                        </button>
                                        <label for="clock-out-camera-input"
                                               class="inline-flex items-center gap-1.5 rounded-lg border border-line bg-surface-muted px-3 py-1.5 text-2xs font-medium text-ink-muted hover:text-ink cursor-pointer transition">
                                            <span>{{ __('attendance.camera_fallback_file') }}</span>
                                        </label>
                                    </div>
                                </div>

                                <div x-show="!selfieOutPreviewUrl && cameraActive && cameraContext === 'clock-out'" x-cloak class="space-y-3">
                                    <div class="relative mx-auto max-w-xs overflow-hidden rounded-xl border border-line bg-black aspect-[3/4]">
                                        <video id="clock-out-video"
                                               x-ref="clockOutVideo"
                                               x-show="!selfieOutPreviewUrl"
                                               autoplay
                                               playsinline
                                               muted
                                               class="w-full h-full object-cover -scale-x-100"></video>
                                    </div>
                                    <div class="flex flex-wrap items-center justify-center gap-2">
                                        <button type="button"
                                                @click="captureCameraPhoto('clock-out')"
                                                class="inline-flex items-center gap-2 rounded-xl bg-accent px-4 py-2 text-xs font-bold text-white shadow-sm hover:opacity-95 cursor-pointer transition">
                                            <span>{{ __('attendance.btn_capture_photo') }}</span>
                                        </button>
                                        <label for="clock-out-camera-input"
                                               class="inline-flex items-center gap-1.5 rounded-xl border border-line bg-surface-muted px-3 py-2 text-2xs font-medium text-ink-muted hover:text-ink cursor-pointer transition">
                                            <span>{{ __('attendance.camera_fallback_file') }}</span>
                                        </label>
                                    </div>
                                </div>

                                <template x-if="!selfieOutPreviewUrl && (!cameraActive || cameraContext !== 'clock-out')">
                                    <div class="py-6 space-y-2.5">
                                        <p x-show="cameraError" x-cloak x-text="cameraError" class="text-2xs font-medium text-amber-700 dark:text-amber-300"></p>
                                        <div class="flex flex-wrap items-center justify-center gap-2">
                                            <button type="button"
                                                    x-show="cameraSupported"
                                                    @click="startCamera('clock-out')"
                                                    class="inline-flex items-center gap-2 rounded-xl bg-accent px-4 py-2.5 text-xs font-bold text-white shadow-sm hover:opacity-95 cursor-pointer transition">
                                                <svg class="w-4 h-4 shrink-0" xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24" stroke-width="2" stroke="currentColor">
                                                    <path stroke-linecap="round" stroke-linejoin="round" d="M6.827 6.175A2.31 2.31 0 0 1 5.186 7.23c-.38.054-.757.112-1.134.175C2.999 7.58 2.25 8.507 2.25 9.574V18a2.25 2.25 0 0 0 2.25 2.25h15A2.25 2.25 0 0 0 21.75 18V9.574c0-1.067-.75-1.994-1.802-2.169a47.865 47.865 0 0 0-1.134-.175 2.31 2.31 0 0 1-1.64-1.055l-.822-1.316a2.192 2.192 0 0 0-1.736-1.039 48.774 48.774 0 0 0-5.232 0 2.192 2.192 0 0 0-1.736 1.039l-.821 1.316Z" />
                                                    <path stroke-linecap="round" stroke-linejoin="round" d="M16.5 12.75a4.5 4.5 0 1 1-9 0 4.5 4.5 0 0 1 9 0ZM18.75 10.5h.008v.008h-.008V10.5Z" />
                                                </svg>
                                                <span>{{ __('attendance.take_selfie') }}</span>
                                            </button>
                                            <label for="clock-out-camera-input"
                                                   :class="cameraSupported ? 'border border-line bg-surface text-ink hover:bg-surface-muted' : 'bg-accent text-white hover:opacity-95 shadow-sm'"
                                                   class="inline-flex items-center gap-2 rounded-xl px-4 py-2.5 text-xs font-bold cursor-pointer transition">
                                                <span x-text="cameraSupported ? @js(__('attendance.camera_fallback_file')) : @js(__('attendance.take_selfie'))"></span>
                                            </label>
                                        </div>
                                        <p class="text-2xs text-ink-muted">
                                            {{ __('attendance.camera_direct_hint') }}
                                        </p>
                                    </div>
                                </template>
                            </div>
                        </div>

                        <div x-show="distanceMeters !== null && !isInsideGeofence" x-cloak class="space-y-1.5">
                            <label for="dashboard_clock_out_notes" class="block text-xs font-semibold text-ink">
                                {{ __('attendance.outside_notes_label') }}
                            </label>
                            <textarea id="dashboard_clock_out_notes"
                                      x-model="clockOutNotes"
                                      rows="2"
                                      maxlength="500"
                                      placeholder="{{ __('attendance.outside_notes_placeholder') }}"
                                      class="w-full rounded-xl border border-line bg-surface-muted px-3 py-2 text-xs text-ink placeholder:text-ink-muted/70 focus:outline-none focus:ring-2 focus:ring-accent"></textarea>
                        </div>

                        <div class="pt-2 flex items-center justify-end gap-2">
                            <button type="button"
                                    @click="stopCamera(); $dispatch('close-modal', 'clock-out-selfie-modal')"
                                    :disabled="submitting"
                                    class="rounded-xl border border-line bg-surface px-4 py-2 text-xs font-semibold text-ink hover:bg-surface-muted transition cursor-pointer">
                                {{ __('common.cancel') }}
                            </button>

                            <button type="submit"
                                    :disabled="submitting || !selfieOutFile || !isOnline || !isGpsVerified"
                                    class="inline-flex items-center gap-2 rounded-xl bg-accent px-4 py-2 text-xs font-bold text-white shadow-sm hover:opacity-95 disabled:opacity-50 disabled:cursor-not-allowed transition cursor-pointer">
                                <span x-text="submitting ? '{{ __('attendance.compressing_uploading') }}' : '{{ __('attendance.btn_submit_clock_out') }}'"></span>
                            </button>
                        </div>
                    </form>
                </x-ui.modal>

                <!-- Modal Clock-Out Luar Area (Wajib Alasan & Swafoto) -->
                <x-ui.modal name="clock-out-outside-modal" :title="__('attendance.modal_clock_out_outside_title')" maxWidth="lg">
                    <form @submit.prevent="submitOutsideClockOut()" class="space-y-4">
                        <div x-show="distanceMeters !== null"
                             x-cloak
                             role="status"
                             class="rounded-xl border border-amber-500/30 bg-amber-500/10 px-3.5 py-2.5 text-xs font-medium text-amber-800 dark:text-amber-300 flex flex-wrap items-center justify-between gap-2">
                            <span class="flex-1 min-w-0"
                                  x-text="i18n.clockOutOutsideRadiusBanner.replace(':radius', radiusLimit).replace(':distance', distanceMeters)"></span>
                            <button type="button"
                                    @click="retryGps()"
                                    :disabled="isGpsChecking"
                                    class="inline-flex items-center gap-1 rounded-lg bg-surface px-2.5 py-1 text-2xs font-bold text-ink border border-line hover:bg-surface-muted transition cursor-pointer shrink-0 disabled:opacity-50 disabled:cursor-not-allowed">
                                {{ __('attendance.btn_refresh_gps') }}
                            </button>
                        </div>

                        <div x-show="gpsErrorMessage !== ''"
                             x-cloak
                             role="alert"
                             :class="gpsErrorType === 'INSECURE_CONTEXT' || gpsState === 'denied' || gpsState === 'unsupported'
                                 ? 'border-red-500/40 bg-red-500/10 text-red-700 dark:text-red-300'
                                 : 'border-amber-500/40 bg-amber-500/10 text-amber-800 dark:text-amber-300'"
                             class="rounded-xl border px-3.5 py-2.5 text-xs flex flex-wrap items-center justify-between gap-2">
                            <span class="font-medium flex-1 min-w-0" x-text="gpsErrorMessage"></span>
                            <button type="button"
                                    @click="retryGps()"
                                    class="inline-flex items-center gap-1 rounded-lg bg-surface px-2.5 py-1 text-2xs font-bold text-ink border border-line hover:bg-surface-muted transition cursor-pointer shrink-0">
                                {{ __('attendance.btn_retry_gps') }}
                            </button>
                        </div>

                        <div x-show="feedbackMessage && !feedbackSuccess"
                             x-cloak
                             role="alert"
                             class="rounded-xl border border-red-500/30 bg-red-500/10 px-3.5 py-2.5 text-xs font-medium text-red-700 dark:text-red-300 flex items-center justify-between gap-2">
                            <span x-text="feedbackMessage"></span>
                            <button type="button" @click="feedbackMessage = ''" class="text-red-600/80 hover:text-red-700 dark:text-red-300 cursor-pointer shrink-0">
                                <svg class="w-4 h-4" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                                    <path d="M6 18L18 6M6 6l12 12" />
                                </svg>
                            </button>
                        </div>

                        <div class="space-y-2">
                            <div class="flex items-center justify-between gap-2">
                                <label class="block text-xs font-semibold text-ink">
                                    {{ __('attendance.take_selfie') }} <span class="text-red-500">*</span>
                                </label>
                                <span x-show="cameraActive && cameraContext === 'clock-out-outside' && !outsideClockOutPreviewUrl"
                                      x-cloak
                                      class="inline-flex items-center rounded-md border border-line bg-surface-muted px-2 py-0.5 text-2xs font-semibold text-ink-muted">{{ __('attendance.camera_front_label') }}</span>
                            </div>

                            <input type="file"
                                   name="photo"
                                   accept="image/*"
                                   capture="user"
                                   @change="handleOutsideClockOutCapture($event)"
                                   class="sr-only"
                                   id="clock-out-outside-camera-input">

                            <div class="rounded-xl border border-dashed border-line bg-surface-muted/40 p-4 text-center space-y-3">
                                <div x-show="Boolean(outsideClockOutPreviewUrl)" x-cloak class="space-y-3">
                                    <img x-show="Boolean(outsideClockOutPreviewUrl)"
                                         :src="outsideClockOutPreviewUrl"
                                         alt="{{ __('attendance.selfie_preview_alt') }}"
                                         class="mx-auto max-h-52 rounded-xl object-cover border border-line shadow-sm" />
                                    <div class="flex flex-wrap items-center justify-center gap-2">
                                        <button type="button"
                                                @click="retakeSelfie('clock-out-outside')"
                                                class="inline-flex items-center gap-1.5 rounded-lg border border-line bg-surface px-3 py-1.5 text-xs font-semibold text-ink hover:bg-surface-muted cursor-pointer transition">
                                            <span>{{ __('attendance.retake_selfie') }}</span>
                                        </button>
                                        <label for="clock-out-outside-camera-input"
                                               class="inline-flex items-center gap-1.5 rounded-lg border border-line bg-surface-muted px-3 py-1.5 text-2xs font-medium text-ink-muted hover:text-ink cursor-pointer transition">
                                            <span>{{ __('attendance.camera_fallback_file') }}</span>
                                        </label>
                                    </div>
                                </div>

                                <div x-show="!outsideClockOutPreviewUrl && cameraActive && cameraContext === 'clock-out-outside'" x-cloak class="space-y-3">
                                    <div class="relative mx-auto max-w-xs overflow-hidden rounded-xl border border-line bg-black aspect-[3/4]">
                                        <video id="clock-out-outside-video"
                                               x-ref="clockOutOutsideVideo"
                                               x-show="!outsideClockOutPreviewUrl"
                                               autoplay
                                               playsinline
                                               muted
                                               class="w-full h-full object-cover -scale-x-100"></video>
                                    </div>
                                    <div class="flex flex-wrap items-center justify-center gap-2">
                                        <button type="button"
                                                @click="captureCameraPhoto('clock-out-outside')"
                                                class="inline-flex items-center gap-2 rounded-xl bg-accent px-4 py-2 text-xs font-bold text-white shadow-sm hover:opacity-95 cursor-pointer transition">
                                            <span>{{ __('attendance.btn_capture_photo') }}</span>
                                        </button>
                                        <label for="clock-out-outside-camera-input"
                                               class="inline-flex items-center gap-1.5 rounded-xl border border-line bg-surface-muted px-3 py-2 text-2xs font-medium text-ink-muted hover:text-ink cursor-pointer transition">
                                            <span>{{ __('attendance.camera_fallback_file') }}</span>
                                        </label>
                                    </div>
                                </div>

                                <template x-if="!outsideClockOutPreviewUrl && (!cameraActive || cameraContext !== 'clock-out-outside')">
                                    <div class="py-4 space-y-2.5">
                                        <p x-show="cameraError" x-cloak x-text="cameraError" class="text-2xs font-medium text-amber-700 dark:text-amber-300"></p>
                                        <div class="flex flex-wrap items-center justify-center gap-2">
                                            <button type="button"
                                                    x-show="cameraSupported"
                                                    @click="startCamera('clock-out-outside')"
                                                    class="inline-flex items-center gap-2 rounded-xl bg-accent px-4 py-2.5 text-xs font-bold text-white shadow-sm hover:opacity-95 cursor-pointer transition">
                                                <span>{{ __('attendance.take_selfie') }}</span>
                                            </button>
                                            <label for="clock-out-outside-camera-input"
                                                   :class="cameraSupported ? 'border border-line bg-surface text-ink hover:bg-surface-muted' : 'bg-accent text-white hover:opacity-95 shadow-sm'"
                                                   class="inline-flex items-center gap-2 rounded-xl px-4 py-2.5 text-xs font-bold cursor-pointer transition">
                                                <span x-text="cameraSupported ? @js(__('attendance.camera_fallback_file')) : @js(__('attendance.take_selfie'))"></span>
                                            </label>
                                        </div>
                                        <p class="text-2xs text-ink-muted">
                                            {{ __('attendance.camera_direct_hint') }}
                                        </p>
                                    </div>
                                </template>
                            </div>
                        </div>

                        <div class="space-y-1.5">
                            <div class="flex items-center justify-between gap-2">
                                <label for="dashboard_clock_out_outside_reason" class="block text-xs font-semibold text-ink">
                                    {{ __('attendance.clock_out_outside_reason_label') }} <span class="text-red-500">*</span>
                                </label>
                                <span class="font-mono text-2xs"
                                      :class="outsideClockOutReason.trim().length >= 5 ? 'text-emerald-600 dark:text-emerald-400' : 'text-ink-muted'"
                                      x-text="outsideClockOutReason.trim().length + '/500'"></span>
                            </div>
                            <textarea id="dashboard_clock_out_outside_reason"
                                      x-model="outsideClockOutReason"
                                      rows="3"
                                      minlength="5"
                                      maxlength="500"
                                      required
                                      placeholder="{{ __('attendance.clock_out_outside_reason_placeholder') }}"
                                      class="w-full rounded-xl border border-line bg-surface-muted px-3 py-2 text-xs text-ink placeholder:text-ink-muted/70 focus:outline-none focus:ring-2 focus:ring-accent"></textarea>
                            <p class="text-2xs text-ink-muted">{{ __('attendance.clock_out_outside_reason_min_hint') }}</p>
                        </div>

                        <div class="pt-2 flex items-center justify-end gap-2">
                            <button type="button"
                                    @click="stopCamera(); $dispatch('close-modal', 'clock-out-outside-modal')"
                                    :disabled="submittingOutsideClockOut"
                                    class="rounded-xl border border-line bg-surface px-4 py-2 text-xs font-semibold text-ink hover:bg-surface-muted transition cursor-pointer">
                                {{ __('common.cancel') }}
                            </button>

                            <button type="submit"
                                    :disabled="submittingOutsideClockOut || !outsideClockOutFile || outsideClockOutReason.trim().length < 5 || !isOnline || !isGpsVerified"
                                    class="inline-flex items-center gap-2 rounded-xl bg-amber-600 hover:bg-amber-700 px-4 py-2 text-xs font-bold text-white shadow-sm disabled:opacity-50 disabled:cursor-not-allowed transition cursor-pointer">
                                <span x-text="submittingOutsideClockOut ? '{{ __('attendance.compressing_uploading') }}' : '{{ __('attendance.btn_submit_clock_out_outside') }}'"></span>
                            </button>
                        </div>
                    </form>
                </x-ui.modal>

                <!-- Modal Formulir Presensi Dinas Luar (Kamera Langsung Terkunci) -->
                <x-ui.modal name="dashboard-outside-attendance-modal" :title="__('attendance.modal_outside_title')" maxWidth="lg">
                    <form @submit.prevent="submitOutsideAttendance()" class="space-y-4">
                        <div x-show="gpsErrorMessage !== ''"
                             x-cloak
                             role="alert"
                             :class="gpsErrorType === 'INSECURE_CONTEXT' || gpsState === 'denied' || gpsState === 'unsupported'
                                 ? 'border-red-500/40 bg-red-500/10 text-red-700 dark:text-red-300'
                                 : 'border-amber-500/40 bg-amber-500/10 text-amber-800 dark:text-amber-300'"
                             class="rounded-xl border px-3.5 py-2.5 text-xs flex flex-wrap items-center justify-between gap-2">
                            <span class="font-medium flex-1 min-w-0" x-text="gpsErrorMessage"></span>
                            <button type="button"
                                    @click="retryGps()"
                                    class="inline-flex items-center gap-1 rounded-lg bg-surface px-2.5 py-1 text-2xs font-bold text-ink border border-line hover:bg-surface-muted transition cursor-pointer shrink-0">
                                {{ __('attendance.btn_retry_gps') }}
                            </button>
                        </div>

                        <div x-show="feedbackMessage && !feedbackSuccess"
                             x-cloak
                             role="alert"
                             class="rounded-xl border border-red-500/30 bg-red-500/10 px-3.5 py-2.5 text-xs font-medium text-red-700 dark:text-red-300 flex items-center justify-between gap-2">
                            <span x-text="feedbackMessage"></span>
                            <button type="button" @click="feedbackMessage = ''" class="text-red-600/80 hover:text-red-700 dark:text-red-300 cursor-pointer shrink-0">
                                <svg class="w-4 h-4" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                                    <path d="M6 18L18 6M6 6l12 12" />
                                </svg>
                            </button>
                        </div>

                        <div class="space-y-2">
                            <div class="flex items-center justify-between gap-2">
                                <label class="block text-xs font-semibold text-ink">
                                    {{ __('attendance.take_selfie') }} <span class="text-red-500">*</span>
                                </label>
                                <span x-show="cameraActive && cameraContext === 'outside' && !selfiePreviewUrl"
                                      x-cloak
                                      class="inline-flex items-center rounded-md border border-line bg-surface-muted px-2 py-0.5 text-2xs font-semibold text-ink-muted">{{ __('attendance.camera_front_label') }}</span>
                            </div>

                            <input type="file"
                                   name="photo"
                                   accept="image/*"
                                   capture="user"
                                   @change="handlePhotoCapture($event)"
                                   class="sr-only"
                                   id="camera-capture-input">

                            <div class="rounded-xl border border-dashed border-line bg-surface-muted/40 p-4 text-center space-y-3">
                                <div x-show="Boolean(selfiePreviewUrl)" x-cloak class="space-y-3">
                                    <img x-show="Boolean(selfiePreviewUrl)"
                                         :src="selfiePreviewUrl"
                                         alt="{{ __('attendance.selfie_preview_alt') }}"
                                         class="mx-auto max-h-52 rounded-xl object-cover border border-line shadow-sm" />
                                    <div class="flex flex-wrap items-center justify-center gap-2">
                                        <button type="button"
                                                @click="retakeSelfie('outside')"
                                                class="inline-flex items-center gap-1.5 rounded-lg border border-line bg-surface px-3 py-1.5 text-xs font-semibold text-ink hover:bg-surface-muted cursor-pointer transition">
                                            <span>{{ __('attendance.retake_selfie') }}</span>
                                        </button>
                                        <label for="camera-capture-input"
                                               class="inline-flex items-center gap-1.5 rounded-lg border border-line bg-surface-muted px-3 py-1.5 text-2xs font-medium text-ink-muted hover:text-ink cursor-pointer transition">
                                            <span>{{ __('attendance.camera_fallback_file') }}</span>
                                        </label>
                                    </div>
                                </div>

                                <div x-show="!selfiePreviewUrl && cameraActive && cameraContext === 'outside'" x-cloak class="space-y-3">
                                    <div class="relative mx-auto max-w-xs overflow-hidden rounded-xl border border-line bg-black aspect-[3/4]">
                                        <video id="outside-video"
                                               x-ref="outsideVideo"
                                               x-show="!selfiePreviewUrl"
                                               autoplay
                                               playsinline
                                               muted
                                               class="w-full h-full object-cover -scale-x-100"></video>
                                    </div>
                                    <div class="flex flex-wrap items-center justify-center gap-2">
                                        <button type="button"
                                                @click="captureCameraPhoto('outside')"
                                                class="inline-flex items-center gap-2 rounded-xl bg-accent px-4 py-2 text-xs font-bold text-white shadow-sm hover:opacity-95 cursor-pointer transition">
                                            <span>{{ __('attendance.btn_capture_photo') }}</span>
                                        </button>
                                        <label for="camera-capture-input"
                                               class="inline-flex items-center gap-1.5 rounded-xl border border-line bg-surface-muted px-3 py-2 text-2xs font-medium text-ink-muted hover:text-ink cursor-pointer transition">
                                            <span>{{ __('attendance.camera_fallback_file') }}</span>
                                        </label>
                                    </div>
                                </div>

                                <template x-if="!selfiePreviewUrl && (!cameraActive || cameraContext !== 'outside')">
                                    <div class="py-4 space-y-2.5">
                                        <p x-show="cameraError" x-cloak x-text="cameraError" class="text-2xs font-medium text-amber-700 dark:text-amber-300"></p>
                                        <div class="flex flex-wrap items-center justify-center gap-2">
                                            <button type="button"
                                                    x-show="cameraSupported"
                                                    @click="startCamera('outside')"
                                                    class="inline-flex items-center gap-2 rounded-xl bg-accent px-4 py-2.5 text-xs font-bold text-white shadow-sm hover:opacity-95 cursor-pointer transition">
                                                <span>{{ __('attendance.take_selfie') }}</span>
                                            </button>
                                            <label for="camera-capture-input"
                                                   :class="cameraSupported ? 'border border-line bg-surface text-ink hover:bg-surface-muted' : 'bg-accent text-white hover:opacity-95 shadow-sm'"
                                                   class="inline-flex items-center gap-2 rounded-xl px-4 py-2.5 text-xs font-bold cursor-pointer transition">
                                                <span x-text="cameraSupported ? @js(__('attendance.camera_fallback_file')) : @js(__('attendance.take_selfie'))"></span>
                                            </label>
                                        </div>
                                        <p class="text-2xs text-ink-muted">
                                            {{ __('attendance.camera_direct_hint') }}
                                        </p>
                                    </div>
                                </template>
                            </div>
                        </div>

                        <div class="space-y-1.5">
                            <label for="dashboard_outside_category" class="block text-xs font-semibold text-ink">
                                {{ __('attendance.outside_category') }} <span class="text-red-500">*</span>
                            </label>
                            <select id="dashboard_outside_category"
                                    x-model="outsideCategory"
                                    required
                                    class="w-full rounded-xl border border-line bg-surface-muted px-3 py-2 text-xs text-ink focus:outline-none focus:ring-2 focus:ring-accent">
                                <option value="client_visit">{{ __('attendance.cat_client_visit') }}</option>
                                <option value="airport_pickup">{{ __('attendance.cat_airport_pickup') }}</option>
                                <option value="procurement">{{ __('attendance.cat_procurement') }}</option>
                                <option value="event">{{ __('attendance.cat_event') }}</option>
                                <option value="other">{{ __('attendance.cat_other') }}</option>
                            </select>
                        </div>

                        <div class="space-y-1.5">
                            <label for="dashboard_outside_location_name" class="block text-xs font-semibold text-ink">
                                {{ __('attendance.outside_location_name') }} <span class="text-red-500">*</span>
                            </label>
                            <input type="text"
                                   id="dashboard_outside_location_name"
                                   x-model="outsideLocationName"
                                   maxlength="150"
                                   required
                                   placeholder="{{ __('attendance.outside_location_placeholder') }}"
                                   class="w-full rounded-xl border border-line bg-surface-muted px-3 py-2 text-xs text-ink placeholder:text-ink-muted/70 focus:outline-none focus:ring-2 focus:ring-accent" />
                        </div>

                        <div class="space-y-1.5">
                            <label for="dashboard_outside_notes" class="block text-xs font-semibold text-ink">
                                {{ __('attendance.outside_notes_label') }} <span class="text-red-500">*</span>
                            </label>
                            <textarea id="dashboard_outside_notes"
                                      x-model="outsideNotes"
                                      rows="3"
                                      minlength="5"
                                      maxlength="500"
                                      required
                                      placeholder="{{ __('attendance.outside_notes_placeholder') }}"
                                      class="w-full rounded-xl border border-line bg-surface-muted px-3 py-2 text-xs text-ink placeholder:text-ink-muted/70 focus:outline-none focus:ring-2 focus:ring-accent"></textarea>
                        </div>

                        <div class="pt-2 flex items-center justify-end gap-2">
                            <button type="button"
                                    @click="stopCamera(); $dispatch('close-modal', 'dashboard-outside-attendance-modal')"
                                    :disabled="submittingOutside"
                                    class="rounded-xl border border-line bg-surface px-4 py-2 text-xs font-semibold text-ink hover:bg-surface-muted transition cursor-pointer">
                                {{ __('common.cancel') }}
                            </button>

                            <button type="submit"
                                    :disabled="submittingOutside || !isOnline || !isGpsVerified"
                                    class="inline-flex items-center gap-2 rounded-xl bg-accent px-4 py-2 text-xs font-bold text-white shadow-sm hover:opacity-95 disabled:opacity-50 disabled:cursor-not-allowed transition cursor-pointer">
                                <span x-text="submittingOutside ? '{{ __('attendance.compressing_uploading') }}' : '{{ __('attendance.btn_outside_attendance') }}'"></span>
                            </button>
                        </div>
                    </form>
                </x-ui.modal>
            </section>

            <script>
                document.addEventListener('alpine:init', () => {
                    Alpine.data('dashboardAttendanceWidget', (config) => ({
                        companyLat: config.companyLat,
                        companyLon: config.companyLon,
                        radiusLimit: config.radiusLimit,
                        maxAccuracyBuffer: Number(config.maxAccuracyBuffer ?? 30),
                        maxReliableGpsAccuracy: Number(config.maxReliableGpsAccuracy ?? 100),
                        clockInUrl: config.clockInUrl,
                        outsideClockInUrl: config.outsideClockInUrl,
                        clockOutUrl: config.clockOutUrl,
                        outsideClockOutUrl: config.outsideClockOutUrl,
                        csrfToken: config.csrfToken,
                        hasActiveClockIn: config.hasActiveClockIn,
                        hasCompletedToday: config.hasCompletedToday,
                        isClockInBlockedByUnscheduledPolicy: Boolean(config.isClockInBlockedByUnscheduledPolicy),
                        i18n: config.i18n,
                        shiftEndIso: config.shiftEndIso,
                        earlyRemainingText: '',

                        currentTimeDisplay: '--:--',
                        gpsState: 'checking',
                        gpsPermissionState: 'prompt',
                        gpsPermissionStatusObj: null,
                        gpsStatusText: config.i18n.gpsChecking,
                        gpsErrorType: '',
                        gpsErrorMessage: '',
                        userLat: null,
                        userLon: null,
                        gpsAccuracyMeters: null,
                        gpsAcquiredAt: null,
                        distanceMeters: null,
                        effectiveDistanceMeters: null,
                        isInsideGeofence: false,
                        gpsStaleMs: 60000,
                        gpsTargetAccuracyMeters: 15,
                        gpsRefineWindowMs: 2500,
                        gpsTimeoutMs: 10000,
                        gpsWatchId: null,
                        gpsRefineTimerId: null,
                        gpsHardTimeoutId: null,
                        gpsRequestSeq: 0,

                        get isGpsStale() {
                            return !this.gpsAcquiredAt || (Date.now() - this.gpsAcquiredAt) > this.gpsStaleMs;
                        },

                        get isGpsWeakAccuracy() {
                            return this.gpsAccuracyMeters !== null && this.gpsAccuracyMeters > this.gpsTargetAccuracyMeters;
                        },

                        get isGpsChecking() {
                            return this.gpsState === 'checking';
                        },

                        get isGpsVerified() {
                            return this.gpsState === 'verified'
                                && this.userLat !== null
                                && this.userLon !== null
                                && this.distanceMeters !== null;
                        },

                        get isGpsFailed() {
                            return ['denied', 'error', 'unsupported'].includes(this.gpsState);
                        },

                        get isClockInLocked() {
                            return !this.isGpsVerified || this.submitting || !this.isOnline || this.isClockInBlockedByUnscheduledPolicy;
                        },

                        get isClockOutLocked() {
                            return !this.isGpsVerified || !this.isInsideGeofence || this.submitting || this.submittingOutsideClockOut || !this.isOnline;
                        },

                        get isOutsideClockOutLocked() {
                            return !this.isGpsVerified || this.isInsideGeofence || this.submitting || this.submittingOutsideClockOut || !this.isOnline;
                        },

                        get showGpsCalibrationGuide() {
                            if (this.hasCompletedToday || this.gpsCalibrationDismissed || this.isGpsChecking) {
                                return false;
                            }
                            if (this.gpsState === 'denied' || this.gpsState === 'unsupported') {
                                return false;
                            }
                            if (this.gpsState === 'error') {
                                return true;
                            }
                            return this.isGpsVerified && (this.isGpsWeakAccuracy || !this.isInsideGeofence);
                        },

                        submitting: false,
                        isOnline: typeof navigator !== 'undefined' ? navigator.onLine : true,
                        feedbackMessage: '',
                        feedbackSuccess: false,
                        gpsCalibrationDismissed: false,
                        pendingClockOutMode: 'regular',

                        selfieFile: null,
                        selfiePreviewUrl: null,
                        selfieInFile: null,
                        selfieInPreviewUrl: null,
                        selfieOutFile: null,
                        selfieOutPreviewUrl: null,
                        outsideClockOutFile: null,
                        outsideClockOutPreviewUrl: null,
                        outsideClockOutReason: '',
                        submittingOutsideClockOut: false,
                        outsideCategory: 'client_visit',
                        outsideLocationName: '',
                        outsideNotes: '',
                        clockOutNotes: '',
                        submittingOutside: false,

                        cameraActive: false,
                        cameraContext: null,
                        cameraStream: null,
                        cameraError: '',
                        cameraSupported: typeof navigator !== 'undefined' && Boolean(navigator.mediaDevices && navigator.mediaDevices.getUserMedia),

                        init() {
                            this.isOnline = typeof navigator !== 'undefined' ? navigator.onLine : true;
                            window.addEventListener('online', () => { this.isOnline = true; });
                            window.addEventListener('offline', () => { this.isOnline = false; });
                            window.addEventListener('close-modal', () => this.stopCamera());
                            window.addEventListener('pagehide', () => this.stopGpsWatch());
                            window.addEventListener('beforeunload', () => this.stopGpsWatch());
                            document.addEventListener('visibilitychange', () => {
                                if (
                                    document.visibilityState === 'visible'
                                    && this.isGpsStale
                                    && !this.submitting
                                    && !this.submittingOutside
                                    && !this.isGpsChecking
                                    && this.gpsState !== 'denied'
                                    && this.gpsPermissionState !== 'denied'
                                    && this.gpsState !== 'unsupported'
                                ) {
                                    this.detectLocation();
                                }
                            });
                            this.updateClock();
                            setInterval(() => this.updateClock(), 10000);
                            this.initGeolocationPermissionMonitor();
                            this.detectLocation();
                        },

                        initGeolocationPermissionMonitor() {
                            if (typeof navigator === 'undefined' || !navigator.permissions || typeof navigator.permissions.query !== 'function') {
                                this.gpsPermissionState = 'unsupported';
                                return Promise.resolve('unsupported');
                            }

                            return navigator.permissions.query({ name: 'geolocation' })
                                .then((permissionStatus) => {
                                    this.gpsPermissionStatusObj = permissionStatus;
                                    this.gpsPermissionState = permissionStatus.state || 'prompt';

                                    permissionStatus.onchange = () => {
                                        this.gpsPermissionState = permissionStatus.state || 'prompt';
                                        if (permissionStatus.state === 'granted') {
                                            this.retryGps();
                                        } else if (permissionStatus.state === 'denied') {
                                            this.gpsState = 'denied';
                                            this.userLat = null;
                                            this.userLon = null;
                                            this.distanceMeters = null;
                                            this.isInsideGeofence = false;
                                            this.gpsErrorType = 'PERMISSION_DENIED';
                                            this.gpsErrorMessage = this.i18n.errGpsPermissionDenied;
                                        }
                                    };

                                    return this.gpsPermissionState;
                                })
                                .catch(() => {
                                    this.gpsPermissionState = 'unsupported';
                                    return 'unsupported';
                                });
                        },

                        getVideoElement(context) {
                            if (context === 'clock-in') return document.getElementById('clock-in-video') || this.$refs?.clockInVideo || null;
                            if (context === 'clock-out') return document.getElementById('clock-out-video') || this.$refs?.clockOutVideo || null;
                            if (context === 'clock-out-outside') return document.getElementById('clock-out-outside-video') || this.$refs?.clockOutOutsideVideo || null;
                            if (context === 'outside') return document.getElementById('outside-video') || this.$refs?.outsideVideo || null;
                            return null;
                        },

                        stopCamera(resetContext = true) {
                            if (this.cameraStream) {
                                this.cameraStream.getTracks().forEach((track) => {
                                    try { track.stop(); } catch (e) {}
                                });
                                this.cameraStream = null;
                            }
                            ['clock-in-video', 'clock-out-video', 'clock-out-outside-video', 'outside-video'].forEach((id) => {
                                const el = document.getElementById(id);
                                if (el && 'srcObject' in el) {
                                    el.srcObject = null;
                                }
                            });
                            this.cameraActive = false;
                            if (resetContext) {
                                this.cameraContext = null;
                            }
                        },

                        startCamera(context) {
                            this.stopCamera(false);
                            this.cameraContext = context;
                            this.cameraError = '';

                            if (typeof navigator === 'undefined' || !navigator.mediaDevices || !navigator.mediaDevices.getUserMedia) {
                                this.cameraSupported = false;
                                this.cameraActive = false;
                                return;
                            }

                            return navigator.mediaDevices.getUserMedia({ video: { facingMode: "user" }, audio: false })
                                .catch((err) => {
                                    console.warn('Kamera depan gagal, mencoba kamera default...', err);
                                    return navigator.mediaDevices.getUserMedia({ video: true, audio: false });
                                })
                                .then((stream) => {
                                    if (!stream) return;
                                    if (this.cameraContext !== context) {
                                        stream.getTracks().forEach((track) => {
                                            try { track.stop(); } catch (e) {}
                                        });
                                        return;
                                    }
                                    this.cameraStream = stream;
                                    this.cameraActive = true;

                                    this.$nextTick(() => {
                                        const videoEl = this.getVideoElement(context);
                                        if (videoEl) {
                                            videoEl.srcObject = stream;
                                            videoEl.onloadedmetadata = () => {
                                                if (typeof videoEl.play === 'function') {
                                                    videoEl.play().catch(() => {});
                                                }
                                            };
                                            if (typeof videoEl.play === 'function') {
                                                videoEl.play().catch(() => {});
                                            }
                                        }
                                    });
                                })
                                .catch((err) => {
                                    console.error('Kamera gagal total, fallback ke file picker.', err);
                                    this.cameraError = this.i18n.errCameraUnavailable;
                                    this.cameraActive = false;
                                });
                        },

                        captureCameraPhoto(context) {
                            const videoEl = this.getVideoElement(context);
                            if (!videoEl || !videoEl.videoWidth || !videoEl.videoHeight) {
                                return;
                            }

                            const canvas = document.createElement('canvas');
                            canvas.width = videoEl.videoWidth;
                            canvas.height = videoEl.videoHeight;
                            const ctx = canvas.getContext('2d');
                            if (!ctx) return;

                            ctx.translate(canvas.width, 0);
                            ctx.scale(-1, 1);
                            ctx.drawImage(videoEl, 0, 0, canvas.width, canvas.height);

                            canvas.toBlob((blob) => {
                                if (!blob) return;
                                const capturedFile = new File([blob], `selfie-${Date.now()}.jpg`, {
                                    type: 'image/jpeg',
                                    lastModified: Date.now(),
                                });

                                if (context === 'clock-in') {
                                    if (this.selfieInPreviewUrl) URL.revokeObjectURL(this.selfieInPreviewUrl);
                                    this.selfieInFile = capturedFile;
                                    this.selfieInPreviewUrl = URL.createObjectURL(capturedFile);
                                } else if (context === 'clock-out') {
                                    if (this.selfieOutPreviewUrl) URL.revokeObjectURL(this.selfieOutPreviewUrl);
                                    this.selfieOutFile = capturedFile;
                                    this.selfieOutPreviewUrl = URL.createObjectURL(capturedFile);
                                } else if (context === 'clock-out-outside') {
                                    if (this.outsideClockOutPreviewUrl) URL.revokeObjectURL(this.outsideClockOutPreviewUrl);
                                    this.outsideClockOutFile = capturedFile;
                                    this.outsideClockOutPreviewUrl = URL.createObjectURL(capturedFile);
                                } else if (context === 'outside') {
                                    if (this.selfiePreviewUrl) URL.revokeObjectURL(this.selfiePreviewUrl);
                                    this.selfieFile = capturedFile;
                                    this.selfiePreviewUrl = URL.createObjectURL(capturedFile);
                                }

                                this.stopCamera();
                            }, 'image/jpeg', 0.9);
                        },

                        retakeSelfie(context) {
                            if (context === 'clock-in') {
                                if (this.selfieInPreviewUrl) URL.revokeObjectURL(this.selfieInPreviewUrl);
                                this.selfieInFile = null;
                                this.selfieInPreviewUrl = null;
                            } else if (context === 'clock-out') {
                                if (this.selfieOutPreviewUrl) URL.revokeObjectURL(this.selfieOutPreviewUrl);
                                this.selfieOutFile = null;
                                this.selfieOutPreviewUrl = null;
                            } else if (context === 'clock-out-outside') {
                                if (this.outsideClockOutPreviewUrl) URL.revokeObjectURL(this.outsideClockOutPreviewUrl);
                                this.outsideClockOutFile = null;
                                this.outsideClockOutPreviewUrl = null;
                            } else if (context === 'outside') {
                                if (this.selfiePreviewUrl) URL.revokeObjectURL(this.selfiePreviewUrl);
                                this.selfieFile = null;
                                this.selfiePreviewUrl = null;
                            }

                            if (this.cameraSupported) {
                                this.startCamera(context);
                            }
                        },

                        updateClock() {
                            const now = new Date();
                            const formatter = new Intl.DateTimeFormat('en-GB', {
                                timeZone: 'Asia/Jakarta',
                                hour: '2-digit',
                                minute: '2-digit',
                                hour12: false,
                            });
                            this.currentTimeDisplay = formatter.format(now);
                        },

                        calculateHaversine(lat1, lon1, lat2, lon2) {
                            if (![lat1, lon1, lat2, lon2].every((v) => typeof v === 'number' && Number.isFinite(v))) {
                                return null;
                            }
                            const R = 6371000;
                            const toRad = (deg) => (deg * Math.PI) / 180;
                            const dLat = toRad(lat2 - lat1);
                            const dLon = toRad(lon2 - lon1);
                            const a =
                                Math.sin(dLat / 2) * Math.sin(dLat / 2) +
                                Math.cos(toRad(lat1)) * Math.cos(toRad(lat2)) *
                                Math.sin(dLon / 2) * Math.sin(dLon / 2);
                            const c = 2 * Math.atan2(Math.sqrt(a), Math.sqrt(1 - a));
                            return Math.round(R * c);
                        },

                        stopGpsWatch() {
                            if (this.gpsRefineTimerId !== null) {
                                clearTimeout(this.gpsRefineTimerId);
                                this.gpsRefineTimerId = null;
                            }
                            if (this.gpsHardTimeoutId !== null) {
                                clearTimeout(this.gpsHardTimeoutId);
                                this.gpsHardTimeoutId = null;
                            }
                            if (
                                this.gpsWatchId !== null
                                && typeof navigator !== 'undefined'
                                && navigator.geolocation
                                && typeof navigator.geolocation.clearWatch === 'function'
                            ) {
                                try {
                                    navigator.geolocation.clearWatch(this.gpsWatchId);
                                } catch (e) {}
                            }
                            this.gpsWatchId = null;
                        },

                        calculateAccuracyBuffer(accuracyMeters) {
                            const acc = Number(accuracyMeters);
                            if (!Number.isFinite(acc) || acc <= 0 || acc > this.maxReliableGpsAccuracy) {
                                return 0;
                            }
                            return Math.min(Math.round(acc), this.maxAccuracyBuffer);
                        },

                        applyLocationSample(lat, lon, accuracyMeters = null) {
                            this.gpsState = 'verified';
                            this.gpsErrorType = '';
                            this.gpsErrorMessage = '';
                            this.userLat = Number(lat);
                            this.userLon = Number(lon);
                            const normalizedAcc = (accuracyMeters !== null && Number.isFinite(Number(accuracyMeters)) && Number(accuracyMeters) >= 0)
                                ? Math.round(Number(accuracyMeters))
                                : null;
                            this.gpsAccuracyMeters = normalizedAcc;
                            this.gpsAcquiredAt = Date.now();
                            this.distanceMeters = this.calculateHaversine(
                                this.companyLat,
                                this.companyLon,
                                this.userLat,
                                this.userLon
                            );
                            const buffer = this.calculateAccuracyBuffer(normalizedAcc);
                            this.effectiveDistanceMeters = Math.max(0, this.distanceMeters - buffer);
                            this.isInsideGeofence = this.effectiveDistanceMeters <= this.radiusLimit;
                        },

                        getPreciseLocation() {
                            this.stopGpsWatch();

                            return new Promise((resolve, reject) => {
                                if (!window.isSecureContext) {
                                    return reject({
                                        code: 'INSECURE_CONTEXT',
                                        message: this.i18n.errInsecureContext
                                    });
                                }

                                if (typeof navigator === 'undefined' || !navigator.geolocation) {
                                    return reject({
                                        code: 'NOT_SUPPORTED',
                                        message: this.i18n.gpsUnsupported
                                    });
                                }

                                const geoOptions = { enableHighAccuracy: true, timeout: 10000, maximumAge: 0 };

                                if (typeof navigator.geolocation.watchPosition !== 'function') {
                                    navigator.geolocation.getCurrentPosition(
                                        (pos) => resolve(pos),
                                        (err) => reject(err),
                                        geoOptions
                                    );
                                    return;
                                }

                                let settled = false;
                                let bestPosition = null;
                                let bestAccuracy = Infinity;

                                const finish = (pos, err = null) => {
                                    if (settled) return;
                                    settled = true;
                                    this.stopGpsWatch();
                                    if (pos) {
                                        resolve(pos);
                                    } else {
                                        reject(err || { code: 3, message: this.i18n.errGpsTimeout });
                                    }
                                };

                                this.gpsHardTimeoutId = setTimeout(() => {
                                    if (bestPosition) {
                                        finish(bestPosition);
                                    } else {
                                        finish(null, { code: 3, message: this.i18n.errGpsTimeout });
                                    }
                                }, this.gpsTimeoutMs);

                                this.gpsWatchId = navigator.geolocation.watchPosition(
                                    (pos) => {
                                        const rawAcc = pos && pos.coords && typeof pos.coords.accuracy === 'number' && Number.isFinite(pos.coords.accuracy)
                                            ? pos.coords.accuracy
                                            : Infinity;

                                        if (!bestPosition || rawAcc < bestAccuracy) {
                                            bestPosition = pos;
                                            bestAccuracy = rawAcc;
                                        }

                                        if (bestAccuracy <= this.gpsTargetAccuracyMeters) {
                                            finish(bestPosition);
                                            return;
                                        }

                                        if (this.gpsRefineTimerId === null) {
                                            this.gpsRefineTimerId = setTimeout(() => {
                                                finish(bestPosition);
                                            }, this.gpsRefineWindowMs);
                                        }
                                    },
                                    (err) => {
                                        if (err && err.code === 1) {
                                            finish(null, err);
                                            return;
                                        }
                                        if (bestPosition) {
                                            finish(bestPosition);
                                        } else {
                                            finish(null, err);
                                        }
                                    },
                                    geoOptions
                                );
                            });
                        },

                        mapGeolocationError(err) {
                            if (!err) {
                                this.gpsState = 'error';
                                this.gpsErrorType = 'POSITION_UNAVAILABLE';
                                this.gpsErrorMessage = this.i18n.errGpsUnavailable;
                                return;
                            }

                            if (err.code === 'INSECURE_CONTEXT') {
                                this.gpsState = 'unsupported';
                                this.gpsErrorType = 'INSECURE_CONTEXT';
                                this.gpsErrorMessage = this.i18n.errInsecureContext;
                            } else if (err.code === 'NOT_SUPPORTED') {
                                this.gpsState = 'unsupported';
                                this.gpsErrorType = 'NOT_SUPPORTED';
                                this.gpsErrorMessage = this.i18n.gpsUnsupported;
                            } else if (err.code === 1) {
                                this.gpsState = 'denied';
                                this.gpsErrorType = 'PERMISSION_DENIED';
                                this.gpsErrorMessage = this.i18n.errGpsPermissionDenied;
                            } else if (err.code === 3) {
                                this.gpsState = 'error';
                                this.gpsErrorType = 'TIMEOUT';
                                this.gpsErrorMessage = this.i18n.errGpsTimeout;
                            } else {
                                this.gpsState = 'error';
                                this.gpsErrorType = 'POSITION_UNAVAILABLE';
                                this.gpsErrorMessage = this.i18n.errGpsUnavailable;
                            }
                        },

                        simulateCoordinates(lat, lon, accuracyMeters = null) {
                            this.stopGpsWatch();
                            this.applyLocationSample(lat, lon, accuracyMeters);
                        },

                        retryGps() {
                            this.feedbackMessage = '';
                            return this.detectLocation();
                        },

                        async ensureFreshGps() {
                            if (this.isGpsVerified && !this.isGpsStale) {
                                return true;
                            }
                            try {
                                const ok = await this.detectLocation();
                                if (!ok) {
                                    this.feedbackSuccess = false;
                                    this.feedbackMessage = this.gpsErrorMessage || this.i18n.gpsRequired;
                                }
                                return ok;
                            } catch (e) {
                                this.feedbackSuccess = false;
                                this.feedbackMessage = this.gpsErrorMessage || this.i18n.gpsRequired;
                                return false;
                            } finally {
                                this.submitting = false;
                                this.submittingOutside = false;
                                this.submittingOutsideClockOut = false;
                            }
                        },

                        detectLocation(callback = null) {
                            const seq = ++this.gpsRequestSeq;
                            this.gpsState = 'checking';
                            this.gpsStatusText = this.i18n.gpsChecking;
                            this.userLat = null;
                            this.userLon = null;
                            this.gpsAccuracyMeters = null;
                            this.gpsAcquiredAt = null;
                            this.distanceMeters = null;
                            this.effectiveDistanceMeters = null;
                            this.isInsideGeofence = false;
                            this.gpsErrorType = '';
                            this.gpsErrorMessage = '';

                            if (typeof navigator !== 'undefined' && navigator.permissions && typeof navigator.permissions.query === 'function') {
                                navigator.permissions.query({ name: 'geolocation' })
                                    .then((permissionStatus) => {
                                        this.gpsPermissionState = permissionStatus.state || 'prompt';
                                    })
                                    .catch(() => {});
                            }

                            return this.getPreciseLocation()
                                .then((position) => {
                                    if (seq !== this.gpsRequestSeq) {
                                        return false;
                                    }
                                    this.gpsPermissionState = 'granted';
                                    const rawAccuracy = (position && position.coords && typeof position.coords.accuracy === 'number')
                                        ? position.coords.accuracy
                                        : null;
                                    this.applyLocationSample(position.coords.latitude, position.coords.longitude, rawAccuracy);
                                    if (callback) callback(true);
                                    return true;
                                })
                                .catch((err) => {
                                    if (seq !== this.gpsRequestSeq) {
                                        return false;
                                    }
                                    this.userLat = null;
                                    this.userLon = null;
                                    this.gpsAccuracyMeters = null;
                                    this.gpsAcquiredAt = null;
                                    this.distanceMeters = null;
                                    this.effectiveDistanceMeters = null;
                                    this.isInsideGeofence = false;
                                    this.mapGeolocationError(err);
                                    this.gpsStatusText = this.i18n.btnRetryGps || this.i18n.errGpsGeneric;
                                    if (callback) callback(false);
                                    return false;
                                });
                        },

                        async openOutsideModal() {
                            if (this.isClockInBlockedByUnscheduledPolicy) {
                                this.feedbackSuccess = false;
                                this.feedbackMessage = this.i18n.unscheduledDisabled;
                                return;
                            }
                            if (!this.isOnline || !navigator.onLine) {
                                this.feedbackSuccess = false;
                                this.feedbackMessage = this.i18n.offlineAttendanceWarning;
                                return;
                            }
                            if (!this.isGpsVerified) {
                                this.feedbackSuccess = false;
                                this.feedbackMessage = this.gpsErrorMessage || this.i18n.gpsRequired;
                                return;
                            }
                            if (this.isGpsStale) {
                                const fresh = await this.ensureFreshGps();
                                if (!fresh) return;
                            }
                            this.feedbackMessage = '';
                            window.dispatchEvent(new CustomEvent('open-modal', { detail: 'dashboard-outside-attendance-modal' }));
                            if (this.cameraSupported && !this.selfiePreviewUrl) {
                                this.$nextTick(() => this.startCamera('outside'));
                            }
                        },

                        handlePhotoCapture(event) {
                            const file = event.target.files[0];
                            if (!file) return;
                            this.selfieFile = file;
                            if (this.selfiePreviewUrl) {
                                URL.revokeObjectURL(this.selfiePreviewUrl);
                            }
                            this.selfiePreviewUrl = URL.createObjectURL(file);
                            this.stopCamera();
                        },

                        async compressImageClientSide(file, maxDimension = 1280, quality = 0.8) {
                            if (!file || !file.type || !file.type.startsWith('image/')) {
                                return file;
                            }
                            if (file.size <= 300 * 1024) {
                                return file;
                            }

                            return new Promise((resolve) => {
                                const reader = new FileReader();
                                reader.onload = (e) => {
                                    const img = new Image();
                                    img.onload = () => {
                                        let { width, height } = img;
                                        if (width > maxDimension || height > maxDimension) {
                                            if (width > height) {
                                                height = Math.round((height * maxDimension) / width);
                                                width = maxDimension;
                                            } else {
                                                width = Math.round((width * maxDimension) / height);
                                                height = maxDimension;
                                            }
                                        }

                                        const canvas = document.createElement('canvas');
                                        canvas.width = width;
                                        canvas.height = height;
                                        const ctx = canvas.getContext('2d');
                                        if (!ctx) {
                                            return resolve(file);
                                        }
                                        ctx.drawImage(img, 0, 0, width, height);

                                        canvas.toBlob(
                                            (blob) => {
                                                if (!blob || blob.size >= file.size) {
                                                    return resolve(file);
                                                }
                                                const compressedFile = new File([blob], file.name.replace(/\.[^/.]+$/, '') + '.jpg', {
                                                    type: 'image/jpeg',
                                                    lastModified: Date.now(),
                                                });
                                                resolve(compressedFile);
                                            },
                                            'image/jpeg',
                                            quality
                                        );
                                    };
                                    img.onerror = () => resolve(file);
                                    img.src = e.target.result;
                                };
                                reader.onerror = () => resolve(file);
                                reader.readAsDataURL(file);
                            });
                        },

                        async parseServerResponse(response) {
                            const contentType = response.headers.get('content-type') || '';
                            if (contentType.includes('application/json')) {
                                try {
                                    return await response.json();
                                } catch (e) {
                                    console.error('JSON parse error despite application/json header:', e);
                                }
                            }

                            let errorDetail = '';
                            if (response.status === 413) {
                                errorDetail = this.i18n.errPayloadTooLarge;
                            } else if (response.status === 419) {
                                errorDetail = this.i18n.errSessionExpired;
                            } else {
                                errorDetail = (this.i18n.errServerResponse || 'Respons server tidak valid (:status).').replace(':status', response.status);
                            }

                            return {
                                success: false,
                                message: errorDetail,
                            };
                        },

                        async fetchWithTimeout(url, options = {}, timeoutMs = 30000) {
                            const controller = new AbortController();
                            const timeoutId = setTimeout(() => controller.abort(), timeoutMs);
                            try {
                                return await fetch(url, {
                                    ...options,
                                    signal: controller.signal,
                                });
                            } finally {
                                clearTimeout(timeoutId);
                            }
                        },

                        async submitOutsideAttendance() {
                            if (!this.isOnline || !navigator.onLine) {
                                this.feedbackSuccess = false;
                                this.feedbackMessage = this.i18n.offlineAttendanceWarning;
                                return;
                            }
                            if (!this.isGpsVerified) {
                                this.feedbackSuccess = false;
                                this.feedbackMessage = this.gpsErrorMessage || this.i18n.gpsRequired;
                                return;
                            }
                            if (!this.selfieFile) {
                                this.feedbackSuccess = false;
                                this.feedbackMessage = this.i18n.selfieRequired;
                                return;
                            }

                            if (this.isGpsStale) {
                                const fresh = await this.ensureFreshGps();
                                if (!fresh) return;
                            }

                            this.submittingOutside = true;
                            this.feedbackMessage = '';

                            let uploadFile = this.selfieFile;
                            try {
                                uploadFile = await this.compressImageClientSide(this.selfieFile);
                            } catch (e) {
                                console.warn('Client-side compression fallback:', e);
                            }

                            const formData = new FormData();
                            formData.append('latitude', this.userLat);
                            formData.append('longitude', this.userLon);
                            if (this.gpsAccuracyMeters !== null) {
                                formData.append('gps_accuracy', this.gpsAccuracyMeters);
                            }
                            formData.append('outside_category', this.outsideCategory);
                            formData.append('outside_location_name', this.outsideLocationName);
                            formData.append('notes', this.outsideNotes);
                            formData.append('photo', uploadFile);

                            try {
                                const response = await this.fetchWithTimeout(this.outsideClockInUrl, {
                                    method: 'POST',
                                    headers: {
                                        'Accept': 'application/json',
                                        'X-Requested-With': 'XMLHttpRequest',
                                        'X-CSRF-TOKEN': this.csrfToken || document.querySelector('meta[name="csrf-token"]')?.getAttribute('content') || '',
                                    },
                                    body: formData,
                                }, 30000);

                                const result = await this.parseServerResponse(response);

                                if (response.ok && result.success) {
                                    this.feedbackSuccess = true;
                                    this.feedbackMessage = result.message;
                                    window.dispatchEvent(new CustomEvent('close-modal', { detail: 'dashboard-outside-attendance-modal' }));
                                    const triggered = Array.isArray(result.triggered_broadcasts) ? result.triggered_broadcasts : [];
                                    if (triggered.length > 0 && window.Alpine?.store('pwa')?.openBroadcastQueue) {
                                        window.Alpine.store('pwa').openBroadcastQueue(triggered, { reloadOnClose: true });
                                    } else {
                                        setTimeout(() => window.location.reload(), 500);
                                    }
                                } else {
                                    this.feedbackSuccess = false;
                                    this.feedbackMessage = result.message || this.i18n.errValidation;
                                    this.submittingOutside = false;
                                }
                            } catch (error) {
                                this.feedbackSuccess = false;
                                this.feedbackMessage = (error && error.name === 'AbortError')
                                    ? this.i18n.errUploadTimeout
                                    : this.i18n.errNetwork;
                                this.submittingOutside = false;
                            }
                        },

                        isEarlyClockOut() {
                            if (!this.shiftEndIso) return false;
                            const end = new Date(this.shiftEndIso).getTime();
                            return Number.isFinite(end) && Date.now() < end;
                        },

                        formatRemaining() {
                            const totalMinutes = Math.max(1, Math.ceil((new Date(this.shiftEndIso).getTime() - Date.now()) / 60000));
                            const h = Math.floor(totalMinutes / 60);
                            const m = totalMinutes % 60;
                            return (h > 0 ? h + 'h ' : '') + m + 'm';
                        },

                        async startClockIn() {
                            if (this.isClockInBlockedByUnscheduledPolicy) {
                                this.feedbackSuccess = false;
                                this.feedbackMessage = this.i18n.unscheduledDisabled;
                                return;
                            }
                            if (!this.isOnline || !navigator.onLine) {
                                this.feedbackSuccess = false;
                                this.feedbackMessage = this.i18n.offlineAttendanceWarning;
                                return;
                            }
                            if (!this.isGpsVerified) {
                                this.feedbackSuccess = false;
                                this.feedbackMessage = this.gpsErrorMessage || this.i18n.gpsRequired;
                                return;
                            }
                            if (this.isGpsStale) {
                                const fresh = await this.ensureFreshGps();
                                if (!fresh) return;
                            }
                            if (!this.isInsideGeofence) {
                                this.openOutsideModal();
                                return;
                            }
                            this.selfieInFile = null;
                            this.feedbackMessage = '';
                            if (this.selfieInPreviewUrl) {
                                URL.revokeObjectURL(this.selfieInPreviewUrl);
                                this.selfieInPreviewUrl = null;
                            }
                            window.dispatchEvent(new CustomEvent('open-modal', { detail: 'clock-in-selfie-modal' }));
                            if (this.cameraSupported) {
                                this.$nextTick(() => this.startCamera('clock-in'));
                            }
                        },

                        openClockOutSelfieModal() {
                            if (!this.isGpsVerified) {
                                this.feedbackSuccess = false;
                                this.feedbackMessage = this.gpsErrorMessage || this.i18n.gpsRequired;
                                return;
                            }
                            this.selfieOutFile = null;
                            this.clockOutNotes = '';
                            this.feedbackMessage = '';
                            if (this.selfieOutPreviewUrl) {
                                URL.revokeObjectURL(this.selfieOutPreviewUrl);
                                this.selfieOutPreviewUrl = null;
                            }
                            window.dispatchEvent(new CustomEvent('open-modal', { detail: 'clock-out-selfie-modal' }));
                            if (this.cameraSupported) {
                                this.$nextTick(() => this.startCamera('clock-out'));
                            }
                        },

                        openOutsideClockOutModal() {
                            if (!this.isGpsVerified) {
                                this.feedbackSuccess = false;
                                this.feedbackMessage = this.gpsErrorMessage || this.i18n.gpsRequired;
                                return;
                            }
                            this.outsideClockOutFile = null;
                            this.feedbackMessage = '';
                            if (this.outsideClockOutPreviewUrl) {
                                URL.revokeObjectURL(this.outsideClockOutPreviewUrl);
                                this.outsideClockOutPreviewUrl = null;
                            }
                            window.dispatchEvent(new CustomEvent('open-modal', { detail: 'clock-out-outside-modal' }));
                            if (this.cameraSupported) {
                                this.$nextTick(() => this.startCamera('clock-out-outside'));
                            }
                        },

                        async startOutsideClockOut() {
                            if (!this.isOnline || !navigator.onLine) {
                                this.feedbackSuccess = false;
                                this.feedbackMessage = this.i18n.offlineAttendanceWarning;
                                return;
                            }
                            if (!this.isGpsVerified) {
                                this.feedbackSuccess = false;
                                this.feedbackMessage = this.gpsErrorMessage || this.i18n.gpsRequired;
                                return;
                            }
                            if (this.isGpsStale) {
                                const fresh = await this.ensureFreshGps();
                                if (!fresh) return;
                            }
                            if (this.isInsideGeofence) {
                                this.pendingClockOutMode = 'regular';
                                this.startClockOut();
                                return;
                            }
                            if (this.isEarlyClockOut()) {
                                this.pendingClockOutMode = 'outside';
                                this.earlyRemainingText = this.i18n.earlyRemaining.replace(':remaining', this.formatRemaining());
                                window.dispatchEvent(new CustomEvent('open-modal', { detail: 'early-clockout-confirm-modal' }));
                                return;
                            }
                            this.openOutsideClockOutModal();
                        },

                        handleOutsideClockOutCapture(event) {
                            const file = event.target.files[0];
                            if (!file) return;
                            this.outsideClockOutFile = file;
                            if (this.outsideClockOutPreviewUrl) {
                                URL.revokeObjectURL(this.outsideClockOutPreviewUrl);
                            }
                            this.outsideClockOutPreviewUrl = URL.createObjectURL(file);
                            this.stopCamera();
                        },

                        async submitOutsideClockOut() {
                            if (!this.isOnline || !navigator.onLine) {
                                this.feedbackSuccess = false;
                                this.feedbackMessage = this.i18n.offlineAttendanceWarning;
                                return;
                            }
                            if (!this.isGpsVerified) {
                                this.feedbackSuccess = false;
                                this.feedbackMessage = this.gpsErrorMessage || this.i18n.gpsRequired;
                                return;
                            }
                            if (!this.outsideClockOutFile) {
                                this.feedbackSuccess = false;
                                this.feedbackMessage = this.i18n.selfieRequired;
                                return;
                            }
                            const trimmedReason = (this.outsideClockOutReason || '').trim();
                            if (trimmedReason.length < 5) {
                                this.feedbackSuccess = false;
                                this.feedbackMessage = this.i18n.clockOutOutsideReasonMinHint || this.i18n.errValidation;
                                return;
                            }

                            if (this.isGpsStale) {
                                const fresh = await this.ensureFreshGps();
                                if (!fresh) return;
                            }

                            this.submittingOutsideClockOut = true;
                            this.feedbackMessage = '';

                            let uploadFile = this.outsideClockOutFile;
                            try {
                                uploadFile = await this.compressImageClientSide(this.outsideClockOutFile);
                            } catch (e) {
                                console.warn('Client-side compression fallback:', e);
                            }

                            const formData = new FormData();
                            formData.append('latitude', this.userLat);
                            formData.append('longitude', this.userLon);
                            if (this.gpsAccuracyMeters !== null) {
                                formData.append('gps_accuracy', this.gpsAccuracyMeters);
                            }
                            formData.append('outside_reason', trimmedReason);
                            formData.append('photo', uploadFile);

                            try {
                                const response = await this.fetchWithTimeout(this.outsideClockOutUrl, {
                                    method: 'POST',
                                    headers: {
                                        'Accept': 'application/json',
                                        'X-Requested-With': 'XMLHttpRequest',
                                        'X-CSRF-TOKEN': this.csrfToken || document.querySelector('meta[name="csrf-token"]')?.getAttribute('content') || '',
                                    },
                                    body: formData,
                                }, 30000);

                                const result = await this.parseServerResponse(response);

                                if (response.ok && result.success) {
                                    this.feedbackSuccess = true;
                                    this.feedbackMessage = result.message;
                                    window.dispatchEvent(new CustomEvent('close-modal', { detail: 'clock-out-outside-modal' }));
                                    const triggered = Array.isArray(result.triggered_broadcasts) ? result.triggered_broadcasts : [];
                                    if (triggered.length > 0 && window.Alpine?.store('pwa')?.openBroadcastQueue) {
                                        window.Alpine.store('pwa').openBroadcastQueue(triggered, { reloadOnClose: true });
                                    } else {
                                        setTimeout(() => window.location.reload(), 500);
                                    }
                                } else {
                                    this.feedbackSuccess = false;
                                    this.feedbackMessage = result.message || this.i18n.errValidation;
                                    this.submittingOutsideClockOut = false;
                                }
                            } catch (error) {
                                this.feedbackSuccess = false;
                                this.feedbackMessage = (error && error.name === 'AbortError')
                                    ? this.i18n.errUploadTimeout
                                    : this.i18n.errNetwork;
                                this.submittingOutsideClockOut = false;
                            }
                        },

                        async startClockOut() {
                            if (!this.isOnline || !navigator.onLine) {
                                this.feedbackSuccess = false;
                                this.feedbackMessage = this.i18n.offlineAttendanceWarning;
                                return;
                            }
                            if (!this.isGpsVerified) {
                                this.feedbackSuccess = false;
                                this.feedbackMessage = this.gpsErrorMessage || this.i18n.gpsRequired;
                                return;
                            }
                            if (this.isGpsStale) {
                                const fresh = await this.ensureFreshGps();
                                if (!fresh) return;
                            }
                            if (!this.isInsideGeofence) {
                                this.startOutsideClockOut();
                                return;
                            }
                            this.pendingClockOutMode = 'regular';
                            if (this.isEarlyClockOut()) {
                                this.earlyRemainingText = this.i18n.earlyRemaining.replace(':remaining', this.formatRemaining());
                                window.dispatchEvent(new CustomEvent('open-modal', { detail: 'early-clockout-confirm-modal' }));
                                return;
                            }
                            this.openClockOutSelfieModal();
                        },

                        handleSelfieInCapture(event) {
                            const file = event.target.files[0];
                            if (!file) return;
                            this.selfieInFile = file;
                            if (this.selfieInPreviewUrl) {
                                URL.revokeObjectURL(this.selfieInPreviewUrl);
                            }
                            this.selfieInPreviewUrl = URL.createObjectURL(file);
                            this.stopCamera();
                        },

                        handleSelfieOutCapture(event) {
                            const file = event.target.files[0];
                            if (!file) return;
                            this.selfieOutFile = file;
                            if (this.selfieOutPreviewUrl) {
                                URL.revokeObjectURL(this.selfieOutPreviewUrl);
                            }
                            this.selfieOutPreviewUrl = URL.createObjectURL(file);
                            this.stopCamera();
                        },

                        async submitSelfieAttendance(action) {
                            if (!this.isOnline || !navigator.onLine) {
                                this.feedbackSuccess = false;
                                this.feedbackMessage = this.i18n.offlineAttendanceWarning;
                                return;
                            }
                            if (!this.isGpsVerified) {
                                this.feedbackSuccess = false;
                                this.feedbackMessage = this.gpsErrorMessage || this.i18n.gpsRequired;
                                return;
                            }
                            const file = action === 'clock-in' ? this.selfieInFile : this.selfieOutFile;
                            if (!file) {
                                this.feedbackSuccess = false;
                                this.feedbackMessage = this.i18n.selfieRequired;
                                return;
                            }

                            if (this.isGpsStale) {
                                const fresh = await this.ensureFreshGps();
                                if (!fresh) return;
                            }

                            if (action === 'clock-in' && !this.isInsideGeofence) {
                                window.dispatchEvent(new CustomEvent('close-modal', { detail: 'clock-in-selfie-modal' }));
                                this.openOutsideModal();
                                return;
                            }

                            if (action === 'clock-out' && !this.isInsideGeofence) {
                                window.dispatchEvent(new CustomEvent('close-modal', { detail: 'clock-out-selfie-modal' }));
                                this.openOutsideClockOutModal();
                                return;
                            }

                            this.submitting = true;
                            this.feedbackMessage = '';

                            let uploadFile = file;
                            try {
                                uploadFile = await this.compressImageClientSide(file);
                            } catch (e) {
                                console.warn('Client-side compression fallback:', e);
                            }

                            const targetUrl = action === 'clock-in' ? this.clockInUrl : this.clockOutUrl;
                            const formData = new FormData();
                            formData.append('latitude', this.userLat);
                            formData.append('longitude', this.userLon);
                            if (this.gpsAccuracyMeters !== null) {
                                formData.append('gps_accuracy', this.gpsAccuracyMeters);
                            }
                            formData.append('photo', uploadFile);
                            if (action === 'clock-out' && this.clockOutNotes && this.clockOutNotes.trim() !== '') {
                                formData.append('notes', this.clockOutNotes.trim());
                            }

                            try {
                                const response = await this.fetchWithTimeout(targetUrl, {
                                    method: 'POST',
                                    headers: {
                                        'Accept': 'application/json',
                                        'X-Requested-With': 'XMLHttpRequest',
                                        'X-CSRF-TOKEN': this.csrfToken || document.querySelector('meta[name="csrf-token"]')?.getAttribute('content') || '',
                                    },
                                    body: formData,
                                }, 30000);

                                const result = await this.parseServerResponse(response);

                                if (typeof result.distance === 'number') {
                                    this.distanceMeters = result.distance;
                                    this.isInsideGeofence = !result.is_outside;
                                }

                                if (response.ok && result.success) {
                                    this.feedbackSuccess = true;
                                    this.feedbackMessage = result.message;
                                    const modalToClose = action === 'clock-in' ? 'clock-in-selfie-modal' : 'clock-out-selfie-modal';
                                    window.dispatchEvent(new CustomEvent('close-modal', { detail: modalToClose }));
                                    const triggered = Array.isArray(result.triggered_broadcasts) ? result.triggered_broadcasts : [];
                                    if (triggered.length > 0 && window.Alpine?.store('pwa')?.openBroadcastQueue) {
                                        window.Alpine.store('pwa').openBroadcastQueue(triggered, { reloadOnClose: true });
                                    } else {
                                        setTimeout(() => window.location.reload(), 500);
                                    }
                                } else {
                                    this.feedbackSuccess = false;
                                    this.feedbackMessage = result.message || this.i18n.errValidation;
                                    this.submitting = false;
                                }
                            } catch (error) {
                                this.feedbackSuccess = false;
                                this.feedbackMessage = (error && error.name === 'AbortError')
                                    ? this.i18n.errUploadTimeout
                                    : this.i18n.errNetwork;
                                this.submitting = false;
                            }
                        },

                        submitAttendance(action, confirmedEarly = false) {
                            if (action === 'clock-in') {
                                this.startClockIn();
                                return;
                            }
                            if (action === 'clock-out') {
                                if (!confirmedEarly && this.isEarlyClockOut()) {
                                    this.earlyRemainingText = this.i18n.earlyRemaining.replace(':remaining', this.formatRemaining());
                                    window.dispatchEvent(new CustomEvent('open-modal', { detail: 'early-clockout-confirm-modal' }));
                                    return;
                                }
                                this.openClockOutSelfieModal();
                                return;
                            }
                        },
                    }));
                });
            </script>
        @endif

        {{-- =====================================================================
             WIDGET 4: SUPER ADMIN (PLATFORM OWNER)
             ===================================================================== --}}
        @if ($user->isSuperAdmin() && $platformStats)
            <section aria-label="Super Admin Platform Overview" class="space-y-4">
                <div class="flex items-center justify-between">
                    <h3 class="text-xs font-bold uppercase tracking-wider text-ink-muted flex items-center gap-2">
                        <span class="w-2 h-2 rounded-full" style="background-color: var(--primary-accent);"></span>
                        {{ __('common.platform_global_overview') }}
                    </h3>
                </div>

                <div class="grid grid-cols-1 sm:grid-cols-3 gap-4">
                    <div class="rounded-xl border border-line bg-surface p-5 shadow-sm">
                        <div class="text-xs font-medium text-ink-muted uppercase">{{ __('common.total_tenant_companies') }}</div>
                        <div class="mt-2 text-3xl font-bold text-ink">
                            {{ $platformStats['total_companies'] }}
                        </div>
                        <div class="mt-1 text-xs text-ink-faint">{{ __('common.registered_active_tenants') }}</div>
                    </div>

                    <div class="rounded-xl border border-line bg-surface p-5 shadow-sm">
                        <div class="text-xs font-medium text-ink-muted uppercase">{{ __('common.total_registered_accounts') }}</div>
                        <div class="mt-2 text-3xl font-bold text-ink">
                            {{ $platformStats['total_users_global'] }}
                        </div>
                        <div class="mt-1 text-xs text-ink-faint">{{ __('common.all_platform_users') }}</div>
                    </div>

                    <div class="rounded-xl border border-line bg-surface p-5 shadow-sm">
                        <div class="text-xs font-medium text-ink-muted uppercase">{{ __('common.current_tenant_context') }}</div>
                        <div class="mt-2 text-lg font-bold text-ink truncate">
                            {{ $activeCompany?->name ?? __('common.global_root_all_tenants') }}
                        </div>
                        <div class="mt-1 text-xs font-mono text-ink-faint">
                            {{ $activeCompany?->code ?? 'ROOT-GLOBAL' }}
                        </div>
                    </div>
                </div>

                <!-- Quick-Switch Context Panel -->
                <div class="rounded-xl border border-line bg-surface p-6 shadow-sm">
                    <h4 class="text-sm font-semibold text-ink mb-3">
                        {{ __('common.quick_switch_tenant_panel') }}
                    </h4>
                    <div class="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-3 gap-3">
                        @foreach ($tenants as $tenant)
                            <form method="POST" action="{{ route('company.switch') }}">
                                @csrf
                                <input type="hidden" name="company_id" value="{{ $tenant->id }}" />
                                <button type="submit"
                                        class="w-full text-left p-3.5 rounded-xl border transition flex items-center justify-between {{ (int) session('active_company_id') === (int) $tenant->id ? 'border-[var(--primary-accent)] bg-surface-muted font-semibold' : 'border-line hover:bg-surface-muted/60' }}">
                                    <div>
                                        <div class="text-sm font-bold text-ink">{{ $tenant->code }}</div>
                                        <div class="text-xs text-ink-muted truncate max-w-[200px]">{{ $tenant->name }}</div>
                                    </div>
                                    <span class="w-3 h-3 rounded-full shrink-0" style="background-color: {{ $tenant->accent_color }};"></span>
                                </button>
                            </form>
                        @endforeach
                    </div>
                </div>
            </section>
        @endif

        {{-- =====================================================================
             WIDGET 3: ADMIN (HRD) & SUPER USER (OWNER / GM)
             ===================================================================== --}}
        @if (($user->isAdmin() || $user->isSuperUser() || ($user->isSuperAdmin() && $activeCompany)) && $corporateStats)
            <section aria-label="Corporate Metrics and Department Breakdown" class="space-y-6">
                <div class="flex items-center justify-between">
                    <h3 class="text-xs font-bold uppercase tracking-wider text-ink-muted flex items-center gap-2">
                        <span class="w-2 h-2 rounded-full" style="background-color: var(--primary-accent);"></span>
                        {{ __('common.corporate_stats_heading', ['code' => $activeCompany?->code]) }}
                    </h3>
                </div>

                <!-- Top Corporate Metrics -->
                <div class="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-4 gap-4">
                    <div class="rounded-xl border border-line bg-surface p-5 shadow-sm">
                        <div class="text-xs font-medium text-ink-muted uppercase">{{ __('common.total_active_employees') }}</div>
                        <div class="mt-2 text-3xl font-bold text-ink">
                            {{ $corporateStats['total_active_employees'] }}
                        </div>
                        <div class="mt-1 text-xs text-ink-faint">{{ __('common.active_status_staff') }}</div>
                    </div>

                    <div class="rounded-xl border border-line bg-surface p-5 shadow-sm">
                        <div class="text-xs font-medium text-ink-muted uppercase">{{ __('common.total_departments') }}</div>
                        <div class="mt-2 text-3xl font-bold text-ink">
                            {{ $corporateStats['total_departments'] }}
                        </div>
                        <div class="mt-1 text-xs text-ink-faint">{{ __('common.registered_org_units') }}</div>
                    </div>

                    <div class="rounded-xl border border-line bg-surface p-5 shadow-sm">
                        <div class="text-xs font-medium text-ink-muted uppercase">{{ __('common.ratio_24h_vs_backoffice') }}</div>
                        <div class="mt-2 text-lg font-bold text-ink">
                            {{ $corporateStats['operational_departments'] }} : {{ $corporateStats['back_office_departments'] }}
                        </div>
                        <div class="mt-1 text-xs text-ink-muted">{{ $corporateStats['ratio_label'] }}</div>
                    </div>

                    <div class="rounded-xl border border-line bg-surface p-5 shadow-sm">
                        <div class="text-xs font-medium text-ink-muted uppercase">{{ __('common.active_geofence_params') }}</div>
                        <div class="mt-2 text-sm font-mono font-semibold text-ink">
                            {{ $corporateStats['geofence_lat'] }}, {{ $corporateStats['geofence_lng'] }}
                        </div>
                        <div class="mt-1 text-xs text-ink-muted">
                            {{ __('common.attendance_radius') }}: <span class="font-bold">{{ $corporateStats['geofence_radius'] }} {{ __('common.meters') }}</span>
                        </div>
                    </div>
                </div>

                <!-- Breakdown Staf per Departemen -->
                <div class="rounded-xl border border-line bg-surface p-6 shadow-sm">
                    <div class="flex items-center justify-between mb-4">
                        <h4 class="text-sm font-semibold text-ink">
                            {{ __('common.dept_staff_breakdown') }}
                        </h4>
                        <span class="text-xs text-ink-muted">{{ __('common.total_dept_count', ['count' => $departmentBreakdown->count()]) }}</span>
                    </div>

                    <div class="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-4 gap-3.5">
                        @foreach ($departmentBreakdown as $dept)
                            <div class="p-4 rounded-xl border border-line bg-surface-muted/40 flex flex-col justify-between gap-3">
                                <div class="flex items-start justify-between gap-2">
                                    <div>
                                        <span class="inline-flex items-center text-xs font-mono font-bold px-2.5 py-0.5 rounded-md bg-ink text-canvas">
                                            {{ $dept->code }}
                                        </span>
                                        <h5 class="text-sm font-semibold text-ink mt-1.5">
                                            {{ $dept->name }}
                                        </h5>
                                    </div>
                                    @if ($dept->is_operational)
                                        <span class="o-badge o-badge-warning">{{ __('common.hours_24') }}</span>
                                    @else
                                        <span class="o-badge o-badge-neutral">{{ __('common.back_office') }}</span>
                                    @endif
                                </div>

                                <div class="pt-2 border-t border-line flex items-center justify-between text-xs">
                                    <span class="text-ink-muted">{{ __('common.active_staff_label') }}</span>
                                    <span class="font-bold text-sm text-ink">{{ __('common.people_count', ['count' => $dept->active_employees_count]) }}</span>
                                </div>
                            </div>
                        @endforeach
                    </div>
                </div>
            </section>
        @endif

        {{-- =====================================================================
             WIDGET 2: MANAGER (KEPALA DEPARTEMEN / SUPERVISOR)
             ===================================================================== --}}
        @if ($user->isManager() && $managerStats)
            <section aria-label="Manager Department Overview" class="space-y-6">
                <div class="flex items-center justify-between">
                    <h3 class="text-xs font-bold uppercase tracking-wider text-ink-muted flex items-center gap-2">
                        <span class="w-2 h-2 rounded-full" style="background-color: var(--primary-accent);"></span>
                        {{ __('common.dept_stats_heading', ['name' => $managerStats['department_name'], 'code' => $managerStats['department_code']]) }}
                    </h3>
                </div>

                <div class="grid grid-cols-1 sm:grid-cols-3 gap-4">
                    <div class="rounded-xl border border-line bg-surface p-5 shadow-sm">
                        <div class="text-xs font-medium text-ink-muted uppercase">{{ __('common.total_team_members') }}</div>
                        <div class="mt-2 text-3xl font-bold text-ink">
                            {{ $managerStats['total_team_members'] }}
                        </div>
                        <div class="mt-1 text-xs text-ink-faint">{{ __('common.department_prefix', ['name' => $managerStats['department_name']]) }}</div>
                    </div>

                    <div class="rounded-xl border border-line bg-surface p-5 shadow-sm">
                        <div class="text-xs font-medium text-ink-muted uppercase">{{ __('common.dept_operational_status') }}</div>
                        <div class="mt-2 text-lg font-bold text-ink">
                            {{ $managerStats['operational_label'] }}
                        </div>
                        <div class="mt-1 text-xs text-ink-faint">{{ __('common.unit_service_type') }}</div>
                    </div>

                    <div class="rounded-xl border border-line bg-surface p-5 shadow-sm">
                        <div class="text-xs font-medium text-ink-muted uppercase">{{ __('common.min_staff_per_shift_quota') }}</div>
                        <div class="mt-2 text-3xl font-bold text-ink">
                            {{ $managerStats['min_staff_per_shift'] }} <span class="text-sm font-normal text-ink-muted">{{ __('common.staff_per_shift_unit') }}</span>
                        </div>
                        <div class="mt-1 text-xs text-ink-faint">{{ __('common.roster_threshold') }}</div>
                    </div>
                </div>

                <!-- Tabel Ringkas Bawahan Langsung -->
                <div class="rounded-xl border border-line bg-surface overflow-hidden shadow-sm">
                    <div class="px-6 py-4 border-b border-line flex items-center justify-between">
                        <div>
                            <h4 class="text-sm font-semibold text-ink">
                                {{ __('common.direct_subordinates_heading', ['code' => $managerStats['department_code']]) }}
                            </h4>
                            <p class="text-xs text-ink-muted">{{ __('common.showing_only_dept_staff', ['name' => $managerStats['department_name']]) }}</p>
                        </div>
                        <a href="{{ route('staff.create') }}"
                           class="inline-flex items-center px-3 py-1.5 rounded-lg text-xs font-semibold text-accent-fg shadow-xs"
                           style="background-color: var(--primary-accent);">
                            {{ __('common.add_team_member') }}
                        </a>
                    </div>

                    <div class="overflow-x-auto">
                        <table class="o-table">
                            <thead>
                                <tr>
                                    <th>{{ __('common.staff_name') }}</th>
                                    <th>{{ __('common.position') }}</th>
                                    <th>{{ __('common.join_date') }}</th>
                                    <th>{{ __('common.tags') }}</th>
                                </tr>
                            </thead>
                            <tbody>
                                @forelse ($subordinates as $sub)
                                    <tr>
                                        <td>
                                            <div class="font-semibold text-ink">{{ $sub->user?->name }}</div>
                                            <div class="text-xs text-ink-muted">{{ $sub->user?->email }}</div>
                                        </td>
                                        <td>{{ $sub->position }}</td>
                                        <td class="text-xs text-ink-muted">{{ $sub->join_date?->format('Y-m-d') }}</td>
                                        <td>
                                            <div class="flex flex-wrap gap-1">
                                                @forelse ($sub->tags as $tag)
                                                    <span class="inline-flex items-center rounded-md px-2 py-0.5 text-2xs font-semibold text-white"
                                                          style="background-color: {{ $tag->badge_color }};">
                                                        {{ $tag->code }}
                                                    </span>
                                                @empty
                                                    <span class="text-xs text-ink-faint">&mdash;</span>
                                                @endforelse
                                            </div>
                                        </td>
                                    </tr>
                                @empty
                                    <tr>
                                        <td colspan="4" class="py-6 text-center text-ink-muted text-xs">
                                            {{ __('common.no_direct_subordinates') }}
                                        </td>
                                    </tr>
                                @endforelse
                            </tbody>
                        </table>
                    </div>
                </div>
            </section>
        @endif

        {{-- =====================================================================
             WIDGET 1: USER (KARYAWAN BIASA) / PROFIL MANDIRI KEPEGAWAIAN
             ===================================================================== --}}
        @if ($user->isUser() || $user->employee)
            <section aria-label="Employee Self-Service Profile" class="space-y-4">
                <div class="flex items-center justify-between">
                    <h3 class="text-xs font-bold uppercase tracking-wider text-ink-muted flex items-center gap-2">
                        <span class="w-2 h-2 rounded-full" style="background-color: var(--primary-accent);"></span>
                        {{ __('common.self_service_profile_heading') }}
                    </h3>
                </div>

                <div class="grid grid-cols-1 lg:grid-cols-3 gap-6">
                    <!-- Kartu Profil Kepegawaian Mandiri -->
                    <div class="lg:col-span-2 rounded-xl border border-line bg-surface p-6 shadow-sm">
                        <div class="border-b border-line pb-4 mb-4">
                            <h4 class="text-lg font-bold text-ink">{{ $user->name }}</h4>
                            <p class="text-xs text-ink-muted">{{ $user->email }} &bull; @<span>{{ $user->username }}</span></p>
                        </div>

                        <dl class="grid grid-cols-1 sm:grid-cols-2 gap-4 text-sm">
                            <div>
                                <dt class="text-xs text-ink-muted uppercase">{{ __('nav.departments') }}</dt>
                                <dd class="font-semibold text-ink mt-0.5">
                                    {{ $user->employee?->department?->name ?? '-' }}
                                    @if ($user->employee?->department?->code)
                                        ({{ $user->employee->department->code }})
                                    @endif
                                </dd>
                            </div>

                            <div>
                                <dt class="text-xs text-ink-muted uppercase">{{ __('common.position_title') }}</dt>
                                <dd class="font-semibold text-ink mt-0.5">
                                    {{ $user->employee?->position ?? '-' }}
                                </dd>
                            </div>

                            <div>
                                <dt class="text-xs text-ink-muted uppercase">{{ __('common.join_date') }}</dt>
                                <dd class="font-semibold text-ink mt-0.5">
                                    {{ $user->employee?->join_date?->format('Y-m-d') ?? '-' }}
                                </dd>
                            </div>

                            <div>
                                <dt class="text-xs text-ink-muted uppercase">{{ __('common.direct_manager') }}</dt>
                                <dd class="font-semibold text-ink mt-0.5">
                                    {{ $user->employee?->manager?->user?->name ?? __('common.no_direct_manager') }}
                                </dd>
                            </div>
                        </dl>

                        @if ($user->employee && $user->employee->tags->isNotEmpty())
                            <div class="mt-4 pt-4 border-t border-line flex items-center gap-2 flex-wrap">
                                <span class="text-xs text-ink-muted">{{ __('common.functional_attributes') }}</span>
                                @foreach ($user->employee->tags as $tag)
                                    <span class="inline-flex items-center rounded-md px-2.5 py-0.5 text-xs font-semibold text-white"
                                          style="background-color: {{ $tag->badge_color }};">
                                        {{ $tag->code }} — {{ $tag->name }}
                                    </span>
                                @endforeach
                            </div>
                        @endif
                    </div>

                    <!-- Ringkasan Status Shift Hari Ini, Saldo Cuti Tahunan & Saldo DP -->
                    <div class="space-y-4">
                        <div class="rounded-xl border border-line bg-surface p-5 shadow-sm">
                            <div class="flex items-center justify-between gap-2">
                                <div class="text-xs font-medium text-ink-muted uppercase">{{ __('common.today_shift_status') }}</div>
                                <button type="button"
                                        @click="$dispatch('open-modal', 'today-schedules-modal')"
                                        class="rounded-xl bg-green-600 hover:bg-green-700 text-white text-xs font-semibold px-3.5 py-2 shadow-sm flex items-center gap-2 cursor-pointer transition-colors">
                                    <span>{{ __('dashboard.btn_view_today_schedule') }}</span>
                                </button>
                            </div>
                            @if (isset($todaySchedule) && $todaySchedule && ! $todaySchedule->isOff())
                                <div class="mt-2 text-base font-bold text-ink">
                                    {{ $todaySchedule->shift?->code ?? __('dashboard.custom_shift_code') }} — {{ $todaySchedule->shift?->name ?? __('dashboard.custom_shift_name') }} ({{ substr($todaySchedule->getEffectiveStartTime(), 0, 5) }}–{{ substr($todaySchedule->getEffectiveEndTime(), 0, 5) }})
                                </div>
                            @else
                                <div class="mt-2 text-base font-bold text-ink">
                                    {{ __('common.not_scheduled_today') }}
                                </div>
                            @endif
                            <p class="mt-1 text-xs text-ink-faint">
                                {{ __('common.today_shift_roster_desc') }}
                            </p>
                        </div>

                        <div class="rounded-xl border border-line bg-surface p-5 shadow-sm">
                            <div class="flex items-center justify-between gap-2">
                                <div class="text-xs font-medium text-ink-muted uppercase">{{ __('common.annual_leave_balance_est') }}</div>
                                <a href="{{ route('leave.index') }}"
                                   class="rounded-lg border border-line bg-surface hover:bg-surface-muted text-ink text-2xs font-semibold px-2.5 py-1 transition">
                                    {{ __('leave.btn_manage_leave') }}
                                </a>
                            </div>
                            <div class="mt-2 text-2xl font-bold text-ink">
                                {{ (int) ($annualLeaveBalance ?? 0) }} <span class="text-xs font-normal text-ink-muted">{{ __('common.working_days_unit') }}</span>
                            </div>
                            <p class="mt-1 text-xs text-ink-faint">
                                {{ __('common.annual_leave_desc') }}
                            </p>
                        </div>

                        <!-- Saldo DP (Day Off Payment / Hak Libur Pengganti) -->
                        <div class="rounded-xl border border-line bg-surface p-5 shadow-sm">
                            <div class="flex items-center justify-between">
                                <div class="text-xs font-medium text-ink-muted uppercase">{{ __('common.dp_balance_est') }}</div>
                                <a href="{{ route('leave.index') }}" class="o-badge o-badge-accent cursor-pointer" title="{{ __('common.dp_tooltip') }}">
                                    {{ __('common.dp_badge') }}
                                </a>
                            </div>
                            <div class="mt-2 text-2xl font-bold text-ink">
                                {{ (int) ($dpBalance ?? 0) }} <span class="text-xs font-normal text-ink-muted">{{ __('common.days_unit') }}</span>
                            </div>
                            <p class="mt-1 text-xs text-ink-faint">
                                {{ __('common.dp_desc') }}
                            </p>
                        </div>
                    </div>
                </div>
            </section>
        @endif

        {{-- =====================================================================
             MODAL NATIVE: JADWAL HARI INI LINTAS DEPARTEMEN (PURE 24-HOUR GANTT)
             ===================================================================== --}}
        <x-ui.modal name="today-schedules-modal" :title="__('dashboard.modal_today_title', ['date' => $todayFormatted ?? ''])" maxWidth="4xl" :fullHeight="true">
            @php
                $todayAvailableShiftsList = $todayAvailableShifts ?? [];
                $todayUniqueTotal = (int) ($todayUniqueStaffCount ?? ($todaySchedules ?? collect())->pluck('employee_id')->filter()->unique()->count());
                $todaySchedulesFilterEntries = collect($todaySchedulesPayload ?? [])->map(fn (array $item): array => [
                    'employee_id' => $item['employee_id'],
                    'shift_filter_key' => $item['shift_filter_key'],
                ])->values()->all();
            @endphp
            <div x-data="todaySchedulesModalFilter({
                    schedules: {{ Js::from($todaySchedulesFilterEntries) }},
                    totalUniqueStaff: {{ Js::from($todayUniqueTotal) }},
                    i18n: {
                        selectedUnit: {{ Js::from(__('dashboard.today_shift_selected_unit')) }},
                        ofTotal: {{ Js::from(__('dashboard.today_of_total_staff', ['total' => ':total'])) }},
                        showFilter: {{ Js::from(__('dashboard.today_shift_filter_show')) }},
                        hideFilter: {{ Js::from(__('dashboard.today_shift_filter_hide')) }},
                    }
                 })"
                 @open-modal.window="if ($event.detail === 'today-schedules-modal') { resetModalState(); }"
                 @close-modal.window="if ($event.detail === 'today-schedules-modal') { resetModalState(); }"
                 x-init="const dlg = $el.closest('dialog'); if (dlg) { dlg.addEventListener('close', () => resetModalState()); }"
                 class="flex-1 min-h-0 flex flex-col gap-3 overflow-hidden">
                <div class="flex-1 min-h-0 flex flex-col rounded-2xl border border-line bg-surface overflow-hidden shadow-2xs">
                    <div class="w-full flex-1 min-h-0 overflow-x-auto overflow-y-auto overscroll-x-contain overscroll-y-contain rounded-2xl">
                        <div class="min-w-[720px] sm:min-w-[860px] relative rounded-2xl bg-surface flex flex-col">
                            <!-- Header Sumbu Waktu 24 Jam (Sticky Top) -->
                            <div class="sticky top-0 z-30 flex items-center bg-surface-muted border-b border-line rounded-t-2xl">
                                <div class="sticky left-0 z-40 w-36 sm:w-48 shrink-0 bg-surface-muted border-r border-line shadow-[2px_0_6px_-2px_rgba(0,0,0,0.08)] px-3 py-2 text-2xs font-bold uppercase tracking-wider text-ink-muted truncate rounded-tl-2xl">
                                    {{ __('dashboard.today_col_staff') }}
                                </div>
                                <div class="flex-1 min-w-0 relative h-8 flex items-center justify-between px-2 text-[10px] font-mono font-semibold text-ink-muted select-none whitespace-nowrap rounded-tr-2xl">
                                    <span class="whitespace-nowrap">00:00</span>
                                    <span class="whitespace-nowrap">02:00</span>
                                    <span class="whitespace-nowrap">04:00</span>
                                    <span class="whitespace-nowrap">06:00</span>
                                    <span class="whitespace-nowrap">08:00</span>
                                    <span class="whitespace-nowrap">10:00</span>
                                    <span class="whitespace-nowrap">12:00</span>
                                    <span class="whitespace-nowrap">14:00</span>
                                    <span class="whitespace-nowrap">16:00</span>
                                    <span class="whitespace-nowrap">18:00</span>
                                    <span class="whitespace-nowrap">20:00</span>
                                    <span class="whitespace-nowrap">22:00</span>
                                    <span class="whitespace-nowrap">24:00</span>
                                </div>
                            </div>

                            @if (($todaySchedulesByDepartment ?? collect())->isNotEmpty())
                                @foreach (($todaySchedulesByDepartment ?? collect()) as $deptName => $deptSchedules)
                                    @php
                                        $deptShiftKeys = $deptSchedules
                                            ->map(fn ($schedule) => (string) ($schedule->getAttribute('shift_filter_key') ?: ($schedule->shift_id ? 'shift:' . $schedule->shift_id : 'custom:' . substr($schedule->getEffectiveStartTime(), 0, 5) . '-' . substr($schedule->getEffectiveEndTime(), 0, 5))))
                                            ->unique()
                                            ->values()
                                            ->all();
                                    @endphp
                                    <!-- Baris Header Pemisah Departemen (Sticky Left / Freeze saat Scroll Horizontal) -->
                                    <div x-show="departmentMatches({{ Js::from($deptShiftKeys) }})"
                                         class="flex items-center bg-surface-muted border-b border-line">
                                        <div class="sticky left-0 z-20 w-36 sm:w-48 shrink-0 bg-surface-muted border-r border-line shadow-[2px_0_6px_-2px_rgba(0,0,0,0.08)] px-3 py-1.5 text-2xs font-bold text-ink-muted uppercase tracking-wider truncate"
                                             title="{{ $deptName }} ({{ $deptSchedules->first()?->employee?->department?->code ?? '-' }})">
                                            {{ $deptName }} ({{ $deptSchedules->first()?->employee?->department?->code ?? '-' }})
                                        </div>
                                        <div class="flex-1 min-w-0 h-7 bg-surface-muted"></div>
                                    </div>

                                    <!-- Baris Staf & Balok Shift 24 Jam -->
                                    @foreach ($deptSchedules->groupBy('employee_id') as $empId => $empSchedules)
                                        @php
                                            $emp = $empSchedules->first()?->employee;
                                            $staffName = $emp?->user?->name ?? '-';
                                            $staffPos = $emp?->position ?? '-';
                                            $staffAvatar = $emp?->user?->avatar_src;
                                            $orderedSchedules = $empSchedules->sortBy(function ($schedule): string {
                                                $prefix = (bool) $schedule->getAttribute('is_overnight_from_yesterday') ? '0_' : '1_';

                                                return $prefix . $schedule->getEffectiveStartTime();
                                            })->values();
                                            $empShiftKeys = $orderedSchedules
                                                ->map(fn ($schedule) => (string) ($schedule->getAttribute('shift_filter_key') ?: ($schedule->shift_id ? 'shift:' . $schedule->shift_id : 'custom:' . substr($schedule->getEffectiveStartTime(), 0, 5) . '-' . substr($schedule->getEffectiveEndTime(), 0, 5))))
                                                ->unique()
                                                ->values()
                                                ->all();
                                            $isMultiTrack = $orderedSchedules->count() > 1;
                                            // Badge MOD hanya untuk shift bertipe MOD pada hari berjalan (bukan tag profil statis).
                                            $hasMod = $orderedSchedules->contains(fn ($schedule) => ! $schedule->isOff()
                                                && $schedule->shift !== null
                                                && ($schedule->shift->code === 'MOD' || ($schedule->shift->is_mod ?? false)));
                                        @endphp
                                        <div x-show="employeeMatches({{ Js::from($empShiftKeys) }})"
                                             data-employee-id="{{ $empId }}"
                                             class="flex items-stretch hover:bg-surface-muted/20 transition-colors">
                                            <!-- Kolom Kiri Staf (Sticky Left) -->
                                            <div class="sticky left-0 z-20 w-36 sm:w-48 shrink-0 bg-surface border-r border-line shadow-[2px_0_6px_-2px_rgba(0,0,0,0.08)] px-2.5 sm:px-3 min-h-10 sm:min-h-12 flex items-center gap-2 border-b border-line/40">
                                                @if ($staffAvatar)
                                                    <img src="{{ $staffAvatar }}"
                                                         alt="{{ $staffName }}"
                                                         loading="lazy"
                                                         class="h-6 w-6 rounded-full object-cover border border-line shrink-0 shadow-2xs" />
                                                @else
                                                    <div class="h-6 w-6 rounded-full flex items-center justify-center text-[10px] font-bold text-accent-fg shrink-0 shadow-2xs"
                                                         style="background-color: var(--primary-accent);">
                                                        {{ strtoupper(substr($staffName, 0, 1)) }}
                                                    </div>
                                                @endif
                                                <div class="min-w-0 flex-1 truncate">
                                                    <div class="flex items-center gap-1">
                                                        <span class="text-xs font-semibold text-ink truncate" title="{{ $staffName }}">{{ $staffName }}</span>
                                                        @if ($hasMod)
                                                            <span class="inline-flex items-center px-1.5 py-0.5 rounded text-3xs font-bold bg-amber-500/10 text-amber-700 dark:text-amber-400 border border-amber-500/20 shrink-0">
                                                                MOD
                                                            </span>
                                                        @endif
                                                    </div>
                                                    <p class="text-[10px] text-ink-muted truncate">{{ $staffPos }}</p>
                                                </div>
                                            </div>

                                            <!-- Kolom Kanan Linimasa 24 Jam -->
                                            @if ($isMultiTrack)
                                                <div class="flex-1 min-w-0 flex flex-col divide-y divide-line/20 border-b border-line/40">
                                                    @foreach ($orderedSchedules as $sched)
                                                        @php
                                                            $isFromYesterday = (bool) $sched->getAttribute('is_overnight_from_yesterday');
                                                            $originDateFormatted = (string) ($sched->getAttribute('origin_date_formatted') ?: '');
                                                            $startStr = $sched->getEffectiveStartTime();
                                                            $endStr = $sched->getEffectiveEndTime();
                                                            $startShort = $startStr !== '' ? substr($startStr, 0, 5) : '00:00';
                                                            $endShort = $endStr !== '' ? substr($endStr, 0, 5) : '24:00';
                                                            if ($isFromYesterday) {
                                                                $endParts = $endStr !== '' ? explode(':', $endStr) : [0, 0];
                                                                $endHours = ((int) ($endParts[0] ?? 0)) + (((int) ($endParts[1] ?? 0)) / 60.0);
                                                                $leftPercent = 0;
                                                                $widthPercent = $endHours > 0 ? round(($endHours / 24.0) * 100, 2) : 4.17;
                                                            } else {
                                                                $startParts = $startStr !== '' ? explode(':', $startStr) : [0, 0];
                                                                $effectiveStartHour = ((int) ($startParts[0] ?? 0)) + (((int) ($startParts[1] ?? 0)) / 60.0);
                                                                $durationHours = $sched->isOff() ? 24.0 : $sched->getDurationInHours();
                                                                $leftPercent = $sched->isOff() ? 0 : round(($effectiveStartHour / 24.0) * 100, 2);
                                                                $widthPercent = $sched->isOff() ? 100 : round(($durationHours / 24.0) * 100, 2);
                                                            }
                                                            $isCrossDay = ! $sched->isOff() && $startStr !== '' && $endStr !== '' && $endStr <= $startStr;
                                                            $shiftFilterKey = (string) ($sched->getAttribute('shift_filter_key') ?: ($sched->shift_id ? 'shift:' . $sched->shift_id : 'custom:' . $startShort . '-' . $endShort));
                                                            $shiftCode = (string) ($sched->getAttribute('shift_display_code') ?: ($sched->shift ? $sched->shift->code : __('dashboard.custom_shift_code')));
                                                            $shiftColor = (string) ($sched->getAttribute('shift_display_color') ?: ($sched->shift ? $sched->shift->color_badge : '#64748B'));
                                                        @endphp
                                                        <div x-show="matchesShift({{ Js::from($shiftFilterKey) }})"
                                                             data-shift-track-key="{{ $shiftFilterKey }}"
                                                             class="relative h-10 sm:h-11 overflow-hidden">
                                                            <div class="pointer-events-none absolute inset-0 grid grid-cols-12 divide-x divide-line/40 z-0">
                                                                <div></div><div></div><div></div><div></div><div></div><div></div>
                                                                <div></div><div></div><div></div><div></div><div></div><div></div>
                                                            </div>

                                                            <div class="absolute top-1 bottom-1 rounded-md px-2 py-0.5 text-white flex items-center justify-between overflow-hidden shadow-2xs z-10 {{ $sched->status === 'draft' ? 'opacity-75 border border-dashed border-amber-400' : 'border border-line-strong/40' }} {{ $isFromYesterday ? 'border-l-4 border-l-amber-300 bg-[repeating-linear-gradient(135deg,transparent,transparent_6px,rgba(255,255,255,0.16)_6px,rgba(255,255,255,0.16)_12px)]' : ($isCrossDay ? 'border-r-4 border-r-amber-300 bg-[repeating-linear-gradient(135deg,transparent,transparent_6px,rgba(255,255,255,0.16)_6px,rgba(255,255,255,0.16)_12px)]' : '') }}"
                                                                 style="background-color: {{ $shiftColor }}; left: {{ $leftPercent }}%; width: {{ $widthPercent }}%;"
                                                                 data-schedule-id="{{ $sched->id }}"
                                                                 data-shift-filter-key="{{ $shiftFilterKey }}"
                                                                 data-overnight-yesterday="{{ $isFromYesterday ? 'true' : 'false' }}"
                                                                 title="{{ $staffName }} — {{ $shiftCode }} ({{ $startShort }} - {{ $endShort }}){{ $isFromYesterday ? ' • ' . __('dashboard.badge_started_yesterday') . ($originDateFormatted !== '' ? ' (' . $originDateFormatted . ')' : '') : '' }}">
                                                                <div class="flex items-center gap-1.5 min-w-0 pr-5">
                                                                    @if ($sched->status === 'draft')
                                                                        <span class="h-1.5 w-1.5 rounded-full bg-amber-300 shrink-0" title="{{ __('roster.status_draft') }}"></span>
                                                                    @endif
                                                                    @if ($isFromYesterday)
                                                                        <span class="inline-flex items-center gap-0.5 text-[9px] font-bold px-1.5 py-0.5 rounded bg-black/35 text-amber-200 shrink-0 whitespace-nowrap">
                                                                            <svg class="w-2.5 h-2.5 shrink-0" xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24" stroke-width="2" stroke="currentColor" aria-hidden="true">
                                                                                <path stroke-linecap="round" stroke-linejoin="round" d="M21.752 15.002A9.72 9.72 0 0 1 18 15.75c-5.385 0-9.75-4.365-9.75-9.75 0-1.33.266-2.597.748-3.752A9.753 9.753 0 0 0 3 11.25C3 16.635 7.365 21 12.75 21a9.753 9.753 0 0 0 9.002-5.998Z" />
                                                                            </svg>
                                                                            <span>{{ __('dashboard.badge_started_yesterday') }}</span>
                                                                        </span>
                                                                    @endif
                                                                    <span class="text-[11px] font-bold leading-none shrink-0">{{ $shiftCode }}</span>
                                                                    @if (! $sched->isOff())
                                                                        <span class="text-[10px] font-mono opacity-90 truncate whitespace-nowrap">{{ $startShort }} - {{ $endShort }}</span>
                                                                    @endif
                                                                    @if ($isCrossDay && ! $isFromYesterday)
                                                                        <span class="text-[8px] font-mono px-1 rounded bg-black/30 text-amber-200 shrink-0">{{ __('roster.cross_day_badge') }}</span>
                                                                    @endif
                                                                </div>
                                                                @if (! $sched->isOff())
                                                                    <span class="absolute top-0.5 right-1 text-3xs font-bold opacity-75 dark:opacity-90 leading-none pointer-events-none select-none">
                                                                        {{ $sched->getDurationInHours() }}h
                                                                    </span>
                                                                @endif
                                                            </div>
                                                        </div>
                                                    @endforeach
                                                </div>
                                            @else
                                                <div class="flex-1 min-w-0 relative h-10 sm:h-12 border-b border-line/40 overflow-hidden">
                                                    <!-- Garis Grid Vertikal Penanda Waktu per 2 Jam (12 Segmen) -->
                                                    <div class="pointer-events-none absolute inset-0 grid grid-cols-12 divide-x divide-line/40 z-0">
                                                        <div></div><div></div><div></div><div></div><div></div><div></div>
                                                        <div></div><div></div><div></div><div></div><div></div><div></div>
                                                    </div>

                                                    @foreach ($orderedSchedules as $sched)
                                                        @php
                                                            $isFromYesterday = (bool) $sched->getAttribute('is_overnight_from_yesterday');
                                                            $originDateFormatted = (string) ($sched->getAttribute('origin_date_formatted') ?: '');
                                                            $startStr = $sched->getEffectiveStartTime();
                                                            $endStr = $sched->getEffectiveEndTime();
                                                            $startShort = $startStr !== '' ? substr($startStr, 0, 5) : '00:00';
                                                            $endShort = $endStr !== '' ? substr($endStr, 0, 5) : '24:00';
                                                            if ($isFromYesterday) {
                                                                $endParts = $endStr !== '' ? explode(':', $endStr) : [0, 0];
                                                                $endHours = ((int) ($endParts[0] ?? 0)) + (((int) ($endParts[1] ?? 0)) / 60.0);
                                                                $leftPercent = 0;
                                                                $widthPercent = $endHours > 0 ? round(($endHours / 24.0) * 100, 2) : 4.17;
                                                            } else {
                                                                $startParts = $startStr !== '' ? explode(':', $startStr) : [0, 0];
                                                                $effectiveStartHour = ((int) ($startParts[0] ?? 0)) + (((int) ($startParts[1] ?? 0)) / 60.0);
                                                                $durationHours = $sched->isOff() ? 24.0 : $sched->getDurationInHours();
                                                                $leftPercent = $sched->isOff() ? 0 : round(($effectiveStartHour / 24.0) * 100, 2);
                                                                $widthPercent = $sched->isOff() ? 100 : round(($durationHours / 24.0) * 100, 2);
                                                            }
                                                            $isCrossDay = ! $sched->isOff() && $startStr !== '' && $endStr !== '' && $endStr <= $startStr;
                                                            $shiftFilterKey = (string) ($sched->getAttribute('shift_filter_key') ?: ($sched->shift_id ? 'shift:' . $sched->shift_id : 'custom:' . $startShort . '-' . $endShort));
                                                            $shiftCode = (string) ($sched->getAttribute('shift_display_code') ?: ($sched->shift ? $sched->shift->code : __('dashboard.custom_shift_code')));
                                                            $shiftColor = (string) ($sched->getAttribute('shift_display_color') ?: ($sched->shift ? $sched->shift->color_badge : '#64748B'));
                                                        @endphp
                                                        <div x-show="matchesShift({{ Js::from($shiftFilterKey) }})"
                                                             class="absolute top-1 bottom-1 rounded-md px-2 py-0.5 text-white flex items-center justify-between overflow-hidden shadow-2xs z-10 {{ $sched->status === 'draft' ? 'opacity-75 border border-dashed border-amber-400' : 'border border-line-strong/40' }} {{ $isFromYesterday ? 'border-l-4 border-l-amber-300 bg-[repeating-linear-gradient(135deg,transparent,transparent_6px,rgba(255,255,255,0.16)_6px,rgba(255,255,255,0.16)_12px)]' : ($isCrossDay ? 'border-r-4 border-r-amber-300 bg-[repeating-linear-gradient(135deg,transparent,transparent_6px,rgba(255,255,255,0.16)_6px,rgba(255,255,255,0.16)_12px)]' : '') }}"
                                                             style="background-color: {{ $shiftColor }}; left: {{ $leftPercent }}%; width: {{ $widthPercent }}%;"
                                                             data-schedule-id="{{ $sched->id }}"
                                                             data-shift-filter-key="{{ $shiftFilterKey }}"
                                                             data-overnight-yesterday="{{ $isFromYesterday ? 'true' : 'false' }}"
                                                             title="{{ $staffName }} — {{ $shiftCode }} ({{ $startShort }} - {{ $endShort }}){{ $isFromYesterday ? ' • ' . __('dashboard.badge_started_yesterday') . ($originDateFormatted !== '' ? ' (' . $originDateFormatted . ')' : '') : '' }}">
                                                            <div class="flex items-center gap-1.5 min-w-0 pr-5">
                                                                @if ($sched->status === 'draft')
                                                                    <span class="h-1.5 w-1.5 rounded-full bg-amber-300 shrink-0" title="{{ __('roster.status_draft') }}"></span>
                                                                @endif
                                                                @if ($isFromYesterday)
                                                                    <span class="inline-flex items-center gap-0.5 text-[9px] font-bold px-1.5 py-0.5 rounded bg-black/35 text-amber-200 shrink-0 whitespace-nowrap">
                                                                        <svg class="w-2.5 h-2.5 shrink-0" xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24" stroke-width="2" stroke="currentColor" aria-hidden="true">
                                                                            <path stroke-linecap="round" stroke-linejoin="round" d="M21.752 15.002A9.72 9.72 0 0 1 18 15.75c-5.385 0-9.75-4.365-9.75-9.75 0-1.33.266-2.597.748-3.752A9.753 9.753 0 0 0 3 11.25C3 16.635 7.365 21 12.75 21a9.753 9.753 0 0 0 9.002-5.998Z" />
                                                                        </svg>
                                                                        <span>{{ __('dashboard.badge_started_yesterday') }}</span>
                                                                    </span>
                                                                @endif
                                                                <span class="text-[11px] font-bold leading-none shrink-0">{{ $shiftCode }}</span>
                                                                @if (! $sched->isOff())
                                                                    <span class="text-[10px] font-mono opacity-90 truncate whitespace-nowrap">{{ $startShort }} - {{ $endShort }}</span>
                                                                @endif
                                                                @if ($isCrossDay && ! $isFromYesterday)
                                                                    <span class="text-[8px] font-mono px-1 rounded bg-black/30 text-amber-200 shrink-0">{{ __('roster.cross_day_badge') }}</span>
                                                                @endif
                                                            </div>
                                                            @if (! $sched->isOff())
                                                                <span class="absolute top-0.5 right-1 text-3xs font-bold opacity-75 dark:opacity-90 leading-none pointer-events-none select-none">
                                                                    {{ $sched->getDurationInHours() }}h
                                                                </span>
                                                            @endif
                                                        </div>
                                                    @endforeach
                                                </div>
                                            @endif
                                        </div>
                                    @endforeach
                                @endforeach
                            @else
                                <div class="py-10 text-center text-xs text-ink-muted font-medium">
                                    {{ __('dashboard.today_empty_schedules') }}
                                </div>
                            @endif
                        </div>
                    </div>
                </div>

                <!-- Area Bawah: Jumlah Staf Masuk & Panel Collapsible Filter Shift -->
                <div class="shrink-0 flex flex-col gap-2">
                    <!-- Footer Total Staf Masuk (Karyawan Unik) -->
                    <div data-today-schedules-footer
                         class="shrink-0 rounded-xl border border-line bg-surface-muted/60 px-3.5 py-2.5 flex flex-wrap items-center justify-between gap-2">
                        <div class="flex items-center gap-2 text-xs font-semibold text-ink">
                            <svg class="w-4 h-4 shrink-0 text-ink-muted" xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24" stroke-width="2" stroke="currentColor" aria-hidden="true">
                                <path stroke-linecap="round" stroke-linejoin="round" d="M15 19.128a9.38 9.38 0 0 0 2.625.372 9.337 9.337 0 0 0 4.121-.952 4.125 4.125 0 0 0-7.533-2.493M15 19.128v-.003c0-1.113-.285-2.16-.786-3.07M15 19.128v.106A12.318 12.318 0 0 1 8.624 21c-2.331 0-4.512-.645-6.374-1.766l-.001-.109a6.375 6.375 0 0 1 11.964-3.07M12 6.375a3.375 3.375 0 1 1-6.75 0 3.375 3.375 0 0 1 6.75 0Zm8.25 2.25a2.625 2.625 0 1 1-5.25 0 2.625 2.625 0 0 1 5.25 0Z" />
                            </svg>
                            <span x-show="!isFiltered">{{ __('dashboard.today_total_staff_label') }}</span>
                            <span x-show="isFiltered" x-cloak>{{ __('dashboard.today_filtered_staff_label') }}</span>
                        </div>
                        <div class="flex items-baseline gap-1.5">
                            <span data-today-unique-staff-count
                                  x-text="filteredUniqueStaffCount"
                                  class="text-base font-mono font-bold text-ink">{{ $todayUniqueTotal }}</span>
                            <span class="text-xs font-semibold text-ink-muted">{{ __('dashboard.today_staff_unit') }}</span>
                            <span x-show="isFiltered"
                                  x-cloak
                                  x-text="'(' + i18n.ofTotal.replace(':total', totalUniqueStaff) + ')'"
                                  class="text-2xs text-ink-muted"></span>
                        </div>
                    </div>

                    @if (! empty($todayAvailableShiftsList))
                        <div data-today-shift-filter-bar
                             class="shrink-0 rounded-xl border border-line bg-surface-muted/60 overflow-hidden">
                            <div class="flex items-center justify-between gap-2 px-3 py-2">
                                <button type="button"
                                        data-today-shift-filter-toggle
                                        @click="shiftFilterOpen = !shiftFilterOpen"
                                        :aria-expanded="shiftFilterOpen.toString()"
                                        aria-controls="today-shift-filter-panel"
                                        class="flex-1 min-w-0 flex items-center justify-between gap-2 text-left cursor-pointer focus:outline-none">
                                    <span class="flex flex-wrap items-center gap-1.5 min-w-0 text-2xs font-bold uppercase tracking-wider text-ink-muted">
                                        <svg class="w-3.5 h-3.5 shrink-0 text-ink-muted" xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24" stroke-width="2" stroke="currentColor" aria-hidden="true">
                                            <path stroke-linecap="round" stroke-linejoin="round" d="M12 3c2.755 0 5.455.232 8.083.678.533.09.917.556.917 1.096v1.044a2.25 2.25 0 0 1-.659 1.591l-5.432 5.432a2.25 2.25 0 0 0-.659 1.591v2.927a2.25 2.25 0 0 1-1.244 2.013L9.75 21v-6.568a2.25 2.25 0 0 0-.659-1.591L3.659 7.409A2.25 2.25 0 0 1 3 5.818V4.774c0-.54.384-1.006.917-1.096A48.32 48.32 0 0 1 12 3Z" />
                                        </svg>
                                        <span>{{ __('dashboard.today_shift_filter_label') }}</span>
                                        <span x-show="isFiltered"
                                              x-cloak
                                              class="inline-flex items-center rounded-full bg-brand/10 px-2 py-0.5 text-[10px] font-semibold normal-case tracking-normal text-ink"
                                              x-text="selectedShiftKeys.length + ' ' + i18n.selectedUnit"></span>
                                    </span>
                                    <span class="flex items-center gap-1.5 shrink-0 text-2xs font-semibold text-ink-muted">
                                        <span class="hidden sm:inline" x-text="shiftFilterOpen ? i18n.hideFilter : i18n.showFilter">{{ __('dashboard.today_shift_filter_show') }}</span>
                                        <svg class="w-4 h-4 shrink-0 transition-transform duration-200"
                                             :class="{ 'rotate-180': shiftFilterOpen }"
                                             xmlns="http://www.w3.org/2000/svg"
                                             fill="none"
                                             viewBox="0 0 24 24"
                                             stroke-width="2"
                                             stroke="currentColor"
                                             aria-hidden="true">
                                            <path stroke-linecap="round" stroke-linejoin="round" d="m19.5 8.25-7.5 7.5-7.5-7.5" />
                                        </svg>
                                    </span>
                                </button>
                                <button type="button"
                                        data-today-shift-filter-reset
                                        x-show="isFiltered"
                                        x-cloak
                                        @click.stop="resetFilter()"
                                        class="shrink-0 inline-flex items-center gap-1 rounded-lg border border-line bg-surface px-2.5 py-1 text-2xs font-semibold text-ink-muted hover:text-ink hover:bg-surface-muted transition-colors cursor-pointer">
                                    <svg class="w-3 h-3 shrink-0" xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24" stroke-width="2" stroke="currentColor" aria-hidden="true">
                                        <path stroke-linecap="round" stroke-linejoin="round" d="M6 18 18 6M6 6l12 12" />
                                    </svg>
                                    <span>{{ __('dashboard.today_shift_filter_reset') }}</span>
                                </button>
                            </div>

                            <div id="today-shift-filter-panel"
                                 data-today-shift-filter-panel
                                 x-show="shiftFilterOpen"
                                 x-collapse
                                 x-cloak
                                 class="border-t border-line/70">
                                <div class="max-h-36 overflow-y-auto px-3 py-2.5">
                                    <div class="flex flex-wrap items-center gap-1.5" role="group" aria-label="{{ __('dashboard.today_shift_filter_label') }}">
                                        @foreach ($todayAvailableShiftsList as $shiftOpt)
                                            @php
                                                $optKey = (string) $shiftOpt['shift_filter_key'];
                                                $optCode = (string) $shiftOpt['shift_code'];
                                                $optName = (string) $shiftOpt['shift_name'];
                                                $optTime = $shiftOpt['start_time'] . '–' . $shiftOpt['end_time'];
                                                $optColor = (string) $shiftOpt['color_badge'];
                                                $optCount = (int) $shiftOpt['staff_count'];
                                            @endphp
                                            <button type="button"
                                                    @click="toggleShift({{ Js::from($optKey) }})"
                                                    :aria-pressed="isShiftSelected({{ Js::from($optKey) }}) ? 'true' : 'false'"
                                                    :class="isShiftSelected({{ Js::from($optKey) }})
                                                        ? 'border-brand bg-brand/10 text-ink ring-1 ring-brand shadow-2xs'
                                                        : 'border-line bg-surface text-ink-muted hover:text-ink hover:bg-surface-muted'"
                                                    data-shift-filter-pill="{{ $optKey }}"
                                                    title="{{ $optName }} ({{ $optTime }})"
                                                    class="inline-flex items-center gap-1.5 rounded-full border px-2.5 py-1 text-2xs font-semibold transition-all cursor-pointer">
                                                <span class="h-2 w-2 rounded-full shrink-0" style="background-color: {{ $optColor }};"></span>
                                                <span class="font-bold">{{ $optCode }}</span>
                                                <span class="font-mono text-[10px] opacity-80">{{ $optTime }}</span>
                                                <span class="inline-flex items-center justify-center rounded-full bg-surface-muted px-1.5 py-0.5 text-[10px] font-mono font-bold text-ink leading-none">{{ $optCount }}</span>
                                            </button>
                                        @endforeach
                                    </div>
                                </div>
                            </div>
                        </div>
                    @endif
                </div>
            </div>
        </x-ui.modal>

        @if ($company?->qr_enabled ?? ($activeCompany?->qr_enabled ?? false))
            <div x-data="dashboardQrModal({
                     showUrl: @js(route('dashboard.qr.show')),
                     customUrl: @js(route('dashboard.qr.custom.update')),
                     i18n: {
                         loadFailed: @js(__('dashboard.qr_err_load_failed')),
                         saveFailed: @js(__('dashboard.qr_err_save_failed')),
                         renderFailed: @js(__('dashboard.qr_err_render_failed'))
                     }
                 })"
                 @open-dashboard-qr.window="openAndLoad()">
                <x-ui.modal name="dashboard-qr-modal" :title="__('dashboard.modal_qr_title')" maxWidth="md">
                    <div class="space-y-4">
                        <template x-if="loading">
                            <div class="py-10 text-center text-xs text-ink-muted">
                                {{ __('dashboard.qr_loading') }}
                            </div>
                        </template>

                        <template x-if="!loading && error">
                            <div role="alert"
                                 class="rounded-xl border border-red-500/30 bg-red-500/10 px-3.5 py-2.5 text-xs font-medium text-red-700 dark:text-red-300"
                                 x-text="error"></div>
                        </template>

                        <template x-if="!loading && !error">
                            <div class="space-y-4">
                                <!-- Badge sumber QR -->
                                <div class="flex justify-center">
                                    <span :class="isCustom ? 'bg-amber-500/15 text-amber-700 dark:text-amber-300 border-amber-500/30' : 'bg-surface-muted text-ink-muted border-line'"
                                          class="inline-flex items-center rounded-full border px-2.5 py-0.5 text-2xs font-semibold"
                                          x-text="isCustom ? @js(__('dashboard.qr_badge_custom')) : @js(__('dashboard.qr_badge_default'))"></span>
                                </div>

                                <!-- Kondisi Terkonfigurasi: Gambar QR -> Teks String -> Tombol Unduh -->
                                <template x-if="isConfigured && qrDataUrl">
                                    <div class="flex flex-col items-center gap-3 text-center">
                                        <img id="dashboard-qr-image"
                                             :src="qrDataUrl"
                                             alt="{{ __('dashboard.modal_qr_title') }}"
                                             class="w-60 h-60 rounded-xl border border-line object-contain shadow-sm" />

                                        <div id="dashboard-qr-payload-text"
                                             class="w-full rounded-xl border border-line bg-surface-muted/60 px-3 py-2 text-xs font-mono text-ink whitespace-pre-wrap break-all select-all"
                                             x-text="resolvedPayload"></div>

                                        <button type="button"
                                                id="btn-download-dashboard-qr"
                                                @click="downloadQr()"
                                                class="inline-flex items-center justify-center gap-2 rounded-xl bg-brand text-[var(--color-brand-fg,#ffffff)] px-4 py-2 text-xs font-semibold shadow-sm hover:opacity-95 transition cursor-pointer">
                                            <svg class="w-4 h-4 shrink-0" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                                                <path d="M4 16v1a3 3 0 003 3h10a3 3 0 003-3v-1m-4-4l-4 4m0 0l-4-4m4 4V4" />
                                            </svg>
                                            <span>{{ __('dashboard.qr_btn_download') }}</span>
                                        </button>
                                    </div>
                                </template>

                                <!-- Kondisi Tidak Diset / Kosong -->
                                <template x-if="!isConfigured">
                                    <div id="dashboard-qr-not-configured"
                                         class="rounded-2xl border border-dashed border-line-strong bg-surface-muted/40 p-6 text-center space-y-1.5">
                                        <p class="text-sm font-bold text-ink">{{ __('dashboard.qr_not_configured') }}</p>
                                        <p class="text-2xs text-ink-muted">{{ __('dashboard.qr_not_configured_hint') }}</p>
                                    </div>
                                </template>

                                <!-- Input Custom QR (Jika diizinkan oleh perusahaan) -->
                                <template x-if="allowUserCustom">
                                    <form @submit.prevent="saveCustomQr()" class="pt-4 border-t border-line space-y-2.5">
                                        <label for="dashboard-custom-qr-input" class="block text-xs font-semibold text-ink">
                                            {{ __('dashboard.qr_custom_label') }}
                                        </label>
                                        <input id="dashboard-custom-qr-input"
                                               type="text"
                                               maxlength="255"
                                               x-model="customInput"
                                               :placeholder="defaultPayload"
                                               class="w-full rounded-xl border border-line bg-surface-muted px-3 py-2 text-xs font-mono text-ink placeholder:text-ink-faint focus:outline-none focus:ring-2 focus:ring-brand" />
                                        <p class="text-2xs text-ink-muted">{{ __('dashboard.qr_custom_hint') }}</p>

                                        <template x-if="feedback">
                                            <div role="alert"
                                                 :class="feedbackSuccess ? 'text-emerald-700 dark:text-emerald-300' : 'text-red-700 dark:text-red-300'"
                                                 class="text-2xs font-medium"
                                                 x-text="feedback"></div>
                                        </template>

                                        <div class="flex flex-wrap items-center justify-end gap-2 pt-1">
                                            <template x-if="isCustom">
                                                <button type="button"
                                                        id="btn-reset-dashboard-qr"
                                                        @click="resetCustomQr()"
                                                        :disabled="saving"
                                                        class="rounded-xl border border-line bg-surface hover:bg-surface-muted px-3.5 py-2 text-xs font-semibold text-ink disabled:opacity-50 transition cursor-pointer">
                                                    {{ __('dashboard.qr_custom_btn_reset') }}
                                                </button>
                                            </template>
                                            <button type="submit"
                                                    id="btn-save-dashboard-qr"
                                                    :disabled="saving"
                                                    class="rounded-xl bg-accent px-4 py-2 text-xs font-bold text-white shadow-sm hover:opacity-95 disabled:opacity-60 transition cursor-pointer">
                                                {{ __('dashboard.qr_custom_btn_save') }}
                                            </button>
                                        </div>
                                    </form>
                                </template>
                            </div>
                        </template>
                    </div>
                </x-ui.modal>
            </div>
        @endif

        <script>
            document.addEventListener('alpine:init', () => {
                Alpine.data('todaySchedulesModalFilter', (config) => ({
                    shiftFilterOpen: false,
                    selectedShiftKeys: [],
                    schedules: Array.isArray(config.schedules) ? config.schedules : [],
                    totalUniqueStaff: Number(config.totalUniqueStaff || 0),
                    i18n: config.i18n || { selectedUnit: '', ofTotal: '', showFilter: '', hideFilter: '' },

                    get isFiltered() {
                        return this.selectedShiftKeys.length > 0;
                    },

                    isShiftSelected(key) {
                        return this.selectedShiftKeys.includes(key);
                    },

                    toggleShift(key) {
                        if (this.selectedShiftKeys.includes(key)) {
                            this.selectedShiftKeys = this.selectedShiftKeys.filter((k) => k !== key);
                        } else {
                            this.selectedShiftKeys = [...this.selectedShiftKeys, key];
                        }
                    },

                    resetFilter() {
                        this.selectedShiftKeys = [];
                    },

                    resetModalState() {
                        this.selectedShiftKeys = [];
                        this.shiftFilterOpen = false;
                    },

                    matchesShift(key) {
                        if (!this.isFiltered) return true;
                        return this.selectedShiftKeys.includes(key);
                    },

                    employeeMatches(empKeys) {
                        if (!this.isFiltered) return true;
                        return Array.isArray(empKeys) && empKeys.some((k) => this.selectedShiftKeys.includes(k));
                    },

                    departmentMatches(deptKeys) {
                        if (!this.isFiltered) return true;
                        return Array.isArray(deptKeys) && deptKeys.some((k) => this.selectedShiftKeys.includes(k));
                    },

                    get filteredUniqueStaffCount() {
                        if (!this.isFiltered) return this.totalUniqueStaff;
                        const uniqueEmployees = new Set();
                        for (const entry of this.schedules) {
                            if (this.selectedShiftKeys.includes(entry.shift_filter_key) && entry.employee_id !== null && entry.employee_id !== undefined) {
                                uniqueEmployees.add(entry.employee_id);
                            }
                        }
                        return uniqueEmployees.size;
                    },
                }));
            });
        </script>
        @if (! empty(session('triggered_broadcasts')))
            <script>
                document.addEventListener('alpine:initialized', () => {
                    window.Alpine?.store('pwa')?.openBroadcastQueue({{ Js::from(session('triggered_broadcasts')) }}, { fromFlash: true });
                });
            </script>
        @endif
    </div>
</x-app-layout>
