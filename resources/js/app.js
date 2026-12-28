import './bootstrap';

import Alpine from 'alpinejs';
import collapse from '@alpinejs/collapse';
import L from 'leaflet';
import 'leaflet/dist/leaflet.css';
import Cropper from 'cropperjs';
import 'cropperjs/dist/cropper.css';
import markerIcon2xUrl from 'leaflet/dist/images/marker-icon-2x.png';
import markerIconUrl from 'leaflet/dist/images/marker-icon.png';
import markerShadowUrl from 'leaflet/dist/images/marker-shadow.png';
import { registerRosterMatrix } from './roster';
import { registerMobileDrawerSwipe } from './mobile-drawer';
import { registerPwaManager } from './pwa';
import { registerImageCropper } from './image-cropper';
import { initIdleTimeoutMonitor } from './idle-timeout';
import { registerQrComponents } from './qr';

delete L.Icon.Default.prototype._getIconUrl;
L.Icon.Default.mergeOptions({
    iconRetinaUrl: markerIcon2xUrl,
    iconUrl: markerIconUrl,
    shadowUrl: markerShadowUrl,
});
window.L = L;
window.Cropper = Cropper;

Alpine.plugin(collapse);
registerRosterMatrix(Alpine);
registerMobileDrawerSwipe(Alpine);
registerPwaManager(Alpine);
registerImageCropper(Alpine);
registerQrComponents(Alpine);

const resolveThemeDark = (mode) =>
    mode === 'dark' || (mode !== 'light' && window.matchMedia('(prefers-color-scheme: dark)').matches);

const initialThemeMode = document.documentElement.dataset.theme || 'system';

Alpine.store('theme', {
    mode: initialThemeMode,
    dark: document.documentElement.classList.contains('dark') || resolveThemeDark(initialThemeMode),
    init() {
        this.mode = document.documentElement.dataset.theme || this.mode || 'system';
        this.apply();
        window.matchMedia('(prefers-color-scheme: dark)').addEventListener('change', () => this.apply());
    },
    set(mode) {
        this.mode = mode;
        document.cookie = `theme=${mode}; path=/; max-age=31536000; SameSite=Lax`;
        this.apply();
    },
    toggle() {
        this.set(this.dark ? 'light' : 'dark');
    },
    apply() {
        const isDark = resolveThemeDark(this.mode);
        this.dark = isDark;
        document.documentElement.classList.toggle('dark', isDark);
        document.documentElement.dataset.theme = this.mode;
    }
});

Alpine.store('sidebar', {
    collapsed: document.cookie.includes('sidebar=collapsed'),
    toggle() {
        this.collapsed = !this.collapsed;
        document.documentElement.dataset.sidebar = this.collapsed ? 'collapsed' : 'expanded';
        document.cookie = `sidebar=${this.collapsed ? 'collapsed' : 'expanded'}; path=/; max-age=31536000; SameSite=Lax`;
    }
});

window.Alpine = Alpine;

Alpine.start();
initIdleTimeoutMonitor();
