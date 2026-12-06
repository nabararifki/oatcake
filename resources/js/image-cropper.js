import Cropper from 'cropperjs';
import 'cropperjs/dist/cropper.css';

export function registerImageCropper(Alpine) {
    Alpine.data('imageCropperModal', (config) => ({
        open: false,
        imageSrc: '',
        cropper: null,
        errorMessage: '',
        processing: false,
        activeRatio: config.aspectRatio ?? '1',
        sourceMime: 'image/jpeg',
        _fileInputHandler: null,
        _fileInputEls: [],
        _initTimer: null,
        _resizeTimer: null,

        init() {
            const candidateIds = [config.inputId, config.cameraInputId].filter(Boolean);
            this._fileInputEls = candidateIds
                .map((id) => document.getElementById(id))
                .filter((el, idx, arr) => el !== null && arr.indexOf(el) === idx);

            if (this._fileInputEls.length === 0) {
                return;
            }

            this._fileInputHandler = (event) => {
                const targetEl = event.target;
                const file = targetEl.files && targetEl.files[0];
                if (!file) {
                    return;
                }

                this.errorMessage = '';

                if (!file.type || !file.type.startsWith('image/')) {
                    this.errorMessage = config.i18n?.invalidFile || 'Format berkas harus berupa gambar.';
                    this.resetFileInputs();
                    return;
                }

                this.sourceMime = file.type || 'image/jpeg';

                const reader = new FileReader();
                reader.onload = () => {
                    this.imageSrc = typeof reader.result === 'string' ? reader.result : '';
                    if (!this.imageSrc) {
                        this.errorMessage = config.i18n?.processError || 'Gagal membaca berkas gambar.';
                        this.resetFileInputs();
                        return;
                    }

                    if (this.$refs.dialog && typeof this.$refs.dialog.showModal === 'function' && !this.$refs.dialog.open) {
                        this.$refs.dialog.showModal();
                    }
                    this.open = true;

                    // Tunda inisialisasi Cropper.js hingga modal & gambar selesai dirender tanpa display:none
                    this.$nextTick(() => {
                        const imgEl = this.$refs.cropperImage;
                        if (!imgEl) {
                            return;
                        }

                        if (imgEl.getAttribute('src') !== this.imageSrc) {
                            imgEl.src = this.imageSrc;
                        }

                        const scheduleBoot = () => {
                            clearTimeout(this._initTimer);
                            this._initTimer = setTimeout(() => {
                                if (!this.open || !this.$refs.dialog || !this.$refs.dialog.open) {
                                    return;
                                }
                                if (imgEl.offsetParent === null || getComputedStyle(imgEl).display === 'none') {
                                    return;
                                }
                                this.initCropper();
                            }, 150);
                        };

                        if (imgEl.complete && imgEl.naturalWidth > 0) {
                            scheduleBoot();
                        } else {
                            imgEl.addEventListener('load', scheduleBoot, { once: true });
                        }
                    });
                };
                reader.onerror = () => {
                    this.errorMessage = config.i18n?.processError || 'Gagal membaca berkas gambar.';
                    this.resetFileInputs();
                };
                reader.readAsDataURL(file);
            };

            this._fileInputEls.forEach((el) => {
                el.addEventListener('change', this._fileInputHandler);
            });
        },

        resetFileInputs() {
            this._fileInputEls.forEach((el) => {
                el.value = '';
            });
        },

        resolveNumericRatio(mode) {
            if (mode === '1' || mode === 1) return 1;
            if (mode === '16:9') return 16 / 9;
            if (mode === 'free') return NaN;
            const parsed = Number(mode);
            return Number.isFinite(parsed) && parsed > 0 ? parsed : NaN;
        },

        initCropper() {
            this.destroyCropperInstance();
            const imgEl = this.$refs.cropperImage;
            if (!imgEl || !this.imageSrc) {
                return;
            }

            // Paksa layout reflow sinkron pada peramban seluler sebelum Cropper mengukur dimensi elemen
            void imgEl.offsetHeight;
            if (imgEl.parentElement) {
                void imgEl.parentElement.offsetHeight;
            }

            this.cropper = new Cropper(imgEl, {
                aspectRatio: this.resolveNumericRatio(this.activeRatio),
                viewMode: 1,
                dragMode: 'move',
                autoCropArea: 0.9,
                responsive: true,
                background: false,
                checkCrossOrigin: false,
                checkOrientation: true,
                ready: () => {
                    window.dispatchEvent(new Event('resize'));
                },
            });

            this._resizeTimer = setTimeout(() => {
                if (this.cropper && this.open) {
                    window.dispatchEvent(new Event('resize'));
                }
            }, 100);
        },

        setAspectRatio(mode) {
            this.activeRatio = mode;
            if (this.cropper) {
                this.cropper.setAspectRatio(this.resolveNumericRatio(mode));
            }
        },

        zoomIn() {
            if (this.cropper) {
                this.cropper.zoom(0.1);
            }
        },

        zoomOut() {
            if (this.cropper) {
                this.cropper.zoom(-0.1);
            }
        },

        rotateLeft() {
            if (this.cropper) {
                this.cropper.rotate(-90);
            }
        },

        rotateRight() {
            if (this.cropper) {
                this.cropper.rotate(90);
            }
        },

        resetCrop() {
            if (this.cropper) {
                this.cropper.reset();
            }
        },

        destroyCropperInstance() {
            clearTimeout(this._initTimer);
            this._initTimer = null;
            clearTimeout(this._resizeTimer);
            this._resizeTimer = null;

            if (this.cropper) {
                try {
                    this.cropper.destroy();
                } catch (e) {}
                this.cropper = null;
            }
        },

        handleModalClose(clearFileInput = true) {
            this.destroyCropperInstance();
            this.open = false;
            this.imageSrc = '';
            this.errorMessage = '';
            this.processing = false;
            if (clearFileInput) {
                this.resetFileInputs();
            }
        },

        closeModal() {
            if (this.$refs.dialog && this.$refs.dialog.open) {
                this.$refs.dialog.close();
            } else {
                this.handleModalClose(true);
            }
        },

        confirmCrop() {
            if (!this.cropper || this.processing) {
                return;
            }

            this.processing = true;
            this.errorMessage = '';

            try {
                const usePng = Boolean(config.forcePng) || (Boolean(config.preservePng) && this.sourceMime === 'image/png');
                const isSquare = this.resolveNumericRatio(this.activeRatio) === 1;
                const canvasOptions = isSquare
                    ? {
                          width: 512,
                          height: 512,
                          maxWidth: 512,
                          maxHeight: 512,
                          fillColor: usePng ? undefined : '#ffffff',
                          imageSmoothingEnabled: true,
                          imageSmoothingQuality: 'high',
                      }
                    : {
                          maxWidth: 512,
                          maxHeight: 512,
                          fillColor: usePng ? undefined : '#ffffff',
                          imageSmoothingEnabled: true,
                          imageSmoothingQuality: 'high',
                      };

                const canvas = this.cropper.getCroppedCanvas(canvasOptions);

                if (!canvas) {
                    throw new Error('Failed to generate cropped canvas.');
                }

                const dataUrl = usePng
                    ? canvas.toDataURL('image/png')
                    : canvas.toDataURL('image/jpeg', 0.9);

                const hiddenEl = document.getElementById(config.hiddenInputId);
                if (hiddenEl) {
                    hiddenEl.value = dataUrl;
                }

                if (config.previewId) {
                    const previewEl = document.getElementById(config.previewId);
                    if (previewEl && previewEl.tagName === 'IMG') {
                        previewEl.src = dataUrl;
                        previewEl.classList.remove('hidden');
                    }
                }

                this.resetFileInputs();
                this.destroyCropperInstance();
                this.open = false;
                if (this.$refs.dialog && this.$refs.dialog.open) {
                    this.$refs.dialog.close();
                }

                const formEl = document.getElementById(config.formId);
                if (formEl) {
                    if (typeof formEl.requestSubmit === 'function') {
                        formEl.requestSubmit();
                    } else {
                        formEl.submit();
                    }
                }
            } catch (err) {
                console.error('[OATCAKE Cropper] Failed to export cropped image:', err);
                this.errorMessage = config.i18n?.processError || 'Gagal memproses gambar hasil pemotongan.';
                this.processing = false;
            }
        },
    }));
}
