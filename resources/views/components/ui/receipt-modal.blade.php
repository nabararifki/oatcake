<dialog
    x-ref="dialog"
    x-data="{
        open: false,
        receiptUrl: '',
        title: '',
        refNo: '',
        openModal(detail = {}) {
            this.receiptUrl = detail.url || '';
            this.title = detail.title || '{{ __('leave.modal_receipt_title') }}';
            this.refNo = detail.refNo || '';
            if (this.$refs.dialog && typeof this.$refs.dialog.showModal === 'function' && !this.$refs.dialog.open) {
                this.$refs.dialog.showModal();
            }
            this.open = true;
        },
        closeModal() {
            this.open = false;
            this.receiptUrl = '';
            this.refNo = '';
            if (this.$refs.dialog && this.$refs.dialog.open) {
                this.$refs.dialog.close();
            }
        },
        printReceipt() {
            const iframe = document.getElementById('receipt-iframe');
            if (iframe && iframe.contentWindow) {
                iframe.contentWindow.focus();
                iframe.contentWindow.print();
            }
        }
    }"
    @open-receipt-modal.window="openModal($event.detail || {})"
    @close="open = false; receiptUrl = ''; refNo = '';"
    @click="if ($event.target === $el) closeModal()"
    role="dialog"
    aria-modal="true"
    aria-labelledby="receipt-preview-modal-title"
    class="o-modal z-modal m-3 sm:m-auto w-[calc(100%-1.5rem)] sm:w-full sm:max-w-5xl max-h-[92vh] p-0 bg-transparent border-0 outline-none backdrop:bg-zinc-950/60 backdrop:backdrop-blur-[2px]"
>
    <div class="w-full max-h-[92vh] bg-surface-raised text-ink border border-line-strong rounded-2xl sm:rounded-3xl shadow-xl p-5 flex flex-col gap-4 overflow-hidden">
        <div class="flex items-center justify-between gap-4 border-b border-line pb-3">
            <div class="min-w-0 flex items-center gap-2.5">
                <h2 id="receipt-preview-modal-title" class="text-base sm:text-lg font-semibold text-ink truncate" x-text="title || '{{ __('leave.modal_receipt_title') }}'"></h2>
                <span x-show="refNo" x-text="refNo" class="inline-flex items-center rounded-md bg-brand/10 px-2 py-0.5 text-2xs font-mono font-semibold text-brand"></span>
            </div>
            <button
                type="button"
                @click="closeModal()"
                aria-label="{{ __('leave.print_btn_close') }}"
                title="{{ __('leave.print_btn_close') }}"
                class="inline-flex items-center justify-center rounded-lg p-1.5 text-ink-muted hover:bg-surface-muted hover:text-ink focus:outline-none focus:ring-2 focus:ring-brand transition-colors cursor-pointer shrink-0"
            >
                <svg class="h-4 w-4" xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24" stroke-width="2" stroke="currentColor" aria-hidden="true">
                    <path stroke-linecap="round" stroke-linejoin="round" d="M6 18 18 6M6 6l12 12" />
                </svg>
            </button>
        </div>

        <div class="flex-1 min-h-0 overflow-hidden rounded-xl border border-line bg-white">
            <template x-if="open && receiptUrl">
                <iframe
                    id="receipt-iframe"
                    x-ref="iframe"
                    x-bind:src="receiptUrl"
                    :title="title || '{{ __('leave.modal_receipt_title') }}'"
                    class="w-full h-[70vh] bg-white border-0"
                ></iframe>
            </template>
        </div>

        <div class="border-t border-line pt-3.5 flex flex-col sm:flex-row sm:items-center sm:justify-between gap-3">
            <p class="text-2xs text-ink-muted">{{ __('leave.receipt_pdf_hint') }}</p>

            <div class="flex flex-wrap items-center justify-end gap-2 shrink-0">
                <button type="button"
                        @click="printReceipt()"
                        title="{{ __('leave.receipt_pdf_hint') }}"
                        class="inline-flex items-center gap-2 px-4 py-2 rounded-xl border border-line bg-surface-muted hover:bg-surface text-ink text-xs font-semibold focus:outline-none focus:ring-2 focus:ring-brand transition cursor-pointer">
                    <svg class="w-4 h-4 shrink-0 text-ink-muted" xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24" stroke-width="2" stroke="currentColor" aria-hidden="true">
                        <path stroke-linecap="round" stroke-linejoin="round" d="M3 16.5v2.25A2.25 2.25 0 0 0 5.25 21h13.5A2.25 2.25 0 0 0 21 18.75V16.5M16.5 12 12 16.5m0 0L7.5 12m4.5 4.5V3" />
                    </svg>
                    <span>{{ __('leave.btn_save_as_pdf') }}</span>
                </button>

                <button type="button"
                        @click="printReceipt()"
                        class="inline-flex items-center gap-2 px-4 py-2 rounded-xl bg-brand text-[var(--color-brand-fg,#ffffff)] text-xs font-semibold shadow-sm hover:opacity-95 focus:outline-none focus:ring-2 focus:ring-brand transition cursor-pointer">
                    <svg class="w-4 h-4 shrink-0" xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24" stroke-width="2" stroke="currentColor" aria-hidden="true">
                        <path stroke-linecap="round" stroke-linejoin="round" d="M6.72 13.829c-.24.03-.48.062-.72.096m.72-.096a42.415 42.415 0 0 1 10.56 0m-10.56 0L6.34 18m10.94-4.171c.24.03.48.062.72.096m-.72-.096L17.66 18m0 0 .229 2.523a1.125 1.125 0 0 1-1.12 1.227H7.231c-.662 0-1.18-.568-1.12-1.227L6.34 18m11.318 0h1.091A2.25 2.25 0 0 0 21 15.75V9.456c0-1.081-.768-2.015-1.837-2.175a48.055 48.055 0 0 0-1.913-.247M6.34 18H5.25A2.25 2.25 0 0 1 3 15.75V9.456c0-1.081.768-2.015 1.837-2.175a48.041 48.041 0 0 1 1.913-.247m10.5 0a48.536 48.536 0 0 0-10.5 0m10.5 0V3.375c0-.621-.504-1.125-1.125-1.125h-8.25c-.621 0-1.125.504-1.125 1.125v3.659M18 10.5h.008v.008H18V10.5Z" />
                    </svg>
                    <span>{{ __('leave.print_btn_action') }}</span>
                </button>

                <button type="button"
                        @click="closeModal()"
                        class="px-4 py-2 rounded-xl border border-line bg-surface hover:bg-surface-muted focus:outline-none focus:ring-2 focus:ring-brand text-ink text-xs font-semibold transition-colors cursor-pointer">
                    {{ __('leave.print_btn_close') }}
                </button>
            </div>
        </div>
    </div>
</dialog>
