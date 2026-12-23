(function () {
    const enabledMeta = document.querySelector('meta[name="payment-reminders-enabled"]');
    const vapidMeta = document.querySelector('meta[name="vapid-public-key"]');

    if (!enabledMeta) {
        return;
    }

    const deniedCopy = 'Телефон или браузер запретил уведомления. Программа не может включить их сама. Разрешите уведомления в настройках телефона или браузера.';

    const statusNode = () => document.getElementById('payment-reminders-status');
    const switchNode = () => document.getElementById('payment-reminders-switch');
    const settingsNode = () => document.getElementById('settings-reminders');

    function copy(metaName, fallback) {
        return document.querySelector('meta[name="' + metaName + '"]')?.content || fallback;
    }

    function showStatus(text) {
        const node = statusNode();

        if (!node) {
            return;
        }

        node.hidden = text === '';
        node.textContent = text;
    }

    function csrfToken() {
        return document.querySelector('meta[name="csrf-token"]')?.content || '';
    }

    function vapidPublicKey() {
        return (settingsNode()?.dataset.vapidPublicKey || vapidMeta?.content || '').trim();
    }

    function appAllowsNotifications() {
        return enabledMeta.content === '1';
    }

    function phonePermission() {
        if (!('Notification' in window)) {
            return 'unsupported';
        }

        return Notification.permission;
    }

    function applySwitch(permission) {
        const input = switchNode();

        if (!input) {
            return;
        }

        const appOn = appAllowsNotifications();
        const blocked = permission === 'denied';
        const on = appOn && !blocked;

        input.checked = on;
        input.disabled = blocked;
        input.setAttribute('aria-checked', on ? 'true' : 'false');
        input.setAttribute('aria-disabled', blocked ? 'true' : 'false');

        if (blocked) {
            showStatus(copy('notification-copy-denied', deniedCopy));
        }
    }

    function urlBase64ToUint8Array(value) {
        const padding = '='.repeat((4 - (value.length % 4)) % 4);
        const base64 = (value + padding).replace(/-/g, '+').replace(/_/g, '/');
        const raw = window.atob(base64);
        const output = new Uint8Array(raw.length);

        for (let i = 0; i < raw.length; i++) {
            output[i] = raw.charCodeAt(i);
        }

        return output;
    }

    async function saveSubscription(subscription) {
        const json = subscription.toJSON();

        await fetch('/push/subscriptions', {
            method: 'POST',
            credentials: 'same-origin',
            headers: {
                Accept: 'application/json',
                'Content-Type': 'application/json',
                'X-CSRF-TOKEN': csrfToken(),
                'X-Requested-With': 'XMLHttpRequest',
            },
            body: JSON.stringify({
                channel: 'web',
                endpoint: json.endpoint,
                keys: json.keys,
                content_encoding: (PushManager.supportedContentEncodings || ['aes128gcm'])[0],
            }),
        });
    }

    async function dropSubscription(subscription) {
        if (!subscription) {
            return;
        }

        const endpoint = subscription.endpoint;
        await subscription.unsubscribe().catch(() => {});
        await fetch('/push/subscriptions', {
            method: 'DELETE',
            credentials: 'same-origin',
            headers: {
                Accept: 'application/json',
                'Content-Type': 'application/json',
                'X-CSRF-TOKEN': csrfToken(),
                'X-Requested-With': 'XMLHttpRequest',
            },
            body: JSON.stringify({ channel: 'web', endpoint }),
        }).catch(() => {});
    }

    async function currentSubscription() {
        if (!('serviceWorker' in navigator) || !('PushManager' in window)) {
            return null;
        }

        const registration = await navigator.serviceWorker.ready;

        return registration.pushManager.getSubscription();
    }

    async function subscribeWhenAllowed() {
        if (!appAllowsNotifications()) {
            return;
        }

        if (!('serviceWorker' in navigator) || !('PushManager' in window) || !('Notification' in window)) {
            showStatus(copy('notification-copy-unsupported', 'Этот браузер не умеет присылать уведомления.'));

            return;
        }

        const key = vapidPublicKey();

        if (key === '') {
            showStatus(copy('notification-copy-server', 'Уведомления разрешены, но сервер ещё не готов их отправлять.'));

            return;
        }

        if (Notification.permission !== 'granted') {
            return;
        }

        const registration = await navigator.serviceWorker.ready;
        const existing = await registration.pushManager.getSubscription();
        const subscription = existing || await registration.pushManager.subscribe({
            userVisibleOnly: true,
            applicationServerKey: urlBase64ToUint8Array(key),
        });

        await saveSubscription(subscription);
        showStatus('');
    }

    async function unsubscribeThisDevice(clearStatus) {
        const subscription = await currentSubscription();
        await dropSubscription(subscription);

        if (clearStatus !== false) {
            showStatus('');
        }
    }

    async function requestPermissionIfNeeded() {
        if (!appAllowsNotifications() || phonePermission() !== 'default') {
            return phonePermission();
        }

        return Notification.requestPermission();
    }

    async function syncWithPhonePermission(options) {
        const askPermission = Boolean(options && options.askPermission);
        let permission = phonePermission();

        if (permission === 'unsupported') {
            applySwitch(permission);

            return permission;
        }

        if (askPermission && appAllowsNotifications() && permission === 'default') {
            permission = await requestPermissionIfNeeded();
        }

        applySwitch(permission);

        if (permission === 'denied') {
            await unsubscribeThisDevice(false);
            showStatus(copy('notification-copy-denied', deniedCopy));

            return permission;
        }

        if (permission === 'granted' && appAllowsNotifications()) {
            await subscribeWhenAllowed();

            return permission;
        }

        if (!appAllowsNotifications() || permission !== 'granted') {
            const input = switchNode();

            if (input && permission !== 'denied') {
                showStatus('');
            }
        }

        return permission;
    }

    function onSettingsPage() {
        return settingsNode() !== null;
    }

    document.addEventListener('livewire:init', () => {
        Livewire.on('payment-reminders-enabled', () => {
            enabledMeta.content = '1';
            syncWithPhonePermission({ askPermission: true }).catch(() => {
                showStatus(copy('notification-copy-save-failed', 'Не удалось сохранить устройство для уведомлений.'));
            });
        });

        Livewire.on('payment-reminders-disabled', () => {
            enabledMeta.content = '0';
            applySwitch(phonePermission());
            unsubscribeThisDevice().catch(() => {});
        });

        if (typeof Livewire.hook === 'function') {
            Livewire.hook('morphed', () => {
                applySwitch(phonePermission());
            });
        }
    });

    document.addEventListener('click', (event) => {
        const input = switchNode();

        if (!input || event.target !== input) {
            return;
        }

        if (phonePermission() !== 'denied') {
            return;
        }

        event.preventDefault();
        event.stopPropagation();
        applySwitch('denied');
        showStatus(copy('notification-copy-denied', deniedCopy));
    }, true);

    function startSync(askPermission) {
        syncWithPhonePermission({ askPermission }).catch(() => {});
    }

    if ('Notification' in window) {
        const boot = () => startSync(onSettingsPage() && appAllowsNotifications() && Notification.permission === 'default');

        if (document.readyState === 'complete') {
            boot();
        } else {
            window.addEventListener('load', boot);
        }

        document.addEventListener('visibilitychange', () => {
            if (!document.hidden) {
                startSync(false);
            }
        });

        window.addEventListener('pageshow', () => {
            startSync(false);
        });
    }

    window.FamilyMoneyPushReminders = {
        syncWithPhonePermission,
        phonePermission,
        applySwitch,
    };
})();
