<dialog
    x-ref="dialog"
    x-data="{
        open: false,
        url: '',
        downloadUrl: '',
        filename: '',
        extension: '',
        title: '',
        get isImage() {
            return ['png', 'jpg', 'jpeg', 'webp'].includes(this.extension);
        },
        get isPdf() {
            return this.extension === 'pdf';
        },
        resolveExtension(ext, fname, urlStr) {
            const direct = (ext || '').trim().toLowerCase().replace(/^\./, '');
            if (direct) {
                return direct;
            }
            const source = ((fname || urlStr || '').split('?')[0] || '').trim().toLowerCase();
            const dotIdx = source.lastIndexOf('.');
            return dotIdx !== -1 ? source.slice(dotIdx + 1) : '';
        },
        openModal(detail = {}) {
            this.url = detail.url || '';
            this.downloadUrl = detail.downloadUrl || detail.url || '';
            this.filename = detail.filename || '';
            this.title = detail.title || '{{ __('leave.modal_attachment_title') }}';
            this.extension = this.resolveExtension(detail.extension, this.filename, this.url);
            if (this.$refs.dialog && typeof this.$refs.dialog.showModal === 'function' && !this.$refs.dialog.open) {
                this.$refs.dialog.showModal();
            }
            this.open = true;
        },
        closeModal() {
            this.open = false;
            this.url = '';
            this.downloadUrl = '';
            this.filename = '';
            this.extension = '';
            if (this.$refs.dialog && this.$refs.dialog.open) {
                this.$refs.dialog.close();
            }
        }
    }"
    @open-attachment-modal.window="openModal($event.detail || {})"
    @close="open = false; url = ''; downloadUrl = '';"
    @click="if ($event.target === $el) closeModal()"
    role="dialog"
    aria-modal="true"
    aria-labelledby="attachment-preview-modal-title"
    class="o-modal z-modal m-3 sm:m-auto w-[calc(100%-1.5rem)] sm:w-full sm:max-w-4xl max-h-[92vh] p-0 bg-transparent border-0 outline-none backdrop:bg-zinc-950/60 backdrop:backdrop-blur-[2px]"
>
    <div class="w-full max-h-[92vh] bg-surface-raised text-ink border border-line-strong rounded-2xl sm:rounded-3xl shadow-xl p-5 flex flex-col gap-4 overflow-hidden">
        <div class="flex items-center justify-between gap-4 border-b border-line pb-3">
            <div class="min-w-0">
                <h2 id="attachment-preview-modal-title" class="text-base sm:text-lg font-semibold text-ink truncate" x-text="title || '{{ __('leave.modal_attachment_title') }}'"></h2>
                <p x-show="filename" x-text="filename" class="text-2xs font-mono text-ink-muted truncate mt-0.5"></p>
            </div>
            <button
                type="button"
                @click="closeModal()"
                aria-label="{{ __('common.cancel') }}"
                title="{{ __('common.cancel') }}"
                class="inline-flex items-center justify-center rounded-lg p-1.5 text-ink-muted hover:bg-surface-muted hover:text-ink focus:outline-none focus:ring-2 focus:ring-brand transition-colors cursor-pointer shrink-0"
            >
                <svg class="h-4 w-4" xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24" stroke-width="2" stroke="currentColor" aria-hidden="true">
                    <path stroke-linecap="round" stroke-linejoin="round" d="M6 18 18 6M6 6l12 12" />
                </svg>
            </button>
        </div>

        <div class="flex-1 min-h-0 overflow-y-auto rounded-xl border border-line bg-surface-muted/40 p-3 flex items-center justify-center">
            <template x-if="open && url && isImage">
                <img :src="url"
                     :alt="filename || title"
                     class="max-w-full h-auto max-h-[70vh] mx-auto rounded-xl border border-line object-contain" />
            </template>

            <template x-if="open && url && isPdf">
                <iframe :src="url"
                        :title="filename || title"
                        class="w-full h-[70vh] rounded-xl border border-line bg-surface-muted"></iframe>
            </template>

            <template x-if="open && url && !isImage && !isPdf">
                <div class="py-10 px-4 text-center space-y-2">
                    <p class="text-sm font-medium text-ink">{{ __('leave.attachment_preview_unavailable') }}</p>
                    <p class="text-xs font-mono text-ink-muted" x-text="filename"></p>
                </div>
            </template>
        </div>

        <div class="border-t border-line pt-3.5 flex flex-wrap items-center justify-between gap-2">
            <a :href="downloadUrl || url"
               :download="filename || 'attachment'"
               class="inline-flex items-center gap-2 px-4 py-2 rounded-xl bg-brand text-[var(--color-brand-fg,#ffffff)] text-xs font-semibold shadow-sm hover:opacity-95 focus:outline-none focus:ring-2 focus:ring-brand transition">
                <svg class="w-4 h-4 shrink-0" xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24" stroke-width="2" stroke="currentColor" aria-hidden="true">
                    <path stroke-linecap="round" stroke-linejoin="round" d="M3 16.5v2.25A2.25 2.25 0 0 0 5.25 21h13.5A2.25 2.25 0 0 0 21 18.75V16.5M16.5 12 12 16.5m0 0L7.5 12m4.5 4.5V3" />
                </svg>
                <span>{{ __('leave.btn_download_attachment') }}</span>
            </a>

            <button type="button"
                    @click="closeModal()"
                    class="px-4 py-2 rounded-xl border border-line bg-surface hover:bg-surface-muted focus:outline-none focus:ring-2 focus:ring-brand text-ink text-xs font-semibold transition-colors cursor-pointer">
                {{ __('common.cancel') }}
            </button>
        </div>
    </div>
</dialog>
