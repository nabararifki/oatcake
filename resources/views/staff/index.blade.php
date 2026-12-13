<x-app-layout>
    <x-slot name="header">
        <div class="flex flex-col sm:flex-row sm:items-center sm:justify-between gap-3">
            <div>
                <h2 class="font-semibold text-xl text-ink leading-tight">
                    {{ __('staff.title_directory') }}
                </h2>
                <p class="text-xs text-ink-muted mt-1">
                    {{ $company?->name ?? __('common.global_root_all_tenants') }} &mdash; {{ __('staff.subtitle_directory', ['count' => $employees->total()]) }}
                </p>
            </div>
            <a href="{{ route('staff.create') }}"
               class="inline-flex items-center gap-2 px-4 py-2.5 rounded-xl bg-accent text-accent-fg font-semibold shadow-md shadow-accent/20 hover:opacity-95 transition-all text-xs">
                {{ __('staff.add_new_staff') }}
            </a>
        </div>
    </x-slot>

    @php
        $selectedTagIds = $selectedTagIds ?? [];
        $selectedTagCount = count($selectedTagIds);
        $hasActiveFilters = ($filters['search'] ?? '') !== ''
            || (($canFilterDepartment ?? false) && ($filters['department_id'] ?? '') !== '')
            || ($filters['role'] ?? '') !== ''
            || ($filters['status'] ?? '') !== ''
            || $selectedTagCount > 0;
    @endphp

    <div class="space-y-4"
         x-data="staffDirectoryConsole({
             deleteDescTemplate: @js(__('staff.modal_delete_desc', ['name' => '__NAME__'])),
             detailErrorFallback: @js(__('staff.detail_error'))
         })">
        @if (session('success'))
            <div class="rounded-xl border border-emerald-500/30 bg-emerald-500/10 text-emerald-700 dark:text-emerald-300 p-4 text-sm flex items-center justify-between shadow-sm">
                <div class="flex items-center gap-2">
                    <span class="w-2.5 h-2.5 rounded-full bg-emerald-500"></span>
                    <span class="font-medium">{{ session('success') }}</span>
                </div>
            </div>
        @endif

        <!-- Filter Bar Direktori Staf Lanjutan & Pengalih Mode Tampilan -->
        <div class="rounded-2xl border border-line bg-surface p-4 shadow-sm space-y-3">
            <form method="GET" action="{{ route('staff.index') }}">
                @foreach ($selectedTagIds as $tid)
                    <input type="hidden" name="tag_ids[]" value="{{ $tid }}" />
                @endforeach

                <div class="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-6 gap-3 items-end">
                    <div class="lg:col-span-2">
                        <label for="filter-search" class="block text-2xs font-semibold text-ink-muted uppercase tracking-wider mb-1">
                            {{ __('staff.filter_search_label') }}
                        </label>
                        <input id="filter-search"
                               type="text"
                               name="search"
                               value="{{ $filters['search'] ?? '' }}"
                               placeholder="{{ __('staff.filter_search_placeholder') }}"
                               class="w-full rounded-xl border border-line bg-canvas px-3 py-2 text-xs text-ink placeholder:text-ink-faint focus:border-accent focus:outline-none focus:ring-1 focus:ring-accent" />
                    </div>

                    @if ($canFilterDepartment ?? false)
                        <div>
                            <label for="filter-department" class="block text-2xs font-semibold text-ink-muted uppercase tracking-wider mb-1">
                                {{ __('staff.filter_department') }}
                            </label>
                            <select id="filter-department"
                                    name="department_id"
                                    class="w-full rounded-xl border border-line bg-canvas px-3 py-2 text-xs text-ink focus:border-accent focus:outline-none focus:ring-1 focus:ring-accent">
                                <option value="">{{ __('staff.filter_all_departments') }}</option>
                                @foreach ($departments as $dept)
                                    <option value="{{ $dept->id }}" @selected((string) ($filters['department_id'] ?? '') === (string) $dept->id)>
                                        {{ $dept->code }} — {{ $dept->name }}
                                    </option>
                                @endforeach
                            </select>
                        </div>
                    @endif

                    <div>
                        <label for="filter-role" class="block text-2xs font-semibold text-ink-muted uppercase tracking-wider mb-1">
                            {{ __('staff.filter_role') }}
                        </label>
                        @php
                            $filterRoleLabels = [
                                'super_admin' => __('staff.role_super_admin'),
                                'super_user' => __('staff.role_super_user'),
                                'admin_hr' => __('staff.role_admin_hr'),
                                'manager' => __('staff.role_manager'),
                                'admin_staff' => __('staff.role_admin_staff'),
                                'user' => __('staff.role_user'),
                            ];
                        @endphp
                        <select id="filter-role"
                                name="role"
                                class="w-full rounded-xl border border-line bg-canvas px-3 py-2 text-xs text-ink focus:border-accent focus:outline-none focus:ring-1 focus:ring-accent">
                            <option value="">{{ __('staff.filter_all_roles') }}</option>
                            @foreach ($availableRoles as $roleOpt)
                                <option value="{{ $roleOpt }}" @selected(($filters['role'] ?? '') === $roleOpt)>
                                    {{ $filterRoleLabels[$roleOpt] ?? strtoupper(str_replace('_', ' ', $roleOpt)) }}
                                </option>
                            @endforeach
                        </select>
                    </div>

                    <div>
                        <label for="filter-status" class="block text-2xs font-semibold text-ink-muted uppercase tracking-wider mb-1">
                            {{ __('staff.filter_status') }}
                        </label>
                        <select id="filter-status"
                                name="status"
                                class="w-full rounded-xl border border-line bg-canvas px-3 py-2 text-xs text-ink focus:border-accent focus:outline-none focus:ring-1 focus:ring-accent">
                            <option value="">{{ __('staff.filter_all_statuses') }}</option>
                            <option value="active" @selected(($filters['status'] ?? '') === 'active')>{{ __('staff.status_active') }}</option>
                            <option value="inactive" @selected(($filters['status'] ?? '') === 'inactive')>{{ __('staff.status_inactive') }}</option>
                            <option value="on_leave" @selected(($filters['status'] ?? '') === 'on_leave')>{{ __('staff.status_on_leave') }}</option>
                        </select>
                    </div>

                    <div>
                        <span class="block text-2xs font-semibold text-ink-muted uppercase tracking-wider mb-1">
                            {{ __('staff.filter_tag') }}
                        </span>
                        <button type="button"
                                id="staff-tag-filter"
                                @click="$dispatch('open-modal', 'staff-tag-filter-modal')"
                                class="w-full inline-flex items-center justify-between gap-2 px-3 py-2 rounded-xl border text-xs font-semibold transition-colors cursor-pointer {{ $selectedTagCount > 0 ? 'border-accent bg-accent/10 text-accent hover:bg-accent/15' : 'border-line bg-canvas hover:bg-surface-muted text-ink' }}">
                            <span class="inline-flex items-center gap-1.5 min-w-0 truncate">
                                <svg class="w-3.5 h-3.5 shrink-0 {{ $selectedTagCount > 0 ? 'text-accent' : 'text-ink-muted' }}" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                                    <path d="M9.568 3H5.25A2.25 2.25 0 003 5.25v4.318c0 .597.237 1.17.659 1.591l9.581 9.581c.699.699 1.78.872 2.607.33a18.095 18.095 0 005.223-5.223c.542-.827.369-1.908-.33-2.607L11.16 3.66A2.25 2.25 0 009.568 3z" />
                                    <path d="M6 6h.008v.008H6V6z" />
                                </svg>
                                <span class="truncate">
                                    {{ $selectedTagCount > 0 ? __('staff.tag_filter_selected_count', ['count' => $selectedTagCount]) : __('staff.filter_all_tags') }}
                                </span>
                            </span>
                            @if ($selectedTagCount > 0)
                                <span class="inline-flex items-center justify-center rounded-full bg-accent text-accent-fg px-1.5 py-0.5 text-[10px] font-bold leading-none shrink-0">
                                    {{ $selectedTagCount }}
                                </span>
                            @endif
                        </button>
                    </div>

                    <div class="lg:col-span-6 flex flex-wrap items-center justify-between gap-3 pt-1 border-t border-line/70">
                        <!-- Toggle Mode Tampilan List / Card (Persisten via localStorage) -->
                        <div class="inline-flex items-center rounded-xl border border-line bg-canvas p-1 gap-1"
                             role="group"
                             aria-label="{{ __('staff.view_mode_label') }}">
                            <button type="button"
                                    id="staff-view-mode-list"
                                    @click="setViewMode('list')"
                                    :aria-pressed="(viewMode === 'list').toString()"
                                    :class="viewMode === 'list'
                                        ? 'bg-brand text-[var(--color-brand-fg,#ffffff)] shadow-2xs'
                                        : 'text-ink-muted hover:text-ink hover:bg-surface-muted'"
                                    class="inline-flex items-center gap-1.5 px-3 py-1.5 rounded-lg text-xs font-semibold transition-colors cursor-pointer">
                                <svg class="w-3.5 h-3.5 shrink-0" xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24" stroke-width="2" stroke="currentColor" aria-hidden="true">
                                    <path stroke-linecap="round" stroke-linejoin="round" d="M8.25 6.75h12M8.25 12h12m-12 5.25h12M3.75 6.75h.007v.008H3.75V6.75Zm.375 0a.375.375 0 1 1-.75 0 .375.375 0 0 1 .75 0ZM3.75 12h.007v.008H3.75V12Zm.375 0a.375.375 0 1 1-.75 0 .375.375 0 0 1 .75 0Zm-.375 5.25h.007v.008H3.75v-.008Zm.375 0a.375.375 0 1 1-.75 0 .375.375 0 0 1 .75 0Z" />
                                </svg>
                                <span>{{ __('staff.view_mode_list') }}</span>
                            </button>
                            <button type="button"
                                    id="staff-view-mode-card"
                                    @click="setViewMode('card')"
                                    :aria-pressed="(viewMode === 'card').toString()"
                                    :class="viewMode === 'card'
                                        ? 'bg-brand text-[var(--color-brand-fg,#ffffff)] shadow-2xs'
                                        : 'text-ink-muted hover:text-ink hover:bg-surface-muted'"
                                    class="inline-flex items-center gap-1.5 px-3 py-1.5 rounded-lg text-xs font-semibold transition-colors cursor-pointer">
                                <svg class="w-3.5 h-3.5 shrink-0" xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24" stroke-width="2" stroke="currentColor" aria-hidden="true">
                                    <path stroke-linecap="round" stroke-linejoin="round" d="M3.75 6A2.25 2.25 0 0 1 6 3.75h2.25A2.25 2.25 0 0 1 10.5 6v2.25a2.25 2.25 0 0 1-2.25 2.25H6a2.25 2.25 0 0 1-2.25-2.25V6ZM3.75 15.75A2.25 2.25 0 0 1 6 13.5h2.25a2.25 2.25 0 0 1 2.25 2.25V18a2.25 2.25 0 0 1-2.25 2.25H6A2.25 2.25 0 0 1 3.75 18v-2.25ZM13.5 6a2.25 2.25 0 0 1 2.25-2.25H18A2.25 2.25 0 0 1 20.25 6v2.25A2.25 2.25 0 0 1 18 10.5h-2.25a2.25 2.25 0 0 1-2.25-2.25V6ZM13.5 15.75a2.25 2.25 0 0 1 2.25-2.25H18a2.25 2.25 0 0 1 2.25 2.25V18A2.25 2.25 0 0 1 18 20.25h-2.25A2.25 2.25 0 0 1 13.5 18v-2.25Z" />
                                </svg>
                                <span>{{ __('staff.view_mode_card') }}</span>
                            </button>
                        </div>

                        <div class="flex items-center gap-2 ml-auto">
                            @if ($hasActiveFilters)
                                <a href="{{ route('staff.index') }}"
                                   class="inline-flex items-center px-3.5 py-2 rounded-xl border border-line bg-surface-muted hover:bg-surface text-xs font-medium text-ink transition-colors">
                                    {{ __('staff.filter_btn_reset') }}
                                </a>
                            @endif
                            <button type="submit"
                                    class="inline-flex items-center gap-1.5 px-4 py-2 rounded-xl bg-accent text-accent-fg text-xs font-semibold shadow-sm hover:opacity-95 transition-all cursor-pointer">
                                <svg class="w-3.5 h-3.5" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                                    <polygon points="22 3 2 3 10 12.46 10 19 14 21 14 12.46 22 3" />
                                </svg>
                                <span>{{ __('staff.filter_btn_apply') }}</span>
                            </button>
                        </div>
                    </div>
                </div>
            </form>
        </div>

        <!-- Mode Tampilan List (Tabel Eksisting + Nama Interaktif) -->
        <div id="staff-list-view" x-show="viewMode === 'list'">
            <x-ui.table :striped="true" class="rounded-xl border border-line bg-surface shadow-sm overflow-hidden">
                <x-slot name="header">
                    <tr class="bg-surface-muted border-b border-line">
                        <th class="py-3 px-4 bg-surface-muted text-2xs font-semibold uppercase tracking-wider text-ink-muted">{{ __('staff.table_name_email') }}</th>
                        <th class="py-3 px-4 bg-surface-muted text-2xs font-semibold uppercase tracking-wider text-ink-muted">{{ __('staff.table_department') }}</th>
                        <th class="py-3 px-4 bg-surface-muted text-2xs font-semibold uppercase tracking-wider text-ink-muted">{{ __('staff.table_position') }}</th>
                        <th class="py-3 px-4 bg-surface-muted text-2xs font-semibold uppercase tracking-wider text-ink-muted">{{ __('staff.table_role') }}</th>
                        <th class="py-3 px-4 bg-surface-muted text-2xs font-semibold uppercase tracking-wider text-ink-muted">{{ __('staff.table_status') }}</th>
                        <th class="py-3 px-4 bg-surface-muted text-2xs font-semibold uppercase tracking-wider text-ink-muted">{{ __('staff.table_tags') }}</th>
                        <th class="py-3 px-4 bg-surface-muted text-2xs font-semibold uppercase tracking-wider text-ink-muted text-right">{{ __('staff.table_action') }}</th>
                    </tr>
                </x-slot>

                @forelse ($employees as $employee)
                    <tr class="hover:bg-surface-muted/50 transition-colors">
                        <td class="py-3 px-4">
                            <button type="button"
                                    data-staff-detail-trigger="list"
                                    @click="openDetailModal({{ Js::from(route('staff.show', $employee)) }})"
                                    aria-label="{{ __('staff.detail_open_profile', ['name' => $employee->user?->name ?? '-']) }}"
                                    class="text-left font-semibold text-ink hover:text-brand focus:outline-none focus:underline cursor-pointer transition-colors">
                                {{ $employee->user?->name ?? '-' }}
                            </button>
                            <div class="text-xs text-ink-muted">{{ $employee->user?->email ?? '-' }} (@<span>{{ $employee->user?->username }}</span>)</div>
                        </td>
                        <td class="py-3 px-4">
                            @if ($employee->department)
                                <span class="font-medium text-ink">{{ $employee->department->name }}</span>
                                <span class="text-xs text-ink-muted block">{{ $employee->department->code }}</span>
                            @else
                                <span class="text-ink-faint">-</span>
                            @endif
                        </td>
                        <td class="py-3 px-4">
                            <div class="text-ink">{{ $employee->position }}</div>
                            <div class="text-xs text-ink-muted">{{ __('staff.field_join_date') }}: {{ $employee->join_date?->format('Y-m-d') }}</div>
                        </td>
                        <td class="py-3 px-4">
                            @php
                                $staffRole = $employee->user?->role ?? 'user';
                                $staffRoleKey = 'staff.role_' . $staffRole;
                                $staffRoleLabel = __($staffRoleKey) !== $staffRoleKey ? __($staffRoleKey) : strtoupper(str_replace('_', ' ', $staffRole));
                            @endphp
                            <span class="o-badge o-badge-neutral uppercase">
                                {{ $staffRoleLabel }}
                            </span>
                        </td>
                        <td class="py-3 px-4">
                            @php
                                $staffStatus = $employee->status ?? 'active';
                                $staffStatusKey = 'staff.status_' . $staffStatus;
                                $staffStatusLabel = __($staffStatusKey) !== $staffStatusKey ? __($staffStatusKey) : $staffStatus;
                                $statusBadgeClass = match ($staffStatus) {
                                    'active' => 'o-badge-success',
                                    'on_leave' => 'bg-amber-500/15 text-amber-700 dark:text-amber-300 border border-amber-500/30',
                                    default => 'o-badge-neutral',
                                };
                            @endphp
                            <span class="o-badge {{ $statusBadgeClass }} uppercase">
                                {{ $staffStatusLabel }}
                            </span>
                        </td>
                        <td class="py-3 px-4">
                            <div class="flex flex-wrap gap-1.5">
                                @forelse ($employee->tags as $tag)
                                    @php
                                        $tagDescKey = 'roster.tag_desc_' . strtolower($tag->code);
                                        $tagLabelKey = 'roster.tag_' . strtolower($tag->code);
                                        $resolvedTagDesc = __($tagDescKey) !== $tagDescKey ? __($tagDescKey) : $tag->name;
                                        $resolvedTagLabel = __($tagLabelKey) !== $tagLabelKey ? __($tagLabelKey) : $tag->name;
                                    @endphp
                                    <span class="inline-flex items-center rounded-md px-2 py-0.5 text-2xs font-semibold text-white"
                                          style="background-color: {{ $tag->badge_color }};"
                                          title="{{ $resolvedTagDesc }}">
                                        {{ $resolvedTagLabel }}
                                    </span>
                                @empty
                                    <span class="text-xs text-ink-faint">&mdash;</span>
                                @endforelse
                            </div>
                        </td>
                        <td class="py-3 px-4 text-right">
                            <div class="inline-flex items-center justify-end gap-1.5">
                                @can('update', $employee)
                                    <a href="{{ route('staff.edit', $employee) }}"
                                       aria-label="{{ __('staff.action_edit') }}"
                                       title="{{ __('staff.action_edit') }}"
                                       class="inline-flex items-center justify-center w-8 h-8 rounded-lg border border-line bg-surface hover:bg-surface-muted text-ink-muted hover:text-ink transition-colors shadow-sm focus:outline-none focus:ring-2 focus:ring-accent/20">
                                        <svg class="w-4 h-4" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="1.75" d="M16.862 4.487l1.687-1.688a1.875 1.875 0 112.652 2.652L6.832 19.82a4.5 4.5 0 01-1.897 1.13l-2.685.8.8-2.685a4.5 4.5 0 011.13-1.897L16.863 4.487zm0 0L19.5 7.125" />
                                        </svg>
                                    </a>
                                @endcan

                                @can('delete', $employee)
                                    <button type="button"
                                            @click="openDeleteModal({{ Js::from(route('staff.destroy', $employee)) }}, {{ Js::from($employee->user?->name ?? '') }})"
                                            aria-label="{{ __('staff.action_delete') }}"
                                            title="{{ __('staff.action_delete') }}"
                                            class="inline-flex items-center justify-center w-8 h-8 rounded-lg border border-line bg-surface hover:bg-red-50 dark:hover:bg-red-950/40 text-ink-muted hover:text-red-600 transition-colors shadow-sm focus:outline-none focus:ring-2 focus:ring-red-500/20">
                                        <svg class="w-4 h-4" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="1.75" d="M19 7l-.867 12.142A2 2 0 0116.138 21H7.862a2 2 0 01-1.995-1.858L5 7m5 4v6m4-6v6m1-10V4a1 1 0 00-1-1h-4a1 1 0 00-1 1v3M4 7h16" />
                                        </svg>
                                    </button>
                                @endcan
                            </div>
                        </td>
                    </tr>
                @empty
                    <tr>
                        <td colspan="7" class="py-8 text-center text-ink-muted">
                            {{ __('staff.empty_directory') }}
                        </td>
                    </tr>
                @endforelse
            </x-ui.table>
        </div>

        <!-- Mode Tampilan Card (Bersih: Foto Kiri, Nama/Jabatan/Tags Kanan tanpa Tombol Edit/Hapus) -->
        <div id="staff-card-view" x-show="viewMode === 'card'" x-cloak>
            @if ($employees->isEmpty())
                <div class="rounded-2xl border border-line bg-surface p-8 text-center text-sm text-ink-muted shadow-sm">
                    {{ __('staff.empty_directory') }}
                </div>
            @else
                <div class="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-3 xl:grid-cols-4 gap-4">
                    @foreach ($employees as $employee)
                        @php
                            $cardName = $employee->user?->name ?? '-';
                            $cardAvatar = $employee->user?->avatar_src;
                            $cardInitial = strtoupper(mb_substr($cardName, 0, 1));
                            $cardVisibleTags = $employee->tags->take(3);
                            $cardExtraTagCount = max(0, $employee->tags->count() - 3);
                        @endphp
                        <div class="rounded-2xl border border-line bg-surface p-4 shadow-sm hover:border-brand/40 transition-colors flex items-start gap-3.5 min-h-[112px]">
                            <!-- Sisi Kiri: Avatar / Fallback Inisial -->
                            @if ($cardAvatar)
                                <img src="{{ $cardAvatar }}"
                                     alt="{{ $cardName }}"
                                     class="h-12 w-12 rounded-full object-cover border border-line bg-surface-muted shrink-0" />
                            @else
                                <span class="h-12 w-12 rounded-full flex items-center justify-center text-sm font-bold bg-brand text-[var(--color-brand-fg,#ffffff)] shrink-0">
                                    {{ $cardInitial }}
                                </span>
                            @endif

                            <!-- Sisi Kanan: Nama (Klik untuk Detail), Jabatan, dan Tags -->
                            <div class="min-w-0 flex-1 space-y-1.5">
                                <div>
                                    <button type="button"
                                            data-staff-detail-trigger="card"
                                            @click="openDetailModal({{ Js::from(route('staff.show', $employee)) }})"
                                            aria-label="{{ __('staff.detail_open_profile', ['name' => $cardName]) }}"
                                            class="text-left text-sm font-bold text-ink hover:text-brand focus:outline-none focus:underline cursor-pointer transition-colors truncate block w-full">
                                        {{ $cardName }}
                                    </button>
                                    <p class="text-xs text-ink-muted truncate">
                                        {{ $employee->position ?? '-' }}
                                    </p>
                                </div>

                                <div class="flex flex-wrap items-center gap-1 pt-0.5">
                                    @forelse ($cardVisibleTags as $tag)
                                        @php
                                            $tagDescKey = 'roster.tag_desc_' . strtolower($tag->code);
                                            $tagLabelKey = 'roster.tag_' . strtolower($tag->code);
                                            $resolvedTagDesc = __($tagDescKey) !== $tagDescKey ? __($tagDescKey) : $tag->name;
                                            $resolvedTagLabel = __($tagLabelKey) !== $tagLabelKey ? __($tagLabelKey) : $tag->name;
                                        @endphp
                                        <span class="inline-flex items-center rounded-md px-2 py-0.5 text-[10px] font-semibold text-white max-w-[140px] truncate"
                                              style="background-color: {{ $tag->badge_color }};"
                                              title="{{ $resolvedTagDesc }}">
                                            {{ $resolvedTagLabel }}
                                        </span>
                                    @empty
                                        <span class="text-2xs text-ink-faint">&mdash;</span>
                                    @endforelse

                                    @if ($cardExtraTagCount > 0)
                                        <span class="inline-flex items-center rounded-md bg-surface-muted px-1.5 py-0.5 text-[10px] font-mono font-semibold text-ink-muted border border-line">
                                            +{{ $cardExtraTagCount }}
                                        </span>
                                    @endif
                                </div>
                            </div>
                        </div>
                    @endforeach
                </div>
            @endif
        </div>

        @if ($employees->hasPages())
            <div class="pt-2">
                {{ $employees->links() }}
            </div>
        @endif

        <!-- Modal Informasi Lengkap Karyawan (Card & List) -->
        <x-ui.modal name="staff-detail-modal" :title="__('staff.modal_detail_title')" maxWidth="lg">
            <div class="space-y-4">
                <template x-if="detailLoading">
                    <div class="py-8 text-center text-xs text-ink-muted">
                        {{ __('staff.detail_loading') }}
                    </div>
                </template>

                <template x-if="!detailLoading && detailError !== ''">
                    <div class="rounded-xl border border-red-500/30 bg-red-500/10 p-3.5 text-xs text-red-700 dark:text-red-300" x-text="detailError"></div>
                </template>

                <template x-if="!detailLoading && activeEmployee">
                    <div class="space-y-4">
                        <!-- Header Profil: Avatar + Nama + Jabatan + Lencana Status -->
                        <div class="flex flex-col sm:flex-row sm:items-center gap-4 rounded-2xl border border-line bg-surface-muted/50 p-4">
                            <template x-if="activeEmployee.avatar_url">
                                <img :src="activeEmployee.avatar_url"
                                     :alt="activeEmployee.name"
                                     class="h-16 w-16 rounded-full object-cover border border-line bg-surface shrink-0" />
                            </template>
                            <template x-if="!activeEmployee.avatar_url">
                                <span class="h-16 w-16 rounded-full flex items-center justify-center text-xl font-bold bg-brand text-[var(--color-brand-fg,#ffffff)] shrink-0"
                                      x-text="activeEmployee.initial || 'U'"></span>
                            </template>

                            <div class="min-w-0 flex-1 space-y-1.5">
                                <div class="text-base font-bold text-ink truncate" x-text="activeEmployee.name"></div>
                                <div class="text-xs text-ink-muted" x-text="activeEmployee.position || '-'"></div>
                                <div class="flex flex-wrap items-center gap-1.5 pt-0.5">
                                    <span class="o-badge o-badge-neutral uppercase" x-text="activeEmployee.role_label"></span>
                                    <span class="o-badge uppercase"
                                          :class="activeEmployee.status === 'active'
                                              ? 'o-badge-success'
                                              : (activeEmployee.status === 'on_leave'
                                                  ? 'bg-amber-500/15 text-amber-700 dark:text-amber-300 border border-amber-500/30'
                                                  : 'o-badge-neutral')"
                                          x-text="activeEmployee.status_label"></span>
                                    <span class="o-badge"
                                          :class="activeEmployee.is_active ? 'o-badge-accent' : 'o-badge-danger'"
                                          x-text="activeEmployee.is_active ? '{{ __('staff.detail_account_active') }}' : '{{ __('staff.detail_account_inactive') }}'"></span>
                                </div>
                            </div>
                        </div>

                        <!-- Grid Metadata Kepegawaian & Akun (Zero Sensitive Fields) -->
                        <div class="grid grid-cols-1 sm:grid-cols-2 gap-3 text-xs">
                            <div class="rounded-xl border border-line bg-surface p-3 space-y-0.5">
                                <div class="text-2xs font-semibold uppercase tracking-wider text-ink-muted">{{ __('staff.field_department') }}</div>
                                <div class="font-semibold text-ink"
                                     x-text="activeEmployee.department_name ? `${activeEmployee.department_code} — ${activeEmployee.department_name}` : '-'"></div>
                            </div>

                            <div class="rounded-xl border border-line bg-surface p-3 space-y-0.5">
                                <div class="text-2xs font-semibold uppercase tracking-wider text-ink-muted">{{ __('staff.field_manager') }}</div>
                                <div class="font-semibold text-ink"
                                     x-text="activeEmployee.manager_name ? (activeEmployee.manager_position ? `${activeEmployee.manager_name} (${activeEmployee.manager_position})` : activeEmployee.manager_name) : '{{ __('staff.detail_no_manager') }}'"></div>
                            </div>

                            <div class="rounded-xl border border-line bg-surface p-3 space-y-0.5">
                                <div class="text-2xs font-semibold uppercase tracking-wider text-ink-muted">{{ __('staff.field_join_date') }}</div>
                                <div class="font-mono font-semibold text-ink" x-text="activeEmployee.join_date || '-'"></div>
                            </div>

                            <div class="rounded-xl border border-line bg-surface p-3 space-y-0.5">
                                <div class="text-2xs font-semibold uppercase tracking-wider text-ink-muted">{{ __('staff.field_phone') }}</div>
                                <div class="font-mono font-semibold text-ink" x-text="activeEmployee.phone || '-'"></div>
                            </div>

                            <div class="rounded-xl border border-line bg-surface p-3 space-y-0.5">
                                <div class="text-2xs font-semibold uppercase tracking-wider text-ink-muted">Email</div>
                                <div class="font-medium text-ink break-all" x-text="activeEmployee.email || '-'"></div>
                            </div>

                            <div class="rounded-xl border border-line bg-surface p-3 space-y-0.5">
                                <div class="text-2xs font-semibold uppercase tracking-wider text-ink-muted">{{ __('staff.field_username') }}</div>
                                <div class="font-mono font-medium text-ink" x-text="activeEmployee.username ? `@${activeEmployee.username}` : '-'"></div>
                            </div>
                        </div>

                        <!-- Daftar Lengkap Tags Karyawan -->
                        <div class="rounded-xl border border-line bg-surface p-3.5 space-y-2">
                            <div class="text-2xs font-semibold uppercase tracking-wider text-ink-muted">{{ __('staff.table_tags') }}</div>
                            <template x-if="!activeEmployee.tags || activeEmployee.tags.length === 0">
                                <div class="text-xs text-ink-faint">&mdash;</div>
                            </template>
                            <template x-if="activeEmployee.tags && activeEmployee.tags.length > 0">
                                <div class="flex flex-wrap gap-1.5">
                                    <template x-for="tag in activeEmployee.tags" :key="tag.id">
                                        <span class="inline-flex items-center gap-1 rounded-md px-2.5 py-1 text-2xs font-semibold text-white"
                                              :style="`background-color: ${tag.badge_color}`"
                                              :title="tag.description">
                                            <span x-text="tag.label"></span>
                                            <template x-if="tag.is_system">
                                                <span class="rounded bg-black/20 px-1 py-0.25 text-[9px] uppercase tracking-wide">
                                                    {{ __('roster.tag_filter_system_badge') }}
                                                </span>
                                            </template>
                                        </span>
                                    </template>
                                </div>
                            </template>
                        </div>

                        <!-- Footer Modal Berbasis RBAC (Edit & Hapus) -->
                        <div class="flex flex-wrap items-center justify-between gap-2 pt-3 border-t border-line">
                            <div class="flex items-center gap-2">
                                <template x-if="activeEmployee.can_update && activeEmployee.edit_url">
                                    <a :href="activeEmployee.edit_url"
                                       class="inline-flex items-center gap-1.5 px-3.5 py-2 rounded-xl bg-brand text-[var(--color-brand-fg,#ffffff)] text-xs font-semibold shadow-sm hover:opacity-95 transition-opacity">
                                        <svg class="w-3.5 h-3.5" fill="none" stroke="currentColor" viewBox="0 0 24 24" aria-hidden="true">
                                            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="1.75" d="M16.862 4.487l1.687-1.688a1.875 1.875 0 112.652 2.652L6.832 19.82a4.5 4.5 0 01-1.897 1.13l-2.685.8.8-2.685a4.5 4.5 0 011.13-1.897L16.863 4.487zm0 0L19.5 7.125" />
                                        </svg>
                                        <span>{{ __('staff.action_edit') }}</span>
                                    </a>
                                </template>

                                <template x-if="activeEmployee.can_delete && activeEmployee.delete_url">
                                    <button type="button"
                                            @click="triggerDeleteFromDetail()"
                                            class="inline-flex items-center gap-1.5 px-3.5 py-2 rounded-xl border border-red-500/30 bg-red-500/10 text-red-600 dark:text-red-400 hover:bg-red-500/20 text-xs font-semibold transition-colors cursor-pointer">
                                        <svg class="w-3.5 h-3.5" fill="none" stroke="currentColor" viewBox="0 0 24 24" aria-hidden="true">
                                            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="1.75" d="M19 7l-.867 12.142A2 2 0 0116.138 21H7.862a2 2 0 01-1.995-1.858L5 7m5 4v6m4-6v6m1-10V4a1 1 0 00-1-1h-4a1 1 0 00-1 1v3M4 7h16" />
                                        </svg>
                                        <span>{{ __('staff.action_delete') }}</span>
                                    </button>
                                </template>
                            </div>

                            <button type="button"
                                    @click="closeDetailModal()"
                                    class="ml-auto px-4 py-2 rounded-xl border border-line bg-surface hover:bg-surface-muted text-ink text-xs font-medium transition-colors cursor-pointer">
                                {{ __('staff.detail_btn_close') }}
                            </button>
                        </div>
                    </div>
                </template>
            </div>
        </x-ui.modal>

        <!-- Modal Filter Multi-Select Tag Karyawan (Mengikuti Pola Halaman Roster) -->
        <x-ui.modal name="staff-tag-filter-modal" :title="__('staff.tag_filter_modal_title')" maxWidth="md">
            <form method="GET" action="{{ route('staff.index') }}" class="space-y-4">
                @if (($filters['search'] ?? '') !== '')
                    <input type="hidden" name="search" value="{{ $filters['search'] }}" />
                @endif
                @if (($canFilterDepartment ?? false) && ($filters['department_id'] ?? '') !== '')
                    <input type="hidden" name="department_id" value="{{ $filters['department_id'] }}" />
                @endif
                @if (($filters['role'] ?? '') !== '')
                    <input type="hidden" name="role" value="{{ $filters['role'] }}" />
                @endif
                @if (($filters['status'] ?? '') !== '')
                    <input type="hidden" name="status" value="{{ $filters['status'] }}" />
                @endif

                <p class="text-xs text-ink-muted leading-relaxed">
                    {{ __('staff.tag_filter_modal_desc') }}
                </p>

                @if ($tags->isEmpty())
                    <div class="rounded-xl border border-dashed border-line px-4 py-6 text-center text-xs text-ink-muted">
                        {{ __('staff.tag_filter_empty') }}
                    </div>
                @else
                    <div>
                        <input type="text"
                               x-model="tagFilterSearch"
                               placeholder="{{ __('staff.tag_filter_search_placeholder') }}"
                               class="w-full rounded-xl border border-line bg-canvas px-3 py-2 text-xs text-ink placeholder:text-ink-faint focus:border-accent focus:outline-none focus:ring-1 focus:ring-accent" />
                    </div>

                    <div class="max-h-72 overflow-y-auto space-y-1.5 pr-1">
                        @foreach ($tags as $tagOpt)
                            @php
                                $isTagChecked = in_array($tagOpt->id, $selectedTagIds, true);
                                $tagSearchHaystack = strtolower($tagOpt->code.' '.$tagOpt->name);
                            @endphp
                            <label x-show="!tagFilterSearch.trim() || {{ Js::from($tagSearchHaystack) }}.includes(tagFilterSearch.trim().toLowerCase())"
                                   class="flex items-center justify-between gap-3 rounded-xl border px-3 py-2.5 cursor-pointer transition-colors {{ $isTagChecked ? 'border-accent bg-accent/10' : 'border-line bg-surface hover:bg-surface-muted' }}">
                                <span class="flex items-center gap-2.5 min-w-0">
                                    <input type="checkbox"
                                           name="tag_ids[]"
                                           value="{{ $tagOpt->id }}"
                                           @checked($isTagChecked)
                                           class="rounded border-line-strong bg-surface text-accent focus:ring-accent shrink-0" />
                                    <span class="h-2.5 w-2.5 rounded-full shrink-0"
                                          style="background-color: {{ $tagOpt->badge_color ?? '#64748B' }}"></span>
                                    <span class="text-xs font-mono font-bold text-ink shrink-0">{{ $tagOpt->code }}</span>
                                    <span class="text-xs font-medium text-ink truncate">{{ $tagOpt->name }}</span>
                                </span>
                                @if ($tagOpt->isSystemTag())
                                    <span class="px-1.5 py-0.5 rounded bg-surface-muted border border-line text-[10px] font-semibold text-ink-muted shrink-0">
                                        {{ __('roster.tag_filter_system_badge') }}
                                    </span>
                                @endif
                            </label>
                        @endforeach
                    </div>
                @endif

                <div class="flex flex-wrap items-center justify-between gap-2 pt-3 border-t border-line">
                    <a href="{{ route('staff.index', array_filter([
                            'search' => $filters['search'] ?? null,
                            'department_id' => ($canFilterDepartment ?? false) ? ($filters['department_id'] ?? null) : null,
                            'role' => $filters['role'] ?? null,
                            'status' => $filters['status'] ?? null,
                        ], fn ($v) => $v !== null && $v !== '')) }}"
                       class="px-3 py-1.5 rounded-lg text-xs font-semibold text-ink-muted hover:text-ink hover:bg-surface-muted transition-colors">
                        {{ __('staff.tag_filter_reset') }}
                    </a>

                    <div class="flex items-center gap-2">
                        <button type="button"
                                @click="$dispatch('close-modal', 'staff-tag-filter-modal')"
                                class="px-4 py-2 rounded-xl border border-line bg-surface hover:bg-surface-muted text-ink text-xs font-medium transition-colors cursor-pointer">
                            {{ __('common.cancel') }}
                        </button>
                        <button type="submit"
                                class="px-4 py-2 rounded-xl bg-accent text-accent-fg text-xs font-semibold shadow-sm hover:opacity-95 transition-all cursor-pointer">
                            {{ __('staff.tag_filter_apply') }}
                        </button>
                    </div>
                </div>
            </form>
        </x-ui.modal>

        <!-- Modal Konfirmasi Penghapusan Staf Destruktif (<dialog>) -->
        <x-ui.modal name="delete-staff-modal" :title="__('staff.modal_delete_title')" maxWidth="md">
            <div class="space-y-4">
                <div class="flex items-start gap-3">
                    <div class="h-10 w-10 rounded-xl bg-red-500/15 text-red-600 dark:text-red-400 flex items-center justify-center shrink-0">
                        <svg class="w-5 h-5" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 9v2m0 4h.01m-6.938 4h13.856c1.54 0 2.502-1.667 1.732-3L13.732 4c-.77-1.333-2.694-1.333-3.464 0L3.34 16c-.77 1.333.192 3 1.732 3z" />
                        </svg>
                    </div>
                    <p class="text-xs text-ink-muted leading-relaxed"
                       x-text="deleteDescTemplate.replace('__NAME__', deleteEmployeeName)">
                        {{ __('staff.modal_delete_desc', ['name' => '...']) }}
                    </p>
                </div>

                <form method="POST" :action="deleteActionUrl" class="flex items-center justify-end gap-2 pt-3 border-t border-line">
                    @csrf
                    @method('DELETE')
                    <button type="button"
                            @click="closeDeleteModal()"
                            class="px-4 py-2 rounded-xl border border-line bg-surface hover:bg-surface-muted text-ink text-xs font-medium transition-colors cursor-pointer">
                        {{ __('staff.btn_cancel') }}
                    </button>
                    <button type="submit"
                            class="px-4 py-2 rounded-xl bg-red-600 hover:bg-red-700 text-white text-xs font-semibold shadow-sm transition-colors cursor-pointer">
                        {{ __('staff.btn_confirm_delete') }}
                    </button>
                </form>
            </div>
        </x-ui.modal>
    </div>

    <script>
        function staffDirectoryConsole(config) {
            return {
                viewMode: 'list',
                tagFilterSearch: '',
                detailLoading: false,
                detailError: '',
                activeEmployee: null,
                deleteEmployeeName: '',
                deleteActionUrl: '',
                deleteDescTemplate: config.deleteDescTemplate || '',
                detailErrorFallback: config.detailErrorFallback || 'Error',

                init() {
                    try {
                        const savedMode = window.localStorage.getItem('oatcake_staff_view_mode');
                        if (savedMode === 'card' || savedMode === 'list') {
                            this.viewMode = savedMode;
                        }
                    } catch (e) {
                        // Ignore storage access errors in private contexts
                    }
                },

                setViewMode(mode) {
                    if (mode !== 'list' && mode !== 'card') {
                        return;
                    }
                    this.viewMode = mode;
                    try {
                        window.localStorage.setItem('oatcake_staff_view_mode', mode);
                    } catch (e) {
                        // Ignore storage access errors
                    }
                },

                async openDetailModal(detailUrl) {
                    this.detailLoading = true;
                    this.detailError = '';
                    this.activeEmployee = null;
                    window.dispatchEvent(new CustomEvent('open-modal', { detail: 'staff-detail-modal' }));

                    try {
                        const response = await fetch(detailUrl, {
                            headers: {
                                Accept: 'application/json',
                                'X-Requested-With': 'XMLHttpRequest',
                            },
                            credentials: 'same-origin',
                        });

                        if (!response.ok) {
                            throw new Error(`HTTP ${response.status}`);
                        }

                        const json = await response.json();
                        this.activeEmployee = json.data || json;
                    } catch (e) {
                        this.detailError = this.detailErrorFallback;
                    } finally {
                        this.detailLoading = false;
                    }
                },

                closeDetailModal() {
                    window.dispatchEvent(new CustomEvent('close-modal', { detail: 'staff-detail-modal' }));
                },

                triggerDeleteFromDetail() {
                    if (!this.activeEmployee || !this.activeEmployee.delete_url) {
                        return;
                    }
                    const url = this.activeEmployee.delete_url;
                    const name = this.activeEmployee.name || '';
                    this.closeDetailModal();
                    this.openDeleteModal(url, name);
                },

                openDeleteModal(actionUrl, name) {
                    this.deleteActionUrl = actionUrl;
                    this.deleteEmployeeName = name;
                    window.dispatchEvent(new CustomEvent('open-modal', { detail: 'delete-staff-modal' }));
                },

                closeDeleteModal() {
                    window.dispatchEvent(new CustomEvent('close-modal', { detail: 'delete-staff-modal' }));
                },
            };
        }
    </script>
</x-app-layout>
