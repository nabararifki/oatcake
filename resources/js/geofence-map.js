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

    Alpine.data('companyGeofenceMap', (config = {}) => {
        // Keep all non-primitive Leaflet, observer, timer, and listener references
        // strictly outside Alpine's reactive Proxy to avoid breaking Leaflet internals.
        let leafletLib = null;
        let map = null;
        let tileLayer = null;
        let marker = null;
        let circle = null;
        let resizeObserver = null;
        let syncTimer = null;
        let isUpdatingInputsFromMap = false;
        let initialized = false;
        let destroyed = false;
        let boundListeners = [];
        let wasVisible = false;

        return {
            latInputId: config.latInputId || 'company-latitude',
            lngInputId: config.lngInputId || 'company-longitude',
            radiusInputId: config.radiusInputId || 'company-geofence-radius',
            initialLat: config.initialLat !== undefined && config.initialLat !== null ? String(config.initialLat) : '',
            initialLng: config.initialLng !== undefined && config.initialLng !== null ? String(config.initialLng) : '',
            initialRadius: config.initialRadius !== undefined && config.initialRadius !== null ? String(config.initialRadius) : '',
            defaultCenter: Array.isArray(config.defaultCenter) && config.defaultCenter.length === 2
                ? [Number(config.defaultCenter[0]), Number(config.defaultCenter[1])]
                : [-2.548926, 118.0148634],
            defaultZoom: Number(config.defaultZoom ?? 5),
            i18n: config.i18n || {},

            mapLoaded: false,
            mapLoading: false,
            tileError: false,
            mapInitError: '',
            isOffline: typeof navigator !== 'undefined' ? !navigator.onLine : false,
            locating: false,
            locationMessage: '',
            locationError: false,
            lastAccuracyMeters: null,

            init() {
                const onOnline = () => {
                    this.isOffline = false;
                    if (tileLayer && typeof tileLayer.redraw === 'function') {
                        this.tileError = false;
                        tileLayer.redraw();
                    }
                };
                const onOffline = () => {
                    this.isOffline = true;
                };

                window.addEventListener('online', onOnline);
                window.addEventListener('offline', onOffline);
                boundListeners.push([window, 'online', onOnline]);
                boundListeners.push([window, 'offline', onOffline]);

                const scheduleSync = () => {
                    if (isUpdatingInputsFromMap) {
                        return;
                    }
                    if (syncTimer !== null) {
                        clearTimeout(syncTimer);
                    }
                    syncTimer = setTimeout(() => {
                        syncTimer = null;
                        this.syncFromInputs({ fitViewport: true });
                    }, 180);
                };

                const immediateSync = () => {
                    if (isUpdatingInputsFromMap) {
                        return;
                    }
                    if (syncTimer !== null) {
                        clearTimeout(syncTimer);
                        syncTimer = null;
                    }
                    this.syncFromInputs({ fitViewport: true });
                };

                const bindInput = (el, eventName, handler) => {
                    if (!el) return;
                    el.addEventListener(eventName, handler);
                    boundListeners.push([el, eventName, handler]);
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
                    resizeObserver = new ResizeObserver((entries) => {
                        for (const entry of entries) {
                            const rect = entry.contentRect;
                            const isVisibleNow = rect.width > 0 && rect.height > 0;
                            if (isVisibleNow) {
                                if (!initialized && !this.mapLoading) {
                                    wasVisible = true;
                                    this.mountMap();
                                } else if (map) {
                                    const justRevealed = !wasVisible;
                                    wasVisible = true;
                                    this.$nextTick(() => this.refreshMapSize({ refit: justRevealed }));
                                }
                            } else {
                                wasVisible = false;
                            }
                        }
                    });
                    resizeObserver.observe(this.$refs.mapCanvas);
                }

                this.$nextTick(() => {
                    if (this.isContainerVisible()) {
                        wasVisible = true;
                        this.mountMap();
                    }
                });
            },

            isContainerVisible() {
                const el = this.$refs?.mapCanvas;
                return Boolean(el && el.clientWidth > 0 && el.clientHeight > 0);
            },

            ensureVisibleAndInvalidate() {
                this.$nextTick(() => {
                    setTimeout(() => {
                        if (destroyed) {
                            return;
                        }
                        if (!this.isContainerVisible()) {
                            wasVisible = false;
                            return;
                        }
                        if (!initialized && !this.mapLoading) {
                            wasVisible = true;
                            this.mountMap();
                        } else if (map) {
                            const justRevealed = !wasVisible;
                            wasVisible = true;
                            this.refreshMapSize({ refit: justRevealed || true });
                        }
                    }, 40);
                });
            },

            refreshMapSize({ refit = false } = {}) {
                if (!map || destroyed || !this.isContainerVisible()) {
                    return;
                }
                try {
                    map.invalidateSize({ pan: false });
                    if (refit && circle) {
                        this.centerToRadius();
                    }
                } catch (e) {
                    console.error('[companyGeofenceMap] Failed to refresh map size:', e);
                }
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
                let rawLat = latEl ? String(latEl.value ?? '').trim() : '';
                let rawLng = lngEl ? String(lngEl.value ?? '').trim() : '';

                // Only fall back to initial server-rendered values before mount finishes,
                // so clearing inputs after mount genuinely removes the marker/circle.
                if (!initialized && (rawLat === '' || rawLng === '')) {
                    rawLat = String(this.initialLat ?? '').trim();
                    rawLng = String(this.initialLng ?? '').trim();
                }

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
                let rawRadius = radiusEl ? String(radiusEl.value ?? '').trim() : '';
                if (!initialized && rawRadius === '') {
                    rawRadius = String(this.initialRadius ?? '').trim();
                }
                if (rawRadius === '') {
                    return 0;
                }
                return this.clampRadius(Number(rawRadius));
            },

            async mountMap() {
                if (destroyed || initialized || this.mapLoading) {
                    return;
                }

                const canvasEl = this.$refs?.mapCanvas;
                if (!canvasEl || canvasEl.clientWidth === 0 || canvasEl.clientHeight === 0) {
                    return;
                }

                this.mapLoading = true;
                this.mapInitError = '';

                try {
                    const L = await loadLeaflet();
                    if (destroyed || !this.$refs?.mapCanvas) {
                        return;
                    }

                    const activeCanvas = this.$refs.mapCanvas;
                    if (activeCanvas.clientWidth === 0 || activeCanvas.clientHeight === 0) {
                        return;
                    }

                    leafletLib = L;

                    const coords = this.parseCoordinates();
                    const radius = this.readRadius();
                    const initialCenter = coords ? [coords.lat, coords.lng] : this.defaultCenter;
                    const initialZoom = coords ? 17 : this.defaultZoom;

                    if (activeCanvas._leaflet_id) {
                        delete activeCanvas._leaflet_id;
                    }

                    // Always call setView() immediately so map._loaded is true before adding
                    // tile, marker, or circle layers (prevents circle.getBounds() TypeError).
                    map = L.map(activeCanvas, {
                        zoomControl: true,
                        scrollWheelZoom: true,
                    }).setView(initialCenter, initialZoom);

                    tileLayer = L.tileLayer('https://tile.openstreetmap.org/{z}/{x}/{y}.png', {
                        maxZoom: 19,
                        attribution: '&copy; OpenStreetMap contributors',
                    });

                    tileLayer.on('tileerror', () => {
                        this.tileError = true;
                    });

                    tileLayer.on('load', () => {
                        if (typeof navigator === 'undefined' || navigator.onLine) {
                            this.tileError = false;
                        }
                    });

                    tileLayer.addTo(map);

                    map.on('click', (ev) => {
                        if (!ev || !ev.latlng) return;
                        this.applyCoordinatesToInputs(ev.latlng.lat, ev.latlng.lng, { fitViewport: false });
                    });

                    if (coords) {
                        this.updateMapLayers(coords.lat, coords.lng, radius, { fitViewport: true });
                    }

                    initialized = true;
                    wasVisible = true;
                    this.mapLoaded = true;
                    this.mapInitError = '';
                    this.$nextTick(() => this.refreshMapSize({ refit: Boolean(coords) }));
                } catch (e) {
                    console.error('[companyGeofenceMap] Failed to initialize Leaflet map:', e);
                    this.mapInitError = this.i18n.initError || 'Failed to initialize interactive map.';
                    this.tileError = true;
                } finally {
                    this.mapLoading = false;
                }
            },

            updateMapLayers(lat, lng, radius, { fitViewport = false } = {}) {
                if (!map || !leafletLib || destroyed || !this.isValidLatLng(lat, lng)) {
                    return;
                }

                const L = leafletLib;
                const brandColor = this.resolveBrandColor();
                const safeRadius = this.clampRadius(radius);

                if (!map._loaded) {
                    map.setView([lat, lng], 17);
                }

                if (!marker) {
                    marker = L.marker([lat, lng], {
                        draggable: true,
                        icon: createGeofencePinIcon(L, brandColor),
                    }).addTo(map);

                    marker.on('dragend', () => {
                        const pos = marker.getLatLng();
                        if (pos) {
                            this.applyCoordinatesToInputs(pos.lat, pos.lng, { fitViewport: false });
                        }
                    });
                } else {
                    marker.setLatLng([lat, lng]);
                }

                if (!circle) {
                    circle = L.circle([lat, lng], {
                        radius: safeRadius,
                        color: brandColor,
                        fillColor: brandColor,
                        fillOpacity: 0.16,
                        weight: 2,
                    }).addTo(map);
                } else {
                    circle.setLatLng([lat, lng]);
                    circle.setRadius(safeRadius);
                    circle.setStyle({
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

                isUpdatingInputsFromMap = true;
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
                    isUpdatingInputsFromMap = false;
                }

                this.updateMapLayers(Number(latStr), Number(lngStr), this.readRadius(), { fitViewport });
            },

            syncFromInputs({ fitViewport = true } = {}) {
                if (!map || destroyed) {
                    return;
                }

                const coords = this.parseCoordinates();
                const radius = this.readRadius();

                if (!coords) {
                    if (marker) {
                        map.removeLayer(marker);
                        marker = null;
                    }
                    if (circle) {
                        map.removeLayer(circle);
                        circle = null;
                    }
                    return;
                }

                this.updateMapLayers(coords.lat, coords.lng, radius, { fitViewport });
            },

            centerToRadius() {
                if (!map || destroyed) {
                    if (this.isContainerVisible()) {
                        this.mountMap();
                    }
                    return;
                }

                const coords = this.parseCoordinates();
                const radius = this.readRadius();

                try {
                    if (this.isContainerVisible()) {
                        map.invalidateSize({ pan: false });
                    }

                    if (coords) {
                        if (!map._loaded) {
                            map.setView([coords.lat, coords.lng], 17);
                        }

                        if (circle && radius > 0) {
                            const bounds = circle.getBounds();
                            if (bounds && typeof bounds.isValid === 'function' && bounds.isValid()) {
                                map.fitBounds(bounds, {
                                    padding: [32, 32],
                                    maxZoom: 18,
                                });
                                return;
                            }
                        }

                        map.setView([coords.lat, coords.lng], 17);
                    } else {
                        map.setView(this.defaultCenter, this.defaultZoom);
                    }
                } catch (e) {
                    console.error('[companyGeofenceMap] Failed to center map to radius:', e);
                    if (coords) {
                        try {
                            map.setView([coords.lat, coords.lng], 17);
                        } catch (fallbackErr) {
                            console.error('[companyGeofenceMap] Fallback setView failed:', fallbackErr);
                        }
                    }
                }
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
                destroyed = true;

                if (syncTimer !== null) {
                    clearTimeout(syncTimer);
                    syncTimer = null;
                }

                if (resizeObserver) {
                    resizeObserver.disconnect();
                    resizeObserver = null;
                }

                for (const [target, eventName, handler] of boundListeners) {
                    try {
                        target.removeEventListener(eventName, handler);
                    } catch (e) {
                        console.error('[companyGeofenceMap] Failed to remove listener:', e);
                    }
                }
                boundListeners = [];

                if (map) {
                    try {
                        map.remove();
                    } catch (e) {
                        console.error('[companyGeofenceMap] Failed to remove map instance:', e);
                    }
                    map = null;
                }

                marker = null;
                circle = null;
                tileLayer = null;
                leafletLib = null;
                initialized = false;
                wasVisible = false;
                this.mapLoaded = false;
            },
        };
    });
}
