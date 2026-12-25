const SNAPSHOT_STORAGE_KEY = 'oatcake_offline_snapshot';
const SNAPSHOT_ENDPOINT = '/pwa/offline-snapshot';
const NOTIFICATIONS_ENDPOINT = '/notifications';
const NOTIFICATION_PREFERENCES_ENDPOINT = '/notifications/preferences';
const BROADCAST_RECIPIENTS_ENDPOINT = '/notifications/broadcasts/recipients';
const BROADCASTS_ENDPOINT = '/notifications/broadcasts';
const BROADCAST_SHOWN_STORAGE_KEY = 'oatcake_shown_broadcast_ids';
const PUSH_SUBSCRIPTIONS_ENDPOINT = '/notifications/push-subscriptions';
const TEST_PUSH_ENDPOINT = '/notifications/test-push';
const MARK_ALL_READ_ENDPOINT = '/notifications/read-all';
const USER_CACHE_NAMES = ['oatcake-pages-v3', 'oatcake-data-v3', 'oatcake-pages-v2', 'oatcake-data-v2', 'oatcake-pages-v1', 'oatcake-data-v1'];

let listenersInitialized = false;

function getCsrfToken() {
    return document.querySelector('meta[name="csrf-token"]')?.getAttribute('content') || '';
}

function urlBase64ToUint8Array(base64String) {
    const padding = '='.repeat((4 - (base64String.length % 4)) % 4);
    const base64 = (base64String + padding).replace(/-/g, '+').replace(/_/g, '/');
    const rawData = window.atob(base64);
    const outputArray = new Uint8Array(rawData.length);

    for (let i = 0; i < rawData.length; i += 1) {
        outputArray[i] = rawData.charCodeAt(i);
    }

    return outputArray;
}

async function unsubscribeActivePushOnLogout() {
    if (typeof navigator === 'undefined' || !('serviceWorker' in navigator)) {
        return;
    }

    const timeout = new Promise((resolve) => setTimeout(resolve, 600));

    const task = (async () => {
        try {
            const registration = await navigator.serviceWorker.getRegistration('/');
            if (!registration || !registration.pushManager) {
                return;
            }
            const subscription = await registration.pushManager.getSubscription();
            if (!subscription) {
                return;
            }
            const endpoint = subscription.endpoint;
            const cleanupPromises = [];
            if (endpoint && navigator.onLine) {
                cleanupPromises.push(
                    fetch(PUSH_SUBSCRIPTIONS_ENDPOINT, {
                        method: 'DELETE',
                        keepalive: true,
                        headers: {
                            'Content-Type': 'application/json',
                            Accept: 'application/json',
                            'X-Requested-With': 'XMLHttpRequest',
                            'X-CSRF-TOKEN': getCsrfToken(),
                        },
                        credentials: 'same-origin',
                        body: JSON.stringify({ endpoint }),
                    }).catch(() => undefined)
                );
            }
            cleanupPromises.push(subscription.unsubscribe().catch(() => false));
            await Promise.allSettled(cleanupPromises);
        } catch (e) {
            // Ignore push cleanup errors on logout
        }
    })();

    await Promise.race([task, timeout]);
}

export async function clearUserPwaCache() {
    try {
        localStorage.removeItem(SNAPSHOT_STORAGE_KEY);
    } catch (e) {
        // Ignore storage errors in restricted contexts
    }

    const tasks = [unsubscribeActivePushOnLogout()];

    if (typeof window !== 'undefined' && 'caches' in window) {
        for (const cacheName of USER_CACHE_NAMES) {
            tasks.push(window.caches.delete(cacheName).catch(() => false));
        }
    }

    if (typeof navigator !== 'undefined' && 'serviceWorker' in navigator) {
        const sendClearMessage = (worker) =>
            new Promise((resolve) => {
                if (!worker) {
                    resolve();
                    return;
                }
                const timeout = setTimeout(resolve, 250);
                try {
                    const channel = new MessageChannel();
                    channel.port1.onmessage = () => {
                        clearTimeout(timeout);
                        resolve();
                    };
                    worker.postMessage({ type: 'CLEAR_USER_CACHE' }, [channel.port2]);
                } catch (e) {
                    clearTimeout(timeout);
                    resolve();
                }
            });

        if (navigator.serviceWorker.controller) {
            tasks.push(sendClearMessage(navigator.serviceWorker.controller));
        } else {
            tasks.push(
                navigator.serviceWorker
                    .getRegistration('/')
                    .then((reg) => (reg?.active ? sendClearMessage(reg.active) : undefined))
                    .catch(() => undefined)
            );
        }
    }

    await Promise.allSettled(tasks);
}

export function logoutWithPwaCacheClear(form) {
    if (!form) {
        return;
    }
    clearUserPwaCache().finally(() => {
        form.submit();
    });
}

function readSnapshotFromStorage() {
    try {
        const raw = localStorage.getItem(SNAPSHOT_STORAGE_KEY);
        return raw ? JSON.parse(raw) : null;
    } catch (e) {
        return null;
    }
}

async function readSnapshotFromCacheStorage() {
    if (typeof window === 'undefined' || !('caches' in window)) {
        return null;
    }
    try {
        const cache = await window.caches.open('oatcake-data-v3');
        const response = await cache.match(SNAPSHOT_ENDPOINT);
        if (!response || !response.ok) {
            return null;
        }
        return await response.json();
    } catch (e) {
        return null;
    }
}

