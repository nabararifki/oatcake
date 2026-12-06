@props([
    'name',
    'title',
    'hint' => null,
    'inputId',
    'cameraInputId' => null,
    'hiddenInputId',
    'formId',
    'previewId' => null,
    'aspectRatio' => '1',
    'allowRatioToggle' => false,
    'preservePng' => false,
    'forcePng' => false,
])

@php
    $titleId = 'cropper-title-' . \Illuminate\Support\Str::slug($name);
    $config = [
        'inputId' => $inputId,
        'cameraInputId' => $cameraInputId,
        'hiddenInputId' => $hiddenInputId,
        'formId' => $formId,
        'previewId' => $previewId,
        'aspectRatio' => $aspectRatio,
        'preservePng' => (bool) $preservePng,
        'forcePng' => (bool) $forcePng,
        'i18n' => [
            'invalidFile' => __('common.cropper_err_invalid_file'),
            'processError' => __('common.cropper_err_process'),
        ],
    ];
@endphp

<dialog
    id="{{ $name }}"
    x-ref="dialog"
    x-data="imageCropperModal({{ \Illuminate\Support\Js::from($config) }})"
    @close="handleModalClose()"
    @click="if ($event.target === $el) closeModal()"
    role="dialog"
    aria-modal="true"
    aria-labelledby="{{ $titleId }}"
    class="o-modal z-modal m-3 sm:m-auto w-[calc(100%-1.5rem)] sm:w-full sm:max-w-xl max-h-[92vh] p-0 bg-transparent border-0 outline-none backdrop:bg-zinc-950/60 backdrop:backdrop-blur-[2px]"
