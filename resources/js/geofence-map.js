let leafletLoadPromise = null;

/**
 * Lazy-load Leaflet JS and CSS once per page session via dynamic import.
 */
export async function loadLeaflet() {
    if (!leafletLoadPromise) {
        leafletLoadPromise = Promise.all([
            import('leaflet'),
            import('leaflet/dist/leaflet.css'),
        ]).then(([leafletMod]) => {
            const L = leafletMod.default ?? leafletMod;
            window.L = L;
            return L;
        });
    }

    return leafletLoadPromise;
}

/**
 * Create a crisp inline SVG map pin icon without relying on bundled PNG marker assets.
 */
export function createGeofencePinIcon(L, color = '#16A34A') {
    const safeColor = typeof color === 'string' && color.trim() !== '' ? color.trim() : '#16A34A';

    return L.divIcon({
        className: 'geofence-map-pin-icon',
        iconSize: [32, 42],
        iconAnchor: [16, 42],
        popupAnchor: [0, -38],
        html: `<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 32 42" width="32" height="42" aria-hidden="true" style="display:block;filter:drop-shadow(0 2px 4px rgba(0,0,0,0.35));">
            <path d="M16 1C7.716 1 1 7.716 1 16c0 10.65 13.15 23.85 14.2 24.88a1.15 1.15 0 0 0 1.6 0C17.85 39.85 31 26.65 31 16 31 7.716 24.284 1 16 1Z" fill="${safeColor}" stroke="currentColor" stroke-opacity="0.25" stroke-width="1.5"/>
            <circle cx="16" cy="15.5" r="5.5" fill="rgb(var(--c-surface, 255 255 255))" fill-opacity="0.96"/>
            <circle cx="16" cy="15.5" r="2.2" fill="${safeColor}"/>
        </svg>`,
    });
}

