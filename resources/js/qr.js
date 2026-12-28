let qrCodeModulePromise = null;

async function loadQrCode() {
    if (!qrCodeModulePromise) {
        qrCodeModulePromise = import('qrcode').then((mod) => mod.default ?? mod);
    }
    return qrCodeModulePromise;
}

async function renderQrDataUrl(payload) {
    if (!payload || String(payload).trim().length === 0) {
        return '';
    }

    const QRCode = await loadQrCode();

    return QRCode.toDataURL(String(payload), {
        width: 512,
        margin: 4,
        errorCorrectionLevel: 'M',
        color: {
            dark: '#000000',
            light: '#ffffff',
        },
    });
}

export function registerQrComponents(Alpine) {
    Alpine.data('dashboardQrModal', (config = {}) => ({
        showUrl: config.showUrl || '/dashboard/qr',
        customUrl: config.customUrl || '/dashboard/qr/custom',
        csrfToken: document.querySelector('meta[name="csrf-token"]')?.getAttribute('content') || '',
        i18n: config.i18n || {},

        loading: false,
        saving: false,
        error: '',
        feedback: '',
        feedbackSuccess: false,

        defaultPayload: '',
        customInput: '',
        resolvedPayload: '',
        isCustom: false,
        isConfigured: false,
        allowUserCustom: false,
        downloadFilename: 'qr-user.png',
        qrDataUrl: '',

        async openAndLoad() {
            this.error = '';
            this.feedback = '';
            this.feedbackSuccess = false;
            this.loading = true;
            this.$dispatch('open-modal', 'dashboard-qr-modal');

            try {
                const response = await fetch(this.showUrl, {
                    method: 'GET',
                    headers: {
                        'Accept': 'application/json',
                        'X-Requested-With': 'XMLHttpRequest',
                    },
                    credentials: 'same-origin',
                });

                if (!response.ok) {
                    const data = await response.json().catch(() => ({}));
                    this.error = data.message || this.i18n.loadFailed || 'Failed to load QR.';
                    this.qrDataUrl = '';
                    this.isConfigured = false;
                    return;
                }

                const data = await response.json();
                await this.applyPayloadState(data);
            } catch (err) {
                this.error = this.i18n.loadFailed || 'Failed to load QR.';
                this.qrDataUrl = '';
                this.isConfigured = false;
            } finally {
                this.loading = false;
            }
        },

        async applyPayloadState(data) {
            this.defaultPayload = String(data.default_payload ?? '');
            this.customInput = data.custom_qr_value !== null && data.custom_qr_value !== undefined
                ? String(data.custom_qr_value)
                : '';
            this.resolvedPayload = String(data.resolved_payload ?? '');
            this.isCustom = Boolean(data.is_custom);
            this.isConfigured = Boolean(data.is_configured) && this.resolvedPayload.trim() !== '';
            this.allowUserCustom = Boolean(data.allow_user_custom);
            this.downloadFilename = String(data.download_filename || 'qr-user.png');

            if (this.isConfigured) {
                try {
                    this.qrDataUrl = await renderQrDataUrl(this.resolvedPayload);
                } catch (err) {
                    this.qrDataUrl = '';
                    this.isConfigured = false;
                    this.error = this.i18n.renderFailed || this.i18n.loadFailed || 'Failed to render QR.';
                }
            } else {
                this.qrDataUrl = '';
            }
        },

        downloadQr() {
            if (!this.isConfigured || !this.qrDataUrl) {
                return;
            }

            const link = document.createElement('a');
            link.href = this.qrDataUrl;
            link.download = this.downloadFilename || 'qr-user.png';
            document.body.appendChild(link);
            link.click();
            link.remove();
        },

        async saveCustomQr(valueOverride = null) {
            if (this.saving || !this.allowUserCustom) {
                return;
            }

            this.saving = true;
            this.error = '';
            this.feedback = '';
            this.feedbackSuccess = false;

            const payloadValue = valueOverride !== null ? valueOverride : this.customInput;

            try {
                const response = await fetch(this.customUrl, {
                    method: 'PUT',
                    headers: {
                        'Accept': 'application/json',
                        'Content-Type': 'application/json',
                        'X-Requested-With': 'XMLHttpRequest',
                        'X-CSRF-TOKEN': this.csrfToken,
                    },
                    credentials: 'same-origin',
                    body: JSON.stringify({
                        custom_qr_value: payloadValue,
                    }),
                });

                const data = await response.json().catch(() => ({}));

                if (!response.ok) {
                    let message = this.i18n.saveFailed || 'Failed to save custom QR.';
                    if (data && data.errors) {
                        const firstKey = Object.keys(data.errors)[0];
                        if (firstKey && Array.isArray(data.errors[firstKey]) && data.errors[firstKey][0]) {
                            message = data.errors[firstKey][0];
                        }
                    } else if (data && data.message) {
                        message = data.message;
                    }
                    this.feedbackSuccess = false;
                    this.feedback = message;
                    return;
                }

                await this.applyPayloadState(data);
                this.feedbackSuccess = true;
                this.feedback = data.message || '';
            } catch (err) {
                this.feedbackSuccess = false;
                this.feedback = this.i18n.saveFailed || 'Failed to save custom QR.';
            } finally {
                this.saving = false;
            }
        },

        async resetCustomQr() {
            await this.saveCustomQr('');
        },
    }));

    Alpine.data('companyQrSettings', (config = {}) => ({
        updateUrl: config.updateUrl || '/settings/company/qr',
        csrfToken: document.querySelector('meta[name="csrf-token"]')?.getAttribute('content') || '',
        qrEnabled: Boolean(config.qrEnabled),
        qrAllowUserCustom: Boolean(config.qrAllowUserCustom),
        fields: Array.isArray(config.fields)
            ? config.fields.map((f, idx) => {
                const rawIds = Array.isArray(f.tag_ids)
                    ? f.tag_ids
                    : (f.tag_id !== null && f.tag_id !== undefined && f.tag_id !== '' ? [f.tag_id] : []);
                const tagIds = [];
                const seen = new Set();
                for (const id of rawIds) {
                    const num = parseInt(id, 10);
                    if (!Number.isNaN(num) && num > 0) {
                        const key = String(num);
                        if (!seen.has(key)) {
                            seen.add(key);
                            tagIds.push(key);
                        }
                    }
                }

                return {
                    _uid: `qr_${Date.now()}_${idx}_${Math.random().toString(36).slice(2, 7)}`,
                    type: f.type || 'name',
                    value: typeof f.value === 'string' ? f.value : '',
                    tag_ids: tagIds,
                    default_value: typeof f.default_value === 'string' ? f.default_value : '',
                    max_length: f.max_length !== null && f.max_length !== undefined && f.max_length !== '' ? String(f.max_length) : '',
                    length_mode: f.length_mode === 'pad_right' ? 'pad_right' : 'fit',
                };
            })
            : [],
        availableTags: Array.isArray(config.availableTags) ? config.availableTags : [],
        sampleProfile: config.sampleProfile || {
            name: '',
            department_code: '',
            email: '',
            username: '',
            phone_number: '',
            join_date: '',
            tag_codes_by_id: {},
        },
        i18n: config.i18n || {},

        saving: false,
        feedback: '',
        feedbackSuccess: false,
        validationErrors: [],
        previewDataUrl: '',
        previewError: '',
        _previewSeq: 0,

        init() {
            this.refreshPreviewQr();
            this.$watch('fields', () => this.refreshPreviewQr(), { deep: true });
            this.$watch('qrEnabled', () => this.refreshPreviewQr());
        },

        addField(type = 'name') {
            this.fields.push({
                _uid: `qr_${Date.now()}_${Math.random().toString(36).slice(2, 8)}`,
                type,
                value: '',
                tag_ids: [],
                default_value: '',
                max_length: '',
                length_mode: 'fit',
            });
        },

        handleTypeChange(field) {
            if (!field) return;
            if (field.type === 'static_string') {
                field.max_length = '';
                field.length_mode = 'fit';
                field.tag_ids = [];
                return;
            }
            if (field.type !== 'tag') {
                field.tag_ids = [];
            } else if (!Array.isArray(field.tag_ids)) {
                field.tag_ids = [];
            }
        },

        availableTagsForField(field) {
            const selected = new Set(Array.isArray(field?.tag_ids) ? field.tag_ids.map(String) : []);
            return this.availableTags.filter((t) => !selected.has(String(t.id)));
        },

        addTagToField(field, tagId, selectEl = null) {
            if (!field) return;
            if (!Array.isArray(field.tag_ids)) {
                field.tag_ids = [];
            }
            const key = String(tagId || '').trim();
            if (key !== '' && !field.tag_ids.includes(key)) {
                field.tag_ids.push(key);
            }
            if (selectEl) {
                selectEl.value = '';
            }
        },

        removeTagFromField(field, tagIdx) {
            if (!field || !Array.isArray(field.tag_ids)) return;
            if (tagIdx >= 0 && tagIdx < field.tag_ids.length) {
                field.tag_ids.splice(tagIdx, 1);
            }
        },

        moveTagInField(field, fromIdx, toIdx) {
            if (!field || !Array.isArray(field.tag_ids)) return;
            if (fromIdx < 0 || toIdx < 0 || fromIdx >= field.tag_ids.length || toIdx >= field.tag_ids.length || fromIdx === toIdx) {
                return;
            }
            const copy = [...field.tag_ids];
            const temp = copy[fromIdx];
            copy[fromIdx] = copy[toIdx];
            copy[toIdx] = temp;
            field.tag_ids = copy;
        },

        getTagDisplay(tagId) {
            const tag = this.availableTags.find((t) => String(t.id) === String(tagId));
            return tag ? `${tag.code} — ${tag.name}` : `#${tagId}`;
        },

        isTagIdOrphan(tagId) {
            if (tagId === '' || tagId === null || tagId === undefined) {
                return false;
            }
            return !this.availableTags.some((t) => String(t.id) === String(tagId));
        },

        applyLengthConstraint(rawVal, maxLengthRaw, lengthMode) {
            const value = typeof rawVal === 'string' ? rawVal : '';
            if (value === '') {
                return '';
            }

            const parsedMax = maxLengthRaw !== '' && maxLengthRaw !== null && maxLengthRaw !== undefined
                ? parseInt(maxLengthRaw, 10)
                : NaN;

            if (Number.isNaN(parsedMax) || parsedMax < 1) {
                return value;
            }

            const chars = [...value];
            if (chars.length > parsedMax) {
                return chars.slice(0, parsedMax).join('');
            }

            if (lengthMode === 'pad_right' && chars.length < parsedMax) {
                return value + ' '.repeat(parsedMax - chars.length);
            }

            return value;
        },

        removeField(index) {
            if (index >= 0 && index < this.fields.length) {
                this.fields.splice(index, 1);
            }
        },

        moveFieldUp(index) {
            if (index <= 0 || index >= this.fields.length) return;
            const copy = [...this.fields];
            const temp = copy[index - 1];
            copy[index - 1] = copy[index];
            copy[index] = temp;
            this.fields = copy;
        },

        moveFieldDown(index) {
            if (index < 0 || index >= this.fields.length - 1) return;
            const copy = [...this.fields];
            const temp = copy[index + 1];
            copy[index + 1] = copy[index];
            copy[index] = temp;
            this.fields = copy;
        },

        get previewPayload() {
            const profile = this.sampleProfile || {};
            const tagMap = profile.tag_codes_by_id || {};
            let output = '';

            for (const field of this.fields) {
                if (!field) continue;
                const def = typeof field.default_value === 'string' ? field.default_value : '';
                if (field.type === 'static_string') {
                    output += typeof field.value === 'string' ? field.value : '';
                    continue;
                }

                let rawSegment = '';
                switch (field.type) {
                    case 'name':
                        rawSegment = profile.name ? profile.name : def;
                        break;
                    case 'department_code':
                        rawSegment = profile.department_code ? profile.department_code : def;
                        break;
                    case 'email':
                        rawSegment = profile.email ? profile.email : def;
                        break;
                    case 'username':
                        rawSegment = profile.username ? profile.username : def;
                        break;
                    case 'phone_number':
                        rawSegment = profile.phone_number ? profile.phone_number : def;
                        break;
                    case 'join_date':
                        rawSegment = profile.join_date ? profile.join_date : def;
                        break;
                    case 'tag': {
                        const orderedIds = Array.isArray(field.tag_ids) ? field.tag_ids : [];
                        let matchedCode = null;
                        for (const tid of orderedIds) {
                            const key = String(tid);
                            if (Object.prototype.hasOwnProperty.call(tagMap, key)) {
                                matchedCode = tagMap[key];
                                break;
                            }
                        }
                        rawSegment = matchedCode !== null ? matchedCode : def;
                        break;
                    }
                    default:
                        rawSegment = '';
                        break;
                }

                output += this.applyLengthConstraint(rawSegment, field.max_length, field.length_mode);
            }

            return output;
        },

        get previewCharCount() {
            return [...this.previewPayload].length;
        },

        get hasConfiguredPreview() {
            return this.previewPayload.trim().length > 0;
        },

        isOrphanTag(field) {
            if (!field || field.type !== 'tag' || !Array.isArray(field.tag_ids)) {
                return false;
            }
            return field.tag_ids.some((id) => this.isTagIdOrphan(id));
        },

        async refreshPreviewQr() {
            const seq = ++this._previewSeq;
            const payload = this.previewPayload;
            if (!this.hasConfiguredPreview) {
                this.previewDataUrl = '';
                this.previewError = '';
                return;
            }

            try {
                const url = await renderQrDataUrl(payload);
                if (seq === this._previewSeq) {
                    this.previewDataUrl = url;
                    this.previewError = '';
                }
            } catch (err) {
                if (seq === this._previewSeq) {
                    this.previewDataUrl = '';
                    this.previewError = this.i18n.previewFailed || 'Failed to render QR preview.';
                }
            }
        },

        async saveQrSettings() {
            if (this.saving) return;
            this.saving = true;
            this.feedback = '';
            this.feedbackSuccess = false;
            this.validationErrors = [];

            const payloadFields = this.fields.map((f) => {
                if (f.type === 'static_string') {
                    return {
                        type: 'static_string',
                        value: typeof f.value === 'string' ? f.value : '',
                    };
                }
                const maxLen = f.max_length !== '' && f.max_length !== null && f.max_length !== undefined
                    ? Number(f.max_length)
                    : null;
                const lengthMode = f.length_mode === 'pad_right' ? 'pad_right' : 'fit';
                if (f.type === 'tag') {
                    const orderedTagIds = Array.isArray(f.tag_ids)
                        ? f.tag_ids.map((id) => Number(id)).filter((n) => Number.isInteger(n) && n > 0)
                        : [];
                    return {
                        type: 'tag',
                        tag_ids: orderedTagIds,
                        default_value: typeof f.default_value === 'string' ? f.default_value : '',
                        max_length: maxLen,
                        length_mode: lengthMode,
                    };
                }
                return {
                    type: f.type,
                    default_value: typeof f.default_value === 'string' ? f.default_value : '',
                    max_length: maxLen,
                    length_mode: lengthMode,
                };
            });

            try {
                const response = await fetch(this.updateUrl, {
                    method: 'PUT',
                    headers: {
                        'Accept': 'application/json',
                        'Content-Type': 'application/json',
                        'X-Requested-With': 'XMLHttpRequest',
                        'X-CSRF-TOKEN': this.csrfToken,
                    },
                    credentials: 'same-origin',
                    body: JSON.stringify({
                        qr_enabled: this.qrEnabled,
                        qr_allow_user_custom: this.qrAllowUserCustom,
                        qr_template_fields: payloadFields,
                    }),
                });

                const data = await response.json().catch(() => ({}));

                if (!response.ok) {
                    const errs = [];
                    if (data && data.errors && typeof data.errors === 'object') {
                        for (const key of Object.keys(data.errors)) {
                            const msgs = data.errors[key];
                            if (Array.isArray(msgs)) {
                                for (const m of msgs) {
                                    if (m && !errs.includes(m)) errs.push(m);
                                }
                            }
                        }
                    }
                    this.validationErrors = errs;
                    this.feedbackSuccess = false;
                    this.feedback = errs[0] || data.message || this.i18n.saveFailed || 'Failed to save QR settings.';
                    return;
                }

                this.qrEnabled = Boolean(data.qr_enabled);
                this.qrAllowUserCustom = Boolean(data.qr_allow_user_custom);
                this.feedbackSuccess = true;
                this.feedback = data.message || this.i18n.saved || 'Saved.';
            } catch (err) {
                this.feedbackSuccess = false;
                this.feedback = this.i18n.saveFailed || 'Failed to save QR settings.';
            } finally {
                this.saving = false;
            }
        },
    }));
}
