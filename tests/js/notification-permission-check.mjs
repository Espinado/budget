import { readFileSync } from 'node:fs';
import { dirname, join } from 'node:path';
import { fileURLToPath } from 'node:url';
import vm from 'node:vm';

const root = join(dirname(fileURLToPath(import.meta.url)), '..', '..');
const source = readFileSync(join(root, 'public', 'push-reminders.js'), 'utf8');
const deniedCopy = 'Телефон или браузер запретил уведомления. Программа не может включить их сама. Разрешите уведомления в настройках телефона или браузера.';

function assert(condition, message) {
    if (!condition) {
        throw new Error(message);
    }
}

function createHarness(initialPermission) {
    const listeners = { document: {}, window: {} };
    const fetchCalls = [];
    const subscription = {
        endpoint: 'https://push.example/phone',
        unsubscribed: false,
        toJSON() {
            return {
                endpoint: this.endpoint,
                keys: { p256dh: 'public-key', auth: 'auth-token' },
            };
        },
        async unsubscribe() {
            this.unsubscribed = true;
            harness.subscription = null;
            harness.dropped = true;
        },
    };

    const nodes = {
        'payment-reminders-status': {
            hidden: true,
            textContent: '',
        },
        'payment-reminders-switch': {
            checked: true,
            disabled: false,
            attributes: {},
            setAttribute(name, value) {
                this.attributes[name] = value;
            },
        },
        'settings-reminders': {
            dataset: { vapidPublicKey: 'AAAA' },
        },
    };

    const metas = {
        'meta[name="payment-reminders-enabled"]': { content: '1' },
        'meta[name="vapid-public-key"]': { content: 'AAAA' },
        'meta[name="csrf-token"]': { content: 'token' },
        'meta[name="notification-copy-denied"]': { content: deniedCopy },
        'meta[name="notification-copy-unsupported"]': { content: 'Этот браузер не умеет присылать уведомления.' },
        'meta[name="notification-copy-server"]': { content: 'Уведомления разрешены, но сервер ещё не готов их отправлять.' },
        'meta[name="notification-copy-save-failed"]': { content: 'Не удалось сохранить устройство для уведомлений.' },
    };

    const notification = {
        permission: initialPermission,
        requestCount: 0,
        async requestPermission() {
            this.requestCount += 1;
            this.permission = harness.nextPermissionAfterAsk ?? this.permission;

            return this.permission;
        },
    };

    const harness = {
        subscription,
        dropped: false,
        nextPermissionAfterAsk: null,
        fetchCalls,
        notification,
        nodes,
        context: null,
    };

    const document = {
        readyState: 'loading',
        hidden: false,
        querySelector(selector) {
            return metas[selector] || null;
        },
        getElementById(id) {
            return nodes[id] || null;
        },
        addEventListener(name, handler) {
            listeners.document[name] = handler;
        },
    };

    const context = {
        AbortController,
        Date,
        Error,
        Promise,
        Uint8Array,
        atob,
        clearTimeout,
        console,
        document,
        fetch: async (url, options = {}) => {
            fetchCalls.push({ url: String(url), method: options.method || 'GET', body: options.body || '' });

            return { ok: true };
        },
        navigator: {
            serviceWorker: {
                ready: Promise.resolve({
                    pushManager: {
                        async getSubscription() {
                            return harness.subscription;
                        },
                        async subscribe() {
                            harness.subscription = subscription;
                            subscription.unsubscribed = false;

                            return subscription;
                        },
                    },
                }),
            },
        },
        Notification: notification,
        PushManager: { supportedContentEncodings: ['aes128gcm'] },
        setTimeout,
        window: null,
    };

    context.window = context;
    context.window.atob = atob;
    context.window.addEventListener = (name, handler) => {
        listeners.window[name] = handler;
    };
    context.addEventListener = context.window.addEventListener;
    context.globalThis = context;

    vm.createContext(context);
    vm.runInContext(source, context);

    harness.context = context;
    harness.listeners = listeners;

    return harness;
}

const granted = createHarness('granted');
await granted.context.FamilyMoneyPushReminders.syncWithPhonePermission({ askPermission: false });

assert(granted.nodes['payment-reminders-switch'].checked === true, 'granted: the switch stays on');
assert(granted.nodes['payment-reminders-switch'].disabled === false, 'granted: the switch stays usable');
assert(granted.fetchCalls.some((call) => call.method === 'POST' && call.url === '/push/subscriptions'), 'granted: this device can subscribe');
assert(granted.notification.requestCount === 0, 'granted: the phone is not asked again');

const unanswered = createHarness('default');
unanswered.nextPermissionAfterAsk = 'granted';
await unanswered.context.FamilyMoneyPushReminders.syncWithPhonePermission({ askPermission: true });

assert(unanswered.notification.requestCount === 1, 'default: the phone is asked when the switch is on');
assert(unanswered.nodes['payment-reminders-switch'].checked === true, 'default then granted: the switch stays on');
assert(unanswered.fetchCalls.some((call) => call.method === 'POST'), 'default then granted: this device subscribes');

const denied = createHarness('denied');
await denied.context.FamilyMoneyPushReminders.syncWithPhonePermission({ askPermission: true });

assert(denied.nodes['payment-reminders-switch'].checked === false, 'denied: the switch shows off');
assert(denied.nodes['payment-reminders-switch'].disabled === true, 'denied: the switch is blocked');
assert(denied.nodes['payment-reminders-status'].hidden === false, 'denied: the status is visible');
assert(denied.nodes['payment-reminders-status'].textContent === deniedCopy, 'denied: the app says the phone forbade notifications');
assert(denied.dropped === true, 'denied: the stored device subscription is dropped');
assert(denied.fetchCalls.some((call) => call.method === 'DELETE' && call.url === '/push/subscriptions'), 'denied: the stored subscription is removed');
assert(denied.notification.requestCount === 0, 'denied: the app cannot ask the phone again');

const later = createHarness('granted');
await later.context.FamilyMoneyPushReminders.syncWithPhonePermission({ askPermission: false });
assert(later.nodes['payment-reminders-switch'].checked === true, 'later change: the switch starts on after grant');

later.notification.permission = 'denied';
later.dropped = false;
later.subscription = {
    endpoint: 'https://push.example/phone',
    unsubscribed: false,
    toJSON() {
        return {
            endpoint: this.endpoint,
            keys: { p256dh: 'public-key', auth: 'auth-token' },
        };
    },
    async unsubscribe() {
        this.unsubscribed = true;
        later.subscription = null;
        later.dropped = true;
    },
};
later.fetchCalls.length = 0;
await later.context.FamilyMoneyPushReminders.syncWithPhonePermission({ askPermission: false });

assert(later.nodes['payment-reminders-switch'].checked === false, 'later deny: the switch turns off');
assert(later.nodes['payment-reminders-status'].textContent === deniedCopy, 'later deny: the app says the phone forbade notifications');
assert(later.dropped === true, 'later deny: the stored device subscription is dropped');
assert(later.fetchCalls.some((call) => call.method === 'DELETE'), 'later deny: the stored subscription is removed');

later.notification.permission = 'granted';
later.fetchCalls.length = 0;
await later.context.FamilyMoneyPushReminders.syncWithPhonePermission({ askPermission: false });

assert(later.nodes['payment-reminders-switch'].checked === true, 'later grant: the switch can turn on again');
assert(later.nodes['payment-reminders-switch'].disabled === false, 'later grant: the switch is usable again');
assert(later.fetchCalls.some((call) => call.method === 'POST'), 'later grant: this device subscribes again');

console.log('notification permission check passed');