>
    <div
        class="w-full max-h-[92vh] bg-surface-raised text-ink border border-line-strong rounded-2xl sm:rounded-3xl shadow-xl p-5 flex flex-col gap-4 overflow-hidden"
    >
        <div class="flex items-start justify-between gap-4 border-b border-line pb-3">
            <div class="min-w-0">
                <h2 id="{{ $titleId }}" class="text-base sm:text-lg font-semibold text-ink">
                    {{ $title }}
                </h2>
                @if ($hint)
                    <p class="text-xs text-ink-muted mt-0.5">{{ $hint }}</p>
                @endif
            </div>
            <button
                type="button"
                @click="closeModal()"
                aria-label="{{ __('common.cancel') }}"
                title="{{ __('common.cancel') }}"
                class="inline-flex items-center justify-center rounded-lg p-1.5 text-ink-muted hover:bg-surface-muted hover:text-ink focus:outline-none focus:ring-2 focus:ring-brand transition-colors cursor-pointer shrink-0"
            >
                <svg class="h-4 w-4" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                    <path d="M6 18L18 6M6 6l12 12" />
                </svg>
            </button>
        </div>

        <template x-if="errorMessage">
            <div role="alert" class="px-3.5 py-2 rounded-xl border border-red-500/30 bg-red-500/10 text-xs font-medium text-red-600 dark:text-red-400" x-text="errorMessage"></div>
        </template>

        <div class="block w-full h-[60vh] max-h-[500px] overflow-hidden rounded-xl border border-line bg-surface-muted">
            <img x-ref="cropperImage"
                 :src="imageSrc"
                 alt="Crop preview"
                 style="display: block; max-width: 100%;"
                 class="block max-w-full" />
        </div>

        <div class="flex flex-wrap items-center justify-between gap-2">
            <div class="flex flex-wrap items-center gap-1.5">
                <button type="button"
                        @click="zoomIn()"
                        title="{{ __('common.cropper_zoom_in') }}"
                        aria-label="{{ __('common.cropper_zoom_in') }}"
                        class="inline-flex items-center gap-1 px-2.5 py-1.5 rounded-xl border border-line bg-surface hover:bg-surface-muted focus:outline-none focus:border-brand focus:ring-2 focus:ring-brand text-xs font-medium text-ink transition-colors cursor-pointer">
                    <svg class="w-3.5 h-3.5" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                        <path d="M21 21l-5.197-5.197m0 0A7.5 7.5 0 105.196 5.196a7.5 7.5 0 0010.607 10.607zM10.5 7.5v6m3-3h-6" />
                    </svg>
                    <span class="hidden sm:inline">{{ __('common.cropper_zoom_in') }}</span>
                </button>
                <button type="button"
                        @click="zoomOut()"
                        title="{{ __('common.cropper_zoom_out') }}"
                        aria-label="{{ __('common.cropper_zoom_out') }}"
                        class="inline-flex items-center gap-1 px-2.5 py-1.5 rounded-xl border border-line bg-surface hover:bg-surface-muted focus:outline-none focus:border-brand focus:ring-2 focus:ring-brand text-xs font-medium text-ink transition-colors cursor-pointer">
                    <svg class="w-3.5 h-3.5" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                        <path d="M21 21l-5.197-5.197m0 0A7.5 7.5 0 105.196 5.196a7.5 7.5 0 0010.607 10.607zM13.5 10.5h-6" />
                    </svg>
                    <span class="hidden sm:inline">{{ __('common.cropper_zoom_out') }}</span>
                </button>
                <button type="button"
                        @click="rotateLeft()"
                        title="{{ __('common.cropper_rotate_left') }}"
                        aria-label="{{ __('common.cropper_rotate_left') }}"
                        class="inline-flex items-center gap-1 px-2.5 py-1.5 rounded-xl border border-line bg-surface hover:bg-surface-muted focus:outline-none focus:border-brand focus:ring-2 focus:ring-brand text-xs font-medium text-ink transition-colors cursor-pointer">
                    <svg class="w-3.5 h-3.5" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                        <path d="M9 15L3 9m0 0l6-6M3 9h12a6 6 0 010 12h-3" />
                    </svg>
                </button>
                <button type="button"
                        @click="rotateRight()"
                        title="{{ __('common.cropper_rotate_right') }}"
                        aria-label="{{ __('common.cropper_rotate_right') }}"
                        class="inline-flex items-center gap-1 px-2.5 py-1.5 rounded-xl border border-line bg-surface hover:bg-surface-muted focus:outline-none focus:border-brand focus:ring-2 focus:ring-brand text-xs font-medium text-ink transition-colors cursor-pointer">
                    <svg class="w-3.5 h-3.5" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                        <path d="M15 15l6-6m0 0l-6-6m6 6H9a6 6 0 000 12h3" />
                    </svg>
                </button>
                <button type="button"
                        @click="resetCrop()"
                        title="{{ __('common.cropper_reset') }}"
                        class="inline-flex items-center px-2.5 py-1.5 rounded-xl border border-line bg-surface hover:bg-surface-muted focus:outline-none focus:border-brand focus:ring-2 focus:ring-brand text-xs font-medium text-ink-muted hover:text-ink transition-colors cursor-pointer">
                    {{ __('common.cropper_reset') }}
                </button>
            </div>

            @if ($allowRatioToggle)
                <div class="flex items-center gap-1">
                    <button type="button"
                            @click="setAspectRatio('free')"
                            :class="activeRatio === 'free' ? 'bg-brand text-[var(--color-brand-fg,#ffffff)] border-brand' : 'bg-surface hover:bg-surface-muted text-ink border-line'"
                            class="px-2.5 py-1 rounded-lg border text-2xs font-semibold focus:outline-none focus:ring-2 focus:ring-brand transition-colors cursor-pointer">
                        {{ __('common.cropper_ratio_free') }}
                    </button>
                    <button type="button"
                            @click="setAspectRatio('1')"
                            :class="activeRatio === '1' ? 'bg-brand text-[var(--color-brand-fg,#ffffff)] border-brand' : 'bg-surface hover:bg-surface-muted text-ink border-line'"
                            class="px-2.5 py-1 rounded-lg border text-2xs font-semibold focus:outline-none focus:ring-2 focus:ring-brand transition-colors cursor-pointer">
                        {{ __('common.cropper_ratio_square') }}
                    </button>
                    <button type="button"
                            @click="setAspectRatio('16:9')"
                            :class="activeRatio === '16:9' ? 'bg-brand text-[var(--color-brand-fg,#ffffff)] border-brand' : 'bg-surface hover:bg-surface-muted text-ink border-line'"
                            class="px-2.5 py-1 rounded-lg border text-2xs font-semibold focus:outline-none focus:ring-2 focus:ring-brand transition-colors cursor-pointer">
                        {{ __('common.cropper_ratio_wide') }}
                    </button>
                </div>
            @endif
        </div>

        <div class="border-t border-line pt-3.5 flex items-center justify-end gap-2">
            <button type="button"
                    @click="closeModal()"
                    class="px-4 py-2 rounded-xl border border-line bg-surface hover:bg-surface-muted focus:outline-none focus:ring-2 focus:ring-brand text-ink text-xs font-semibold transition-colors cursor-pointer">
                {{ __('common.cancel') }}
            </button>
            <button type="button"
                    @click="confirmCrop()"
                    :disabled="processing || !imageSrc"
                    class="px-4 py-2 rounded-xl bg-brand text-[var(--color-brand-fg,#ffffff)] text-xs font-semibold shadow-sm hover:opacity-95 focus:outline-none focus:ring-2 focus:ring-brand disabled:opacity-50 transition-all cursor-pointer">
                <span x-text="processing ? '...' : '{{ __('common.cropper_btn_save') }}'"></span>
            </button>
        </div>
    </div>
</dialog>