export function registerGeofenceMap(Alpine) {
    window.loadLeaflet = loadLeaflet;
    window.createGeofencePinIcon = createGeofencePinIcon;

    Alpine.data('companyGeofenceMap', (config = {}) => ({
        latInputId: config.latInputId || 'company-latitude',
        lngInputId: config.lngInputId || 'company-longitude',
        radiusInputId: config.radiusInputId || 'company-geofence-radius',
        defaultCenter: Array.isArray(config.defaultCenter) && config.defaultCenter.length === 2
            ? config.defaultCenter
            : [-2.548926, 118.0148634],
        defaultZoom: Number(config.defaultZoom ?? 5),
        i18n: config.i18n || {},

        mapLoaded: false,
        mapLoading: false,
        tileError: false,
        isOffline: typeof navigator !== 'undefined' ? !navigator.onLine : false,
        locating: false,
        locationMessage: '',
        locationError: false,
        lastAccuracyMeters: null,

        _L: null,
        _map: null,
        _marker: null,
        _circle: null,
        _tileLayer: null,
        _resizeObserver: null,
        _syncTimer: null,
        _isUpdatingInputsFromMap: false,
        _initialized: false,
        _destroyed: false,
        _boundListeners: [],

        init() {
            const onOnline = () => {
                this.isOffline = false;
                if (this._tileLayer && typeof this._tileLayer.redraw === 'function') {
                    this.tileError = false;
                    this._tileLayer.redraw();
                }
            };
            const onOffline = () => {
                this.isOffline = true;
            };

            window.addEventListener('online', onOnline);
            window.addEventListener('offline', onOffline);
            this._boundListeners.push([window, 'online', onOnline]);
            this._boundListeners.push([window, 'offline', onOffline]);

            const scheduleSync = () => {
                if (this._isUpdatingInputsFromMap) {
                    return;
                }
                if (this._syncTimer !== null) {
                    clearTimeout(this._syncTimer);
                }
                this._syncTimer = setTimeout(() => {
                    this._syncTimer = null;
                    this.syncFromInputs({ fitViewport: true });
                }, 180);
            };

            const immediateSync = () => {
                if (this._isUpdatingInputsFromMap) {
                    return;
                }
                if (this._syncTimer !== null) {
                    clearTimeout(this._syncTimer);
                    this._syncTimer = null;
                }
                this.syncFromInputs({ fitViewport: true });
            };

            const bindInput = (el, eventName, handler) => {
                if (!el) return;
                el.addEventListener(eventName, handler);
                this._boundListeners.push([el, eventName, handler]);
            };

            const latEl = document.getElementById(this.latInputId);
            const lngEl = document.getElementById(this.lngInputId);
            const radiusEl = document.getElementById(this.radiusInputId);
            const sliderEl = document.querySelector('[data-geofence-radius-slider]');

            bindInput(latEl, 'input', scheduleSync);
            bindInput(latEl, 'change', immediateSync);
            bindInput(lngEl, 'input', scheduleSync);
            bindInput(lngEl, 'change', immediateSync);
            bindInput(radiusEl, 'input', scheduleSync);
            bindInput(radiusEl, 'change', immediateSync);
            bindInput(sliderEl, 'input', scheduleSync);
            bindInput(sliderEl, 'change', immediateSync);

            // Watch parent Alpine form state so external updates (e.g., auto-detect button, tab switch) stay in sync.
            if (typeof this.$watch === 'function') {
                this.$watch('lat', () => scheduleSync());
                this.$watch('lng', () => scheduleSync());
                this.$watch('radius', () => scheduleSync());
                this.$watch('activeCategory', () => this.ensureVisibleAndInvalidate());
                this.$watch('searchQuery', () => this.ensureVisibleAndInvalidate());
            }

            if (typeof ResizeObserver !== 'undefined' && this.$refs?.mapCanvas) {
                this._resizeObserver = new ResizeObserver((entries) => {
                    for (const entry of entries) {
                        const rect = entry.contentRect;
                        if (rect.width > 0 && rect.height > 0) {
                            if (!this._initialized && !this.mapLoading) {
                                this.mountMap();
                            } else if (this._map) {
                                this.$nextTick(() => this.refreshMapSize());
                            }
                        }
                    }
                });
                this._resizeObserver.observe(this.$refs.mapCanvas);
            }

            this.$nextTick(() => {
                if (this.isContainerVisible()) {
                    this.mountMap();
                }
            });
        },

        isContainerVisible() {
            const el = this.$refs?.mapCanvas;
            return Boolean(el && el.offsetWidth > 0 && el.offsetHeight > 0);
        },

        ensureVisibleAndInvalidate() {
            this.$nextTick(() => {
                setTimeout(() => {
                    if (this._destroyed || !this.isContainerVisible()) {
                        return;
                    }
                    if (!this._initialized && !this.mapLoading) {
                        this.mountMap();
                    } else if (this._map) {
                        this.refreshMapSize();
                    }
                }, 40);
            });
        },

        refreshMapSize() {
            if (!this._map || this._destroyed) {
                return;
            }
            this._map.invalidateSize({ pan: false });
        },

        resolveBrandColor() {
            const computed = getComputedStyle(document.documentElement);
            const rawHex = computed.getPropertyValue('--color-brand-hex').trim()
                || computed.getPropertyValue('--primary-accent').trim();
            return rawHex || '#16A34A';
        },

        parseCoordinates() {
            const latEl = document.getElementById(this.latInputId);
            const lngEl = document.getElementById(this.lngInputId);
            const rawLat = latEl ? String(latEl.value ?? '').trim() : '';
            const rawLng = lngEl ? String(lngEl.value ?? '').trim() : '';

            if (rawLat === '' || rawLng === '') {
                return null;
            }

            const lat = Number(rawLat);
            const lng = Number(rawLng);

            if (!Number.isFinite(lat) || !Number.isFinite(lng)) {
                return null;
            }

            if (lat < -90 || lat > 90 || lng < -180 || lng > 180) {
                return null;
            }

            return { lat, lng };
        },

        isValidLatLng(lat, lng) {
            return typeof lat === 'number'
                && typeof lng === 'number'
                && Number.isFinite(lat)
                && Number.isFinite(lng)
                && lat >= -90
                && lat <= 90
                && lng >= -180
                && lng <= 180;
        },

        normalizeLatLng(lat, lng) {
            const numLat = Number(lat);
            const numLng = Number(lng);
            if (!Number.isFinite(numLat) || !Number.isFinite(numLng)) {
                return null;
            }
            const clampedLat = Math.max(-90, Math.min(90, numLat));
            let wrappedLng = ((numLng + 180) % 360 + 360) % 360 - 180;
            if (wrappedLng === -180 && numLng > 0) {
                wrappedLng = 180;
            }
            return { lat: clampedLat, lng: wrappedLng };
        },

        clampRadius(radius) {
            const num = Number(radius);
            if (!Number.isFinite(num) || num <= 0) {
                return 0;
            }
            return Math.min(100000, num);
        },

        readRadius() {
            const radiusEl = document.getElementById(this.radiusInputId);
            const rawRadius = radiusEl ? String(radiusEl.value ?? '').trim() : '';
            if (rawRadius === '') {
                return 0;
            }
            return this.clampRadius(Number(rawRadius));
        },

        async mountMap() {
            if (this._destroyed || this._initialized || this.mapLoading) {
                return;
            }

            const canvasEl = this.$refs?.mapCanvas;
            if (!canvasEl || canvasEl.offsetWidth === 0 || canvasEl.offsetHeight === 0) {
                return;
            }

            this.mapLoading = true;

            try {
                const L = await loadLeaflet();
                if (this._destroyed || !this.$refs?.mapCanvas) {
                    return;
                }

                this._L = L;
                this._map = L.map(canvasEl, {
                    zoomControl: true,
                    scrollWheelZoom: true,
                });

                this._tileLayer = L.tileLayer('https://tile.openstreetmap.org/{z}/{x}/{y}.png', {
                    maxZoom: 19,
                    attribution: '&copy; OpenStreetMap contributors',
                });

                this._tileLayer.on('tileerror', () => {
                    this.tileError = true;
                });

                this._tileLayer.on('load', () => {
                    if (typeof navigator === 'undefined' || navigator.onLine) {
                        this.tileError = false;
                    }
                });

                this._tileLayer.addTo(this._map);

                const coords = this.parseCoordinates();
                const radius = this.readRadius();

                if (coords) {
                    this.updateMapLayers(coords.lat, coords.lng, radius, { fitViewport: true });
                } else {
                    // Leave empty inputs untouched when company has no initial coordinates.
                    this._map.setView(this.defaultCenter, this.defaultZoom);
                }

                this._map.on('click', (ev) => {
                    if (!ev || !ev.latlng) return;
                    this.applyCoordinatesToInputs(ev.latlng.lat, ev.latlng.lng, { fitViewport: false });
                });

                this._initialized = true;
                this.mapLoaded = true;
                this.$nextTick(() => this.refreshMapSize());
            } catch (err) {
                this.tileError = true;
            } finally {
                this.mapLoading = false;
            }
        },

        updateMapLayers(lat, lng, radius, { fitViewport = false } = {}) {
            if (!this._map || !this._L || this._destroyed || !this.isValidLatLng(lat, lng)) {
                return;
            }

            const L = this._L;
            const brandColor = this.resolveBrandColor();
            const safeRadius = this.clampRadius(radius);

            if (!this._marker) {
                this._marker = L.marker([lat, lng], {
                    draggable: true,
                    icon: createGeofencePinIcon(L, brandColor),
                }).addTo(this._map);

                this._marker.on('dragend', () => {
                    const pos = this._marker.getLatLng();
                    if (pos) {
                        this.applyCoordinatesToInputs(pos.lat, pos.lng, { fitViewport: false });
                    }
                });
            } else {
                this._marker.setLatLng([lat, lng]);
            }

            if (!this._circle) {
                this._circle = L.circle([lat, lng], {
                    radius: safeRadius,
                    color: brandColor,
                    fillColor: brandColor,
                    fillOpacity: 0.16,
                    weight: 2,
                }).addTo(this._map);
            } else {
                this._circle.setLatLng([lat, lng]);
                this._circle.setRadius(safeRadius);
                this._circle.setStyle({
                    color: brandColor,
                    fillColor: brandColor,
                });
            }

            if (fitViewport) {
                this.centerToRadius();
            }
        },

        applyCoordinatesToInputs(lat, lng, { fitViewport = false } = {}) {
            const normalized = this.normalizeLatLng(lat, lng);
            if (!normalized) {
                return;
            }

            const latStr = normalized.lat.toFixed(7);
            const lngStr = normalized.lng.toFixed(7);

            const latEl = document.getElementById(this.latInputId);
            const lngEl = document.getElementById(this.lngInputId);

            this._isUpdatingInputsFromMap = true;
            try {
                if (latEl) {
                    latEl.value = latStr;
                    latEl.dispatchEvent(new Event('input', { bubbles: true }));
                    latEl.dispatchEvent(new Event('change', { bubbles: true }));
                }
                if (lngEl) {
                    lngEl.value = lngStr;
                    lngEl.dispatchEvent(new Event('input', { bubbles: true }));
                    lngEl.dispatchEvent(new Event('change', { bubbles: true }));
                }
                if (typeof this.$dispatch === 'function') {
                    this.$dispatch('geofence-map-coords', { lat: latStr, lng: lngStr });
                }
            } finally {
                this._isUpdatingInputsFromMap = false;
            }

            this.updateMapLayers(Number(latStr), Number(lngStr), this.readRadius(), { fitViewport });
        },

        syncFromInputs({ fitViewport = true } = {}) {
            if (!this._map || this._destroyed) {
                return;
            }

            const coords = this.parseCoordinates();
            const radius = this.readRadius();

            if (!coords) {
                if (this._marker) {
                    this._map.removeLayer(this._marker);
                    this._marker = null;
                }
                if (this._circle) {
                    this._map.removeLayer(this._circle);
                    this._circle = null;
                }
                return;
            }

            this.updateMapLayers(coords.lat, coords.lng, radius, { fitViewport });
        },

        centerToRadius() {
            if (!this._map || this._destroyed) {
                if (this.isContainerVisible()) {
                    this.mountMap();
                }
                return;
            }

            const coords = this.parseCoordinates();
            const radius = this.readRadius();

            try {
                if (coords && this._circle && radius > 0) {
                    const bounds = this._circle.getBounds();
                    if (bounds && typeof bounds.isValid === 'function' && bounds.isValid()) {
                        this._map.fitBounds(bounds, {
                            padding: [32, 32],
                            maxZoom: 18,
                        });
                    }
                } else if (coords) {
                    this._map.setView([coords.lat, coords.lng], 17);
                } else {
                    this._map.setView(this.defaultCenter, this.defaultZoom);
                }
            } catch (e) {}
        },

        useMyLocation() {
            if (typeof navigator === 'undefined' || !navigator.geolocation) {
                this.locationError = true;
                this.locationMessage = this.i18n.gpsUnsupported || 'Geolocation is not supported.';
                return;
            }

            this.locating = true;
            this.locationError = false;
            this.locationMessage = this.i18n.locating || 'Locating...';

            navigator.geolocation.getCurrentPosition(
                (pos) => {
                    this.locating = false;
                    this.locationError = false;
                    const acc = pos && pos.coords && Number.isFinite(pos.coords.accuracy)
                        ? Math.round(pos.coords.accuracy)
                        : null;
                    this.lastAccuracyMeters = acc;

                    this.applyCoordinatesToInputs(pos.coords.latitude, pos.coords.longitude, { fitViewport: true });

                    if (acc !== null && this.i18n.gpsAccuracy) {
                        this.locationMessage = this.i18n.gpsAccuracy.replace(':accuracy', String(acc));
                    } else {
                        this.locationMessage = this.i18n.gpsSuccess || '';
                    }
                },
                (err) => {
                    this.locating = false;
                    this.locationError = true;
                    this.lastAccuracyMeters = null;

                    if (err && err.code === 1) {
                        this.locationMessage = this.i18n.gpsDenied || 'Location permission denied.';
                    } else if (err && err.code === 3) {
                        this.locationMessage = this.i18n.gpsTimeout || 'Location request timed out.';
                    } else {
                        this.locationMessage = this.i18n.gpsFailed || 'Unable to retrieve location.';
                    }
                },
                { enableHighAccuracy: true, maximumAge: 0, timeout: 10000 }
            );
        },

        destroy() {
            this._destroyed = true;

            if (this._syncTimer !== null) {
                clearTimeout(this._syncTimer);
                this._syncTimer = null;
            }

            if (this._resizeObserver) {
                this._resizeObserver.disconnect();
                this._resizeObserver = null;
            }

            for (const [target, eventName, handler] of this._boundListeners) {
                try {
                    target.removeEventListener(eventName, handler);
                } catch (e) {}
            }
            this._boundListeners = [];

            if (this._map) {
                try {
                    this._map.remove();
                } catch (e) {}
                this._map = null;
            }

            this._marker = null;
            this._circle = null;
            this._tileLayer = null;
            this._L = null;
            this._initialized = false;
            this.mapLoaded = false;
        },
    }));
}
