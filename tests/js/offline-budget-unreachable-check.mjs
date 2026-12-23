import { readFileSync } from 'node:fs';
import { dirname, join } from 'node:path';
import { fileURLToPath } from 'node:url';
import vm from 'node:vm';

const root = join(dirname(fileURLToPath(import.meta.url)), '..', '..');
const source = readFileSync(join(root, 'public', 'offline-budget.js'), 'utf8');

function assert(condition, message) {
    if (!condition) {
        throw new Error(message);
    }
}

class FakeElement {
    constructor(id = '') {
        this.id = id;
        this.hidden = false;
        this.textContent = '';
        this.value = '';
        this.options = [];
        this.childElementCount = 0;
        this.attributes = {};
        this.parent = null;
        this.files = [];
    }

    setAttribute(name, value) {
        this.attributes[name] = String(value);
    }

    getAttribute(name) {
        return Object.hasOwn(this.attributes, name) ? this.attributes[name] : null;
    }

    closest(selector) {
        if (selector.split(',').some((part) => part.trim() === '#' + this.id)) {
            return this;
        }

        return this.parent ? this.parent.closest(selector) : null;
    }

    addEventListener() {}

    focus() {}

    replaceChildren() {
        this.childElementCount = 0;
    }

    appendChild() {
        this.childElementCount += 1;
    }
}

function createHarness(fetchImpl) {
    const nodes = {};
    const interceptors = [];
    const documentClickListeners = [];

    function node(id, hidden = false) {
        const element = new FakeElement(id);
        element.hidden = hidden;
        nodes[id] = element;

        return element;
    }

    const catalog = node('budget-offline-catalog');
    catalog.textContent = JSON.stringify({
        user_id: 7,
        labels: { offline: 'offline-note' },
        categories: [],
        accounts: [],
        lines: [],
        accept_url: '/budget/expense-drafts',
    });
    node('budget-offline');
    const note = node('budget-snapshot-note', true);
    const panel = node('budget-draft-panel', true);
    node('budget-draft-list');
    node('budget-draft-form', true);
    node('budget-draft-category');
    node('budget-draft-account');
    node('budget-draft-recent');
    node('budget-draft-date');
    node('budget-draft-line-wrap', true);
    node('budget-draft-line');
    node('budget-draft-amount');
    node('budget-draft-error', true);
    node('budget-draft-receipt');
    const send = node('budget-draft-send');

    const document = {
        hidden: false,
        cookie: '',
        getElementById(id) {
            return nodes[id] || null;
        },
        querySelector() {
            return { content: 'csrf' };
        },
        addEventListener(type, listener) {
            if (type === 'click') {
                documentClickListeners.push(listener);
            }
        },
        createElement() {
            return new FakeElement();
        },
    };

    const store = new Map();
    const livewire = {
        interceptRequest(callback) {
            interceptors.push(callback);
        },
    };
    const context = {
        console,
        document,
        localStorage: {
            getItem(key) {
                return store.has(key) ? store.get(key) : null;
            },
            setItem(key, value) {
                store.set(key, String(value));
            },
        },
        navigator: { onLine: true },
        performance: {
            getEntriesByType() {
                return [{ transferSize: 1200 }];
            },
        },
        window: null,
        Element: FakeElement,
        Livewire: livewire,
        FormData: class {
            append() {}
        },
        fetch: fetchImpl,
        addEventListener() {},
        setTimeout,
        clearTimeout,
        setInterval() {
            return 0;
        },
        crypto: { randomUUID: () => 'draft-key' },
        FamilyMoneySiteReachable: {
            browserOffline() {
                return false;
            },
            gatewayUnavailable(status) {
                return status === 502 || status === 503 || status === 504;
            },
            async programOnline() {
                return true;
            },
        },
        clickSend() {
            const event = {
                target: send,
                preventDefault() {},
                stopPropagation() {},
            };

            for (const listener of documentClickListeners) {
                listener(event);
            }
        },
    };
    context.window = context;
    context.globalThis = context;
    vm.createContext(context);
    vm.runInContext(source, context);

    return { note, panel, interceptors, store, clickSend: context.clickSend };
}

async function settle() {
    await Promise.resolve();
    await Promise.resolve();
    await new Promise((resolve) => setTimeout(resolve, 0));
}

function armInterceptor(harness) {
    const hooks = { onError: null, onFailure: null };
    harness.interceptors[0]({
        onError(callback) {
            hooks.onError = callback;
        },
        onFailure(callback) {
            hooks.onFailure = callback;
        },
    });

    return hooks;
}

const okFetch = async () => ({ ok: true, status: 200, json: async () => ({}) });

const livewireHarness = createHarness(okFetch);
await settle();
assert(livewireHarness.note.hidden === true, 'online probe: offline note stays hidden');
assert(livewireHarness.interceptors.length === 1, 'Livewire requests are watched');

const livewireHooks = armInterceptor(livewireHarness);
livewireHooks.onError({ response: { status: 500 } });
assert(livewireHarness.note.hidden === true, 'application 500: offline note stays hidden');
assert(livewireHarness.panel.hidden === true, 'application 500: draft panel stays hidden');

livewireHooks.onFailure({ error: new TypeError('Failed to fetch') });
assert(livewireHarness.note.hidden === false, 'failed Livewire request: offline note appears');
assert(livewireHarness.panel.hidden === false, 'failed Livewire request: draft panel appears');

const gatewayHarness = createHarness(okFetch);
await settle();
const gatewayHooks = armInterceptor(gatewayHarness);
gatewayHooks.onError({ response: { status: 503 } });
assert(gatewayHarness.note.hidden === false, 'Livewire 503: offline note appears');
assert(gatewayHarness.panel.hidden === false, 'Livewire 503: draft panel appears');

const draftHarness = createHarness(async () => {
    throw new TypeError('Failed to fetch');
});
await settle();
draftHarness.store.set('fm-expense-drafts:7', JSON.stringify([{
    client_key: 'shop-1',
    amount: '4,50',
    category_id: 1,
    category_name: 'Питание',
    account_id: 1,
    account_name: 'Наличные',
    occurred_on: '18/10/2026',
}]));
draftHarness.clickSend();
await settle();
assert(draftHarness.note.hidden === false, 'failed draft send: offline note appears');
assert(draftHarness.panel.hidden === false, 'failed draft send: draft panel appears');

const draftGateway = createHarness(async () => ({
    ok: false,
    status: 502,
    json: async () => ({}),
}));
await settle();
draftGateway.store.set('fm-expense-drafts:7', JSON.stringify([{
    client_key: 'shop-2',
    amount: '4,50',
    category_id: 1,
    category_name: 'Питание',
    account_id: 1,
    account_name: 'Наличные',
    occurred_on: '18/10/2026',
}]));
draftGateway.clickSend();
await settle();
assert(draftGateway.note.hidden === false, 'draft gateway 502: offline note appears');

const draftError = createHarness(async () => ({
    ok: false,
    status: 500,
    json: async () => ({ message: 'server-error' }),
}));
await settle();
draftError.store.set('fm-expense-drafts:7', JSON.stringify([{
    client_key: 'shop-3',
    amount: '4,50',
    category_id: 1,
    category_name: 'Питание',
    account_id: 1,
    account_name: 'Наличные',
    occurred_on: '18/10/2026',
}]));
draftError.clickSend();
await settle();
assert(draftError.note.hidden === true, 'draft application 500: offline note stays hidden');

console.log('offline-budget unreachable check passed');
