(function () {
    const enabledMeta = document.querySelector('meta[name="payment-reminders-enabled"]');
    const vapidMeta = document.querySelector('meta[name="vapid-public-key"]');

    if (!enabledMeta) {
        return;
    }

    const statusNode = () => document.getElementById('payment-reminders-status');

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
        return (document.getElementById('settings-reminders')?.dataset.vapidPublicKey || vapidMeta?.content || '').trim();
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

    async function subscribeWhenAllowed(askPermission) {
        if (enabledMeta.content !== '1') {
            return;
        }

        if (!('serviceWorker' in navigator) || !('PushManager' in window) || !('Notification' in window)) {
            showStatus('Этот браузер не умеет присылать уведомления.');

            return;
        }

        const key = vapidPublicKey();

        if (key === '') {
            showStatus('Уведомления разрешены, но сервер ещё не готов их отправлять.');

            return;
        }

        let permission = Notification.permission;

        if (permission === 'default' && askPermission) {
            permission = await Notification.requestPermission();
        }

        if (permission !== 'granted') {
            if (askPermission) {
                showStatus('Телефон или браузер не разрешил уведомления.');
            }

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

    async function unsubscribeThisDevice() {
        if (!('serviceWorker' in navigator) || !('PushManager' in window)) {
            return;
        }

        const registration = await navigator.serviceWorker.ready;
        const subscription = await registration.pushManager.getSubscription();
        await dropSubscription(subscription);
        showStatus('');
    }

    document.addEventListener('livewire:init', () => {
        Livewire.on('payment-reminders-enabled', () => {
            enabledMeta.content = '1';
            subscribeWhenAllowed(true).catch(() => {
                showStatus('Не удалось сохранить устройство для уведомлений.');
            });
        });

        Livewire.on('payment-reminders-disabled', () => {
            enabledMeta.content = '0';
            unsubscribeThisDevice().catch(() => {});
        });
    });

    if (enabledMeta.content === '1' && 'Notification' in window) {
        window.addEventListener('load', () => {
            const onSettings = document.getElementById('settings-reminders') !== null;
            const askPermission = onSettings && Notification.permission === 'default';

            subscribeWhenAllowed(askPermission).catch(() => {});
        });
    }
})();