function isUserAuthenticated() {
    const meta = document.querySelector('meta[name="pwa-authenticated"]');
    return meta?.getAttribute('content') === '1';
}

export function registerPwaManager(Alpine) {
    if (typeof window !== 'undefined') {
        window.oatcakeClearUserCache = clearUserPwaCache;
        window.oatcakeLogoutSubmit = logoutWithPwaCacheClear;
    }

    const store = {
        isOnline: typeof navigator !== 'undefined' ? navigator.onLine : true,
        isStandalone:
            typeof window !== 'undefined' &&
            (window.matchMedia('(display-mode: standalone)').matches || window.navigator.standalone === true),
        isSecureContext: typeof window !== 'undefined' ? Boolean(window.isSecureContext) : false,
        swSupported: typeof navigator !== 'undefined' && 'serviceWorker' in navigator,
        currentOrigin: typeof window !== 'undefined' ? window.location.origin : '',
        chromeFlagsUrl: 'chrome://flags/#unsafely-treat-insecure-origin-as-secure',
        deferredPrompt: null,
        canPromptNative: false,
        isInstalled: false,
        isAndroid: typeof navigator !== 'undefined' && /android/i.test(navigator.userAgent || ''),
        isIos:
            typeof navigator !== 'undefined' &&
            (/iphone|ipad|ipod/i.test(navigator.userAgent || '') ||
                (navigator.platform === 'MacIntel' && navigator.maxTouchPoints > 1)),
        copiedTarget: null,
        _copyTimer: null,
        snapshot: readSnapshotFromStorage(),
        syncingSnapshot: false,
        swRegistered: false,

        // Web Push & In-App Notification Center state
        pushSupported:
            typeof window !== 'undefined' &&
            'serviceWorker' in navigator &&
            'PushManager' in window &&
            'Notification' in window,
        pushPermission: typeof Notification !== 'undefined' ? Notification.permission : 'default',
        isPushSubscribed: false,
        pushBusy: false,
        vapidPublicKey: null,
        unreadCount: 0,
        notifications: [],
        loadingNotifications: false,
        notificationTab: 'inbox',
        notificationPreferences: [],
        notificationPreferenceValues: {},
        loadingPreferences: false,
        savingPreferenceKey: null,
        preferenceFeedback: '',
        preferenceFeedbackType: 'success',
        _prefFeedbackTimer: null,
        clockInReminderEnabled: true,
        clockInReminderAbsMinutes: 15,
        clockInReminderDirection: 'before',
        clockOutReminderEnabled: false,
        clockOutReminderAbsMinutes: 0,
        clockOutReminderDirection: 'before',
        savingReminders: false,
        reminderFeedback: '',
        reminderFeedbackType: 'success',
        _reminderFeedbackTimer: null,

        // Broadcast compose + @username picker state (manager+ only)
        broadcastTitle: '',
        broadcastBody: '',
        broadcastTargetScope: 'department',
        broadcastTriggerMode: 'immediate',
        broadcastRecipientQuery: '',
        broadcastRecipientSuggestions: [],
        broadcastRecipientSearched: false,
        broadcastSelectedRecipients: [],
        broadcastSearchingRecipients: false,
        _broadcastSearchTimer: null,
        _broadcastSearchSeq: 0,
        broadcastSending: false,
        broadcastFeedback: '',
        broadcastFeedbackType: 'success',
        _broadcastFeedbackTimer: null,

        // Global Broadcast viewer modal queue state
        broadcastQueue: [],
        broadcastQueueIndex: 0,
        broadcastLoadingDetail: false,
        broadcastReloadOnClose: false,

        get activeBroadcast() {
            return this.broadcastQueue[this.broadcastQueueIndex] || null;
        },

        get hasNextBroadcast() {
            return this.broadcastQueueIndex + 1 < this.broadcastQueue.length;
        },

        get showInstallButton() {
            return !this.isStandalone;
        },

        init() {
            if (listenersInitialized || typeof window === 'undefined') {
                return;
            }
            listenersInitialized = true;

            this.isOnline = navigator.onLine;
            this.isStandalone =
                window.matchMedia('(display-mode: standalone)').matches || window.navigator.standalone === true;
            this.isInstalled = this.isStandalone;
            this.isSecureContext = Boolean(window.isSecureContext);
            this.swSupported = 'serviceWorker' in navigator;
            this.currentOrigin = window.location.origin;
            this.isAndroid = /android/i.test(navigator.userAgent || '');
            this.isIos =
                /iphone|ipad|ipod/i.test(navigator.userAgent || '') ||
                (navigator.platform === 'MacIntel' && navigator.maxTouchPoints > 1);

            window.addEventListener('online', () => {
                this.isOnline = true;
                if (isUserAuthenticated()) {
                    this.syncSnapshot();
                    this.fetchNotifications();
                }
            });

            window.addEventListener('offline', () => {
                this.isOnline = false;
            });

            window.addEventListener('beforeinstallprompt', (event) => {
                event.preventDefault();
                this.deferredPrompt = event;
                this.canPromptNative = true;
            });

            window.addEventListener('appinstalled', () => {
                this.deferredPrompt = null;
                this.canPromptNative = false;
                this.isInstalled = true;
                this.isStandalone = true;
            });

            this.registerServiceWorker().then(() => {
                if (isUserAuthenticated()) {
                    this.refreshPushSubscriptionState();
                }
            });

            if (!this.snapshot) {
                readSnapshotFromCacheStorage().then((cached) => {
                    if (cached && !this.snapshot) {
                        this.snapshot = cached;
                    }
                });
            }

            if (isUserAuthenticated() && this.isOnline) {
                this.syncSnapshot();
                this.fetchNotifications();
                this.handleDeepLinkBroadcast();
            }
        },

        async registerServiceWorker() {
            if (!('serviceWorker' in navigator)) {
                return;
            }
            try {
                await navigator.serviceWorker.register('/sw.js?v=oatcake-v3', { scope: '/' });
                this.swRegistered = true;
            } catch (e) {
                // Service worker registration failed or unsupported in current context
            }
        },

        async syncSnapshot() {
            if (!this.isOnline || this.syncingSnapshot || !isUserAuthenticated()) {
                return null;
            }

            this.syncingSnapshot = true;
            try {
                const response = await fetch(SNAPSHOT_ENDPOINT, {
                    method: 'GET',
                    headers: {
                        Accept: 'application/json',
                        'X-Requested-With': 'XMLHttpRequest',
                    },
                    credentials: 'same-origin',
                });

                if (!response.ok) {
                    return null;
                }

                const payload = await response.json();
                if (payload && typeof payload === 'object' && !payload.offline) {
                    this.snapshot = payload;
                    try {
                        localStorage.setItem(SNAPSHOT_STORAGE_KEY, JSON.stringify(payload));
                    } catch (e) {
                        // Ignore localStorage quota issues
                    }
                }
                return payload;
            } catch (e) {
                return null;
            } finally {
                this.syncingSnapshot = false;
            }
        },

        async fetchNotifications() {
            if (!this.isOnline || !isUserAuthenticated()) {
                return null;
            }

            this.loadingNotifications = true;
            try {
                const response = await fetch(NOTIFICATIONS_ENDPOINT, {
                    method: 'GET',
                    headers: {
                        Accept: 'application/json',
                        'X-Requested-With': 'XMLHttpRequest',
                    },
                    credentials: 'same-origin',
                });

                if (!response.ok) {
                    return null;
                }

                const payload = await response.json();
                if (payload && typeof payload === 'object') {
                    this.notifications = Array.isArray(payload.notifications) ? payload.notifications : [];
                    this.unreadCount = Number(payload.unread_count ?? 0);
                    if (payload.vapid_public_key) {
                        this.vapidPublicKey = payload.vapid_public_key;
                    }
                }
                return payload;
            } catch (e) {
                return null;
            } finally {
                this.loadingNotifications = false;
            }
        },

        async refreshPushSubscriptionState() {
            if (!this.pushSupported) {
                this.isPushSubscribed = false;
                return;
            }

            this.pushPermission = typeof Notification !== 'undefined' ? Notification.permission : 'default';

            try {
                const registration = await navigator.serviceWorker.ready;
                const subscription = await registration.pushManager.getSubscription();
                this.isPushSubscribed = subscription !== null;
            } catch (e) {
                this.isPushSubscribed = false;
            }
        },

        async togglePushSubscription() {
            if (!this.pushSupported || !this.isOnline || this.pushBusy || !isUserAuthenticated()) {
                return;
            }

            this.pushBusy = true;
            try {
                const registration = await navigator.serviceWorker.ready;
                const existing = await registration.pushManager.getSubscription();

                if (existing) {
                    await fetch(PUSH_SUBSCRIPTIONS_ENDPOINT, {
                        method: 'DELETE',
                        headers: {
                            'Content-Type': 'application/json',
                            Accept: 'application/json',
                            'X-Requested-With': 'XMLHttpRequest',
                            'X-CSRF-TOKEN': getCsrfToken(),
                        },
                        credentials: 'same-origin',
                        body: JSON.stringify({ endpoint: existing.endpoint }),
                    });
                    await existing.unsubscribe();
                    this.isPushSubscribed = false;
                    return;
                }

                const permission = await Notification.requestPermission();
                this.pushPermission = permission;
                if (permission !== 'granted') {
                    return;
                }

                if (!this.vapidPublicKey) {
                    await this.fetchNotifications();
                }

                if (!this.vapidPublicKey) {
                    return;
                }

                const subscription = await registration.pushManager.subscribe({
                    userVisibleOnly: true,
                    applicationServerKey: urlBase64ToUint8Array(this.vapidPublicKey),
                });

                const jsonSub = subscription.toJSON();
                const response = await fetch(PUSH_SUBSCRIPTIONS_ENDPOINT, {
                    method: 'POST',
                    headers: {
                        'Content-Type': 'application/json',
                        Accept: 'application/json',
                        'X-Requested-With': 'XMLHttpRequest',
                        'X-CSRF-TOKEN': getCsrfToken(),
                    },
                    credentials: 'same-origin',
                    body: JSON.stringify({
                        endpoint: jsonSub.endpoint,
                        keys: jsonSub.keys,
                        content_encoding: 'aes128gcm',
                    }),
                });

                if (response.ok) {
                    this.isPushSubscribed = true;
                }
            } catch (e) {
                // Keep UI responsive on browser/permission errors
            } finally {
                this.pushBusy = false;
            }
        },

        async sendTestNotification() {
            if (!this.isOnline || this.pushBusy || !isUserAuthenticated()) {
                return;
            }

            this.pushBusy = true;
            try {
                const response = await fetch(TEST_PUSH_ENDPOINT, {
                    method: 'POST',
                    headers: {
                        Accept: 'application/json',
                        'X-Requested-With': 'XMLHttpRequest',
                        'X-CSRF-TOKEN': getCsrfToken(),
                    },
                    credentials: 'same-origin',
                });

                if (response.ok) {
                    await this.fetchNotifications();
                }
            } catch (e) {
                // Ignore transient errors
            } finally {
                this.pushBusy = false;
            }
        },

        async markNotificationRead(item) {
            if (!item || !item.uuid) {
                return;
            }

            if (item.category === 'broadcast_message' && item.broadcast_message_id) {
                window.dispatchEvent(new CustomEvent('close-modal', { detail: 'notifications-modal' }));
                await this.openBroadcastById(item.broadcast_message_id, item);
                return;
            }

            if (!item.read_at && this.isOnline) {
                try {
                    const response = await fetch(`/notifications/${item.uuid}/read`, {
                        method: 'POST',
                        headers: {
                            Accept: 'application/json',
                            'X-Requested-With': 'XMLHttpRequest',
                            'X-CSRF-TOKEN': getCsrfToken(),
                        },
                        credentials: 'same-origin',
                    });

                    if (response.ok) {
                        const data = await response.json();
                        item.read_at = data.notification?.read_at || new Date().toISOString();
                        this.unreadCount = Number(data.unread_count ?? Math.max(0, this.unreadCount - 1));
                    }
                } catch (e) {
                    // Continue navigation
                }
            }

            if (item.action_url) {
                window.dispatchEvent(new CustomEvent('close-modal', { detail: 'notifications-modal' }));
                window.location.href = item.action_url;
            }
        },

        async markAllNotificationsRead() {
            if (!this.isOnline || !isUserAuthenticated()) {
                return;
            }

            try {
                const response = await fetch(MARK_ALL_READ_ENDPOINT, {
                    method: 'POST',
                    headers: {
                        Accept: 'application/json',
                        'X-Requested-With': 'XMLHttpRequest',
                        'X-CSRF-TOKEN': getCsrfToken(),
                    },
                    credentials: 'same-origin',
                });

                if (response.ok) {
                    const nowIso = new Date().toISOString();
                    this.notifications = this.notifications.map((n) => ({
                        ...n,
                        read_at: n.read_at || nowIso,
                    }));
                    this.unreadCount = 0;
                }
            } catch (e) {
                // Ignore
            }
        },

        isNotificationModuleEnabled(key, defaultValue = true) {
            if (Object.prototype.hasOwnProperty.call(this.notificationPreferenceValues, key)) {
                return Boolean(this.notificationPreferenceValues[key]);
            }
            return Boolean(defaultValue);
        },

        async fetchNotificationPreferences() {
            if (!this.isOnline || !isUserAuthenticated()) {
                return null;
            }

            this.loadingPreferences = true;
            try {
                const response = await fetch(NOTIFICATION_PREFERENCES_ENDPOINT, {
                    method: 'GET',
                    headers: {
                        Accept: 'application/json',
                        'X-Requested-With': 'XMLHttpRequest',
                    },
                    credentials: 'same-origin',
                });

                if (!response.ok) {
                    return null;
                }

                const payload = await response.json();
                if (payload && typeof payload === 'object') {
                    this.notificationPreferences = Array.isArray(payload.preferences) ? payload.preferences : [];
                    this.notificationPreferenceValues =
                        payload.values && typeof payload.values === 'object' ? { ...payload.values } : {};
                    if (payload.reminders && typeof payload.reminders === 'object') {
                        this.applyReminderSettings(payload.reminders);
                    }
                }
                return payload;
            } catch (e) {
                return null;
            } finally {
                this.loadingPreferences = false;
            }
        },

        async toggleNotificationPreference(moduleKey, isAlwaysOn = false) {
            if (isAlwaysOn || !moduleKey || this.savingPreferenceKey !== null || !this.isOnline || !isUserAuthenticated()) {
                return;
            }

            const previousValue = this.isNotificationModuleEnabled(moduleKey, true);
            const nextValue = !previousValue;

            this.notificationPreferenceValues = {
                ...this.notificationPreferenceValues,
                [moduleKey]: nextValue,
            };
            this.savingPreferenceKey = moduleKey;
            this.preferenceFeedback = '';

            try {
                const response = await fetch(NOTIFICATION_PREFERENCES_ENDPOINT, {
                    method: 'PUT',
                    headers: {
                        'Content-Type': 'application/json',
                        Accept: 'application/json',
                        'X-Requested-With': 'XMLHttpRequest',
                        'X-CSRF-TOKEN': getCsrfToken(),
                    },
                    credentials: 'same-origin',
                    body: JSON.stringify({
                        preferences: {
                            [moduleKey]: nextValue,
                        },
                    }),
                });

                const payload = await response.json().catch(() => null);

                if (!response.ok) {
                    this.notificationPreferenceValues = {
                        ...this.notificationPreferenceValues,
                        [moduleKey]: previousValue,
                    };
                    const firstError = payload?.errors
                        ? Object.values(payload.errors).flat()[0]
                        : null;
                    this.preferenceFeedbackType = 'error';
                    this.preferenceFeedback = firstError || payload?.message || '';
                    return;
                }

                if (payload && typeof payload === 'object') {
                    if (Array.isArray(payload.preferences)) {
                        this.notificationPreferences = payload.preferences;
                    }
                    if (payload.values && typeof payload.values === 'object') {
                        this.notificationPreferenceValues = { ...payload.values };
                    }
                    this.preferenceFeedbackType = 'success';
                    this.preferenceFeedback = payload.message || '';
                }
            } catch (e) {
                this.notificationPreferenceValues = {
                    ...this.notificationPreferenceValues,
                    [moduleKey]: previousValue,
                };
                this.preferenceFeedbackType = 'error';
                this.preferenceFeedback = '';
            } finally {
                this.savingPreferenceKey = null;
                if (this._prefFeedbackTimer) {
                    clearTimeout(this._prefFeedbackTimer);
                }
                if (this.preferenceFeedback) {
                    this._prefFeedbackTimer = setTimeout(() => {
                        this.preferenceFeedback = '';
                        this._prefFeedbackTimer = null;
                    }, 3000);
                }
            }
        },

        applyReminderSettings(reminders) {
            if (!reminders || typeof reminders !== 'object') {
                return;
            }
            if (Object.prototype.hasOwnProperty.call(reminders, 'clock_in_reminder_enabled')) {
                this.clockInReminderEnabled = Boolean(reminders.clock_in_reminder_enabled);
            }
            if (Object.prototype.hasOwnProperty.call(reminders, 'clock_in_reminder_offset_minutes')) {
                const offset = Number(reminders.clock_in_reminder_offset_minutes);
                const clamped = Number.isFinite(offset) ? Math.max(-120, Math.min(120, Math.round(offset))) : -15;
                this.clockInReminderAbsMinutes = Math.abs(clamped);
                this.clockInReminderDirection = clamped > 0 ? 'after' : 'before';
            }
            if (Object.prototype.hasOwnProperty.call(reminders, 'clock_out_reminder_enabled')) {
                this.clockOutReminderEnabled = Boolean(reminders.clock_out_reminder_enabled);
            }
            if (Object.prototype.hasOwnProperty.call(reminders, 'clock_out_reminder_offset_minutes')) {
                const offset = Number(reminders.clock_out_reminder_offset_minutes);
                const clamped = Number.isFinite(offset) ? Math.max(-120, Math.min(120, Math.round(offset))) : 0;
                this.clockOutReminderAbsMinutes = Math.abs(clamped);
                this.clockOutReminderDirection = clamped > 0 ? 'after' : 'before';
            }
        },

        toSignedReminderOffset(absMinutes, direction) {
            const parsed = Number(absMinutes);
            const bounded = Number.isFinite(parsed) ? Math.max(0, Math.min(120, Math.round(parsed))) : 0;
            if (bounded === 0) {
                return 0;
            }
            return direction === 'after' ? bounded : -bounded;
        },

        async saveAttendanceReminders(fallbackError = '') {
            if (this.savingReminders || !this.isOnline || !isUserAuthenticated()) {
                return;
            }

            const inAbs = Number(this.clockInReminderAbsMinutes);
            const outAbs = Number(this.clockOutReminderAbsMinutes);
            if (
                !Number.isFinite(inAbs) || inAbs < 0 || inAbs > 120 ||
                !Number.isFinite(outAbs) || outAbs < 0 || outAbs > 120
            ) {
                this.reminderFeedbackType = 'error';
                this.reminderFeedback = fallbackError;
                return;
            }

            this.savingReminders = true;
            this.reminderFeedback = '';

            try {
                const response = await fetch(NOTIFICATION_PREFERENCES_ENDPOINT, {
                    method: 'PUT',
                    headers: {
                        'Content-Type': 'application/json',
                        Accept: 'application/json',
                        'X-Requested-With': 'XMLHttpRequest',
                        'X-CSRF-TOKEN': getCsrfToken(),
                    },
                    credentials: 'same-origin',
                    body: JSON.stringify({
                        reminders: {
                            clock_in_reminder_enabled: Boolean(this.clockInReminderEnabled),
                            clock_in_reminder_offset_minutes: this.toSignedReminderOffset(inAbs, this.clockInReminderDirection),
                            clock_out_reminder_enabled: Boolean(this.clockOutReminderEnabled),
                            clock_out_reminder_offset_minutes: this.toSignedReminderOffset(outAbs, this.clockOutReminderDirection),
                        },
                    }),
                });

                const payload = await response.json().catch(() => null);

                if (!response.ok) {
                    const firstError = payload?.errors
                        ? Object.values(payload.errors).flat()[0]
                        : null;
                    this.reminderFeedbackType = 'error';
                    this.reminderFeedback = firstError || payload?.message || fallbackError;
                    return;
                }

                if (payload && typeof payload === 'object') {
                    if (payload.reminders && typeof payload.reminders === 'object') {
                        this.applyReminderSettings(payload.reminders);
                    }
                    this.reminderFeedbackType = 'success';
                    this.reminderFeedback = payload.message || '';
                }
            } catch (e) {
                this.reminderFeedbackType = 'error';
                this.reminderFeedback = fallbackError;
            } finally {
                this.savingReminders = false;
                if (this._reminderFeedbackTimer) {
                    clearTimeout(this._reminderFeedbackTimer);
                }
                if (this.reminderFeedback) {
                    this._reminderFeedbackTimer = setTimeout(() => {
                        this.reminderFeedback = '';
                        this._reminderFeedbackTimer = null;
                    }, 3500);
                }
            }
        },

        handleDeepLinkBroadcast() {
            if (typeof window === 'undefined' || !isUserAuthenticated()) {
                return;
            }
            const params = new URLSearchParams(window.location.search);
            const raw = params.get('open_broadcast');
            if (!raw || !/^\d+$/.test(raw) || Number(raw) <= 0) {
                return;
            }
            const broadcastId = Number(raw);
            params.delete('open_broadcast');
            const query = params.toString();
            const cleanUrl = window.location.pathname + (query ? `?${query}` : '') + window.location.hash;
            window.history.replaceState({}, document.title, cleanUrl);
            this.openBroadcastById(broadcastId);
        },

        closeBroadcastRecipientDropdown() {
            if (this._broadcastSearchTimer) {
                clearTimeout(this._broadcastSearchTimer);
                this._broadcastSearchTimer = null;
            }
            this._broadcastSearchSeq += 1;
            this.broadcastRecipientSuggestions = [];
            this.broadcastRecipientSearched = false;
            this.broadcastSearchingRecipients = false;
        },

        onBroadcastRecipientInput() {
            const raw = String(this.broadcastRecipientQuery || '').trim();
            if (this._broadcastSearchTimer) {
                clearTimeout(this._broadcastSearchTimer);
                this._broadcastSearchTimer = null;
            }
            if (!raw.startsWith('@')) {
                this.closeBroadcastRecipientDropdown();
                return;
            }
            const query = raw.slice(1).trim();
            this._broadcastSearchTimer = setTimeout(() => {
                this.fetchBroadcastRecipients(query);
            }, 180);
        },

        async fetchBroadcastRecipients(query = '') {
            if (!this.isOnline || !isUserAuthenticated()) {
                return;
            }
            const seq = ++this._broadcastSearchSeq;
            this.broadcastSearchingRecipients = true;
            try {
                const url = `${BROADCAST_RECIPIENTS_ENDPOINT}?q=${encodeURIComponent(query)}`;
                const response = await fetch(url, {
                    method: 'GET',
                    headers: { Accept: 'application/json', 'X-Requested-With': 'XMLHttpRequest' },
                    credentials: 'same-origin',
                });
                if (seq !== this._broadcastSearchSeq) {
                    return;
                }
                if (!response.ok) {
                    this.broadcastRecipientSuggestions = [];
                    return;
                }
                const payload = await response.json().catch(() => null);
                if (seq !== this._broadcastSearchSeq) {
                    return;
                }
                const selectedIds = new Set(this.broadcastSelectedRecipients.map((r) => Number(r.id)));
                const rows = Array.isArray(payload?.recipients) ? payload.recipients : [];
                this.broadcastRecipientSuggestions = rows.filter((r) => !selectedIds.has(Number(r.id)));
                this.broadcastRecipientSearched = true;
            } catch (e) {
                if (seq === this._broadcastSearchSeq) {
                    this.broadcastRecipientSuggestions = [];
                }
            } finally {
                if (seq === this._broadcastSearchSeq) {
                    this.broadcastSearchingRecipients = false;
                }
            }
        },

        addBroadcastRecipient(person) {
            if (!person || !person.id) {
                return;
            }
            const id = Number(person.id);
            if (!this.broadcastSelectedRecipients.some((r) => Number(r.id) === id)) {
                this.broadcastSelectedRecipients = [...this.broadcastSelectedRecipients, person];
            }
            this.broadcastRecipientQuery = '';
            this.broadcastRecipientSuggestions = [];
            this.broadcastRecipientSearched = false;
        },

        removeBroadcastRecipient(id) {
            const numId = Number(id);
            this.broadcastSelectedRecipients = this.broadcastSelectedRecipients.filter((r) => Number(r.id) !== numId);
        },

        async submitBroadcast(fallbackError = '') {
            if (this.broadcastSending || !this.isOnline || !isUserAuthenticated()) {
                return;
            }
            const bodyText = String(this.broadcastBody || '').trim();
            if (!bodyText) {
                this.broadcastFeedbackType = 'error';
                this.broadcastFeedback = fallbackError;
                return;
            }
            const payloadBody = {
                title: String(this.broadcastTitle || '').trim() || null,
                body: bodyText,
                target_scope: this.broadcastTargetScope,
                trigger_mode: this.broadcastTriggerMode,
            };
            if (this.broadcastTargetScope === 'specific') {
                payloadBody.recipient_user_ids = this.broadcastSelectedRecipients.map((r) => Number(r.id));
            }
            this.broadcastSending = true;
            this.broadcastFeedback = '';
            try {
                const response = await fetch(BROADCASTS_ENDPOINT, {
                    method: 'POST',
                    headers: {
                        'Content-Type': 'application/json',
                        Accept: 'application/json',
                        'X-Requested-With': 'XMLHttpRequest',
                        'X-CSRF-TOKEN': getCsrfToken(),
                    },
                    credentials: 'same-origin',
                    body: JSON.stringify(payloadBody),
                });
                const payload = await response.json().catch(() => null);
                if (!response.ok) {
                    const firstError = payload?.errors ? Object.values(payload.errors).flat()[0] : null;
                    this.broadcastFeedbackType = 'error';
                    this.broadcastFeedback = firstError || payload?.message || fallbackError;
                    return;
                }
                this.broadcastFeedbackType = 'success';
                this.broadcastFeedback = payload?.message || '';
                this.broadcastTitle = '';
                this.broadcastBody = '';
                this.broadcastRecipientQuery = '';
                this.broadcastRecipientSuggestions = [];
                this.broadcastRecipientSearched = false;
                this.broadcastSelectedRecipients = [];
            } catch (e) {
                this.broadcastFeedbackType = 'error';
                this.broadcastFeedback = fallbackError;
            } finally {
                this.broadcastSending = false;
                if (this._broadcastFeedbackTimer) {
                    clearTimeout(this._broadcastFeedbackTimer);
                }
                if (this.broadcastFeedback) {
                    this._broadcastFeedbackTimer = setTimeout(() => {
                        this.broadcastFeedback = '';
                        this._broadcastFeedbackTimer = null;
                    }, 4000);
                }
            }
        },

        readShownBroadcastIds() {
            try {
                const raw = sessionStorage.getItem(BROADCAST_SHOWN_STORAGE_KEY);
                const parsed = raw ? JSON.parse(raw) : [];
                return Array.isArray(parsed) ? parsed.map(String) : [];
            } catch (e) {
                return [];
            }
        },

        markBroadcastShownInSession(items) {
            try {
                const existing = new Set(this.readShownBroadcastIds());
                for (const item of items) {
                    const key = String(item?.notification_id || item?.broadcast_message_id || item?.id || '');
                    if (key) {
                        existing.add(key);
                    }
                }
                sessionStorage.setItem(BROADCAST_SHOWN_STORAGE_KEY, JSON.stringify(Array.from(existing).slice(-50)));
            } catch (e) {
                // Ignore sessionStorage issues
            }
        },

        async openBroadcastById(broadcastId, notifItem = null) {
            if (!broadcastId || !this.isOnline) {
                return;
            }
            this.broadcastLoadingDetail = true;
            this.broadcastReloadOnClose = false;
            try {
                const response = await fetch(`${BROADCASTS_ENDPOINT}/${encodeURIComponent(broadcastId)}`, {
                    method: 'GET',
                    headers: { Accept: 'application/json', 'X-Requested-With': 'XMLHttpRequest' },
                    credentials: 'same-origin',
                });
                if (!response.ok) {
                    return;
                }
                const payload = await response.json().catch(() => null);
                if (payload?.broadcast) {
                    this.broadcastQueue = [payload.broadcast];
                    this.broadcastQueueIndex = 0;
                    if (typeof payload.unread_count === 'number') {
                        this.unreadCount = payload.unread_count;
                    }
                    if (notifItem && !notifItem.read_at) {
                        notifItem.read_at = payload.broadcast.read_at || new Date().toISOString();
                    }
                    window.dispatchEvent(new CustomEvent('open-modal', { detail: 'broadcast-message-modal' }));
                }
            } catch (e) {
                // Ignore
            } finally {
                this.broadcastLoadingDetail = false;
            }
        },

        async markActiveBroadcastRead() {
            const active = this.activeBroadcast;
            if (!active || !active.broadcast_message_id || !this.isOnline) {
                return;
            }
            try {
                const response = await fetch(`${BROADCASTS_ENDPOINT}/${encodeURIComponent(active.broadcast_message_id)}`, {
                    method: 'GET',
                    headers: { Accept: 'application/json', 'X-Requested-With': 'XMLHttpRequest' },
                    credentials: 'same-origin',
                });
                if (!response.ok) {
                    return;
                }
                const payload = await response.json().catch(() => null);
                if (typeof payload?.unread_count === 'number') {
                    this.unreadCount = payload.unread_count;
                }
            } catch (e) {
                // Ignore
            }
        },

        openBroadcastQueue(items, options = {}) {
            const list = Array.isArray(items) ? items.filter((i) => i && (i.body || i.title)) : [];
            if (list.length === 0) {
                return false;
            }
            let filtered = list;
            if (options.fromFlash) {
                const shown = new Set(this.readShownBroadcastIds());
                filtered = list.filter((item) => {
                    const key = String(item?.notification_id || item?.broadcast_message_id || item?.id || '');
                    return !key || !shown.has(key);
                });
                if (filtered.length === 0) {
                    return false;
                }
            }
            this.markBroadcastShownInSession(filtered);
            this.broadcastQueue = filtered;
            this.broadcastQueueIndex = 0;
            this.broadcastReloadOnClose = Boolean(options.reloadOnClose);
            window.dispatchEvent(new CustomEvent('open-modal', { detail: 'broadcast-message-modal' }));
            this.markActiveBroadcastRead();
            return true;
        },

        nextBroadcastInQueue() {
            if (!this.hasNextBroadcast) {
                this.closeBroadcastModal();
                return;
            }
            this.broadcastQueueIndex += 1;
            this.markActiveBroadcastRead();
        },

        closeBroadcastModal() {
            window.dispatchEvent(new CustomEvent('close-modal', { detail: 'broadcast-message-modal' }));
            this.onBroadcastModalClosed();
        },

        onBroadcastModalClosed() {
            const shouldReload = this.broadcastReloadOnClose;
            this.broadcastReloadOnClose = false;
            this.broadcastQueue = [];
            this.broadcastQueueIndex = 0;
            if (shouldReload) {
                setTimeout(() => window.location.reload(), 120);
            }
        },

        openNotificationsModal() {
            this.fetchNotifications();
            this.fetchNotificationPreferences();
            this.refreshPushSubscriptionState();
            window.dispatchEvent(new CustomEvent('open-modal', { detail: 'notifications-modal' }));
        },

        async installApp() {
            if (this.deferredPrompt) {
                const promptEvent = this.deferredPrompt;
                await promptEvent.prompt();
                const choice = await promptEvent.userChoice.catch(() => null);
                this.deferredPrompt = null;
                this.canPromptNative = false;
                if (choice && choice.outcome === 'accepted') {
                    this.isInstalled = true;
                }
                return;
            }

            window.dispatchEvent(new CustomEvent('open-modal', { detail: 'pwa-install-guide-modal' }));
        },

        async triggerInstall() {
            return this.installApp();
        },

        async promptInstall() {
            return this.installApp();
        },

        async copyToClipboard(text, labelKey = 'default', containerEl = null) {
            if (!text || typeof document === 'undefined') {
                return false;
            }

            let copied = false;

            if (
                typeof window !== 'undefined' &&
                window.isSecureContext === true &&
                typeof navigator !== 'undefined' &&
                navigator.clipboard &&
                typeof navigator.clipboard.writeText === 'function'
            ) {
                try {
                    await navigator.clipboard.writeText(text);
                    copied = true;
                } catch (e) {
                    copied = false;
                }
            }

            if (!copied) {
                const openDialogs = document.querySelectorAll('dialog[open]');
                const mountTarget =
                    (containerEl && containerEl instanceof HTMLElement ? containerEl : null) ||
                    (openDialogs.length > 0 ? openDialogs[openDialogs.length - 1] : null) ||
                    document.body;

                const textarea = document.createElement('textarea');
                textarea.value = text;
                textarea.setAttribute('readonly', '');
                textarea.setAttribute('aria-hidden', 'true');
                textarea.style.position = 'fixed';
                textarea.style.left = '-9999px';
                textarea.style.top = '0';
                textarea.style.opacity = '0';
                mountTarget.appendChild(textarea);
                textarea.focus({ preventScroll: true });
                textarea.select();
                textarea.setSelectionRange(0, text.length);
                try {
                    copied = document.execCommand('copy');
                } catch (e) {
                    copied = false;
                } finally {
                    if (textarea.parentNode) {
                        textarea.parentNode.removeChild(textarea);
                    }
                }
            }

            if (copied) {
                this.copiedTarget = labelKey;
                if (this._copyTimer) {
                    clearTimeout(this._copyTimer);
                }
                this._copyTimer = setTimeout(() => {
                    if (this.copiedTarget === labelKey) {
                        this.copiedTarget = null;
                    }
                    this._copyTimer = null;
                }, 2500);
            }

            return copied;
        },

        openSnapshotModal() {
            if (!this.snapshot) {
                readSnapshotFromCacheStorage().then((cached) => {
                    if (cached) {
                        this.snapshot = cached;
                    }
                });
            }
            window.dispatchEvent(new CustomEvent('open-modal', { detail: 'offline-snapshot-modal' }));
        },

        reloadToDashboard() {
            if (window.location.pathname === '/dashboard') {
                window.location.reload();
                return;
            }
            window.location.href = '/dashboard';
        },
    };

    Alpine.store('pwa', store);

    const pwaManagerFactory = () => ({
        get isOnline() {
            return Alpine.store('pwa').isOnline;
        },
        get isStandalone() {
            return Alpine.store('pwa').isStandalone;
        },
        get isSecureContext() {
            return Alpine.store('pwa').isSecureContext;
        },
        get swSupported() {
            return Alpine.store('pwa').swSupported;
        },
        get currentOrigin() {
            return Alpine.store('pwa').currentOrigin;
        },
        get chromeFlagsUrl() {
            return Alpine.store('pwa').chromeFlagsUrl;
        },
        get isAndroid() {
            return Alpine.store('pwa').isAndroid;
        },
        get isIos() {
            return Alpine.store('pwa').isIos;
        },
        get copiedTarget() {
            return Alpine.store('pwa').copiedTarget;
        },
        get canPromptNative() {
            return Alpine.store('pwa').canPromptNative;
        },
        get showInstallButton() {
            return Alpine.store('pwa').showInstallButton;
        },
        get snapshot() {
            return Alpine.store('pwa').snapshot;
        },
        get syncingSnapshot() {
            return Alpine.store('pwa').syncingSnapshot;
        },
        get unreadCount() {
            return Alpine.store('pwa').unreadCount;
        },
        get notifications() {
            return Alpine.store('pwa').notifications;
        },
        get isPushSubscribed() {
            return Alpine.store('pwa').isPushSubscribed;
        },
        init() {
            Alpine.store('pwa').init();
        },
        syncSnapshot() {
            return Alpine.store('pwa').syncSnapshot();
        },
        fetchNotifications() {
            return Alpine.store('pwa').fetchNotifications();
        },
        togglePushSubscription() {
            return Alpine.store('pwa').togglePushSubscription();
        },
        sendTestNotification() {
            return Alpine.store('pwa').sendTestNotification();
        },
        markNotificationRead(item) {
            return Alpine.store('pwa').markNotificationRead(item);
        },
        markAllNotificationsRead() {
            return Alpine.store('pwa').markAllNotificationsRead();
        },
        openNotificationsModal() {
            return Alpine.store('pwa').openNotificationsModal();
        },
        installApp() {
            return Alpine.store('pwa').installApp();
        },
        triggerInstall() {
            return Alpine.store('pwa').triggerInstall();
        },
        promptInstall() {
            return Alpine.store('pwa').promptInstall();
        },
        copyToClipboard(text, labelKey, containerEl) {
            return Alpine.store('pwa').copyToClipboard(text, labelKey, containerEl);
        },
        openSnapshotModal() {
            return Alpine.store('pwa').openSnapshotModal();
        },
        reloadToDashboard() {
            return Alpine.store('pwa').reloadToDashboard();
        },
    });

    if (typeof window !== 'undefined') {
        window.pwaManager = pwaManagerFactory;
    }

    Alpine.data('pwaManager', pwaManagerFactory);
}
