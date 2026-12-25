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
        this.disabled = false;
        this.textContent = '';
        this.attributes = {};
        this.parent = null;
    }

    setAttribute(name, value) {
        this.attributes[name] = String(value);
    }

    getAttribute(name) {
        return Object.hasOwn(this.attributes, name) ? this.attributes[name] : null;
    }

    hasAttribute(name) {
        return Object.hasOwn(this.attributes, name);
    }

    removeAttribute(name) {
        delete this.attributes[name];
    }

    closest(selector) {
        if (selector.split(',').some((part) => part.trim() === '#' + this.id)) {
            return this;
        }

        return this.parent ? this.parent.closest(selector) : null;
    }

    replaceChildren() {}

    appendChild() {}

    matches(selector) {
        return selector.split(',').map((part) => part.trim()).some((part) => {
            if (part === '[wire\\:click]') {
                return Object.hasOwn(this.attributes, 'wire:click');
            }

            if (part.startsWith('#')) {
                return this.id === part.slice(1);
            }

            return false;
        });
    }
}

function createHarness(options) {
    const nodes = {};
    const extras = [];
    const windowListeners = {};
    const documentListeners = {};

    function node(id, hidden = false) {
        const element = new FakeElement(id);
        element.hidden = hidden;
        nodes[id] = element;

        return element;
    }

    const catalog = node('budget-offline-catalog');
    catalog.textContent = JSON.stringify({
        user_id: 7,
        labels: { offline: 'offline-note', need_connection: 'need-connection' },
        categories: [],
        accounts: [],
        lines: [],
    });
    node('budget-offline');
    const note = node('budget-snapshot-note', true);
    node('budget-draft-panel', true);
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

    const pay = new FakeElement('credit-pay');
    pay.setAttribute('wire:click', 'pay');
    extras.push(pay);

    const document = {
        hidden: false,
        visibilityState: 'visible',
        getElementById(id) {
            return nodes[id] || extras.find((item) => item.id === id) || null;
        },
        querySelector(selector) {
            return this.querySelectorAll(selector)[0] || null;
        },
        querySelectorAll(selector) {
            return [...Object.values(nodes), ...extras].filter((element) => element.matches(selector));
        },
        addEventListener(type, listener) {
            documentListeners[type] = documentListeners[type] || [];
            documentListeners[type].push(listener);
        },
        createElement() {
            return new FakeElement();
        },
    };

    const store = new Map();
    const navigator = { onLine: options.onLine !== false };
    let probeCalls = 0;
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
        navigator,
        performance: {
            getEntriesByType() {
                return [{ transferSize: options.transferSize ?? 0 }];
            },
        },
        window: null,
        Element: FakeElement,
        addEventListener(type, listener) {
            windowListeners[type] = windowListeners[type] || [];
            windowListeners[type].push(listener);
        },
        setTimeout,
        clearTimeout,
        setInterval() {
            return 0;
        },
        crypto: { randomUUID: () => 'draft-key' },
        FamilyMoneySiteReachable: {
            browserOffline() {
                return navigator.onLine === false;
            },
            async programOnline() {
                probeCalls += 1;

                return options.probe(probeCalls, navigator);
            },
        },
    };
    context.window = context;
    context.globalThis = context;
    vm.createContext(context);
    vm.runInContext(source, context);

    return {
        note,
        pay,
        navigator,
        windowListeners,
        probeCalls() {
            return probeCalls;
        },
        pageshow() {
            for (const listener of windowListeners.pageshow || []) {
                listener({ persisted: true });
            }
        },
    };
}

async function wait(ms) {
    await new Promise((resolve) => setTimeout(resolve, ms));
}

const restored = createHarness({
    transferSize: 0,
    onLine: true,
    probe: async () => true,
});

assert((restored.windowListeners.pageshow || []).length === 1, 'wake restore: pageshow listener is registered');
await wait(50);
assert(restored.note.hidden === true, 'cached restore: successful probe hides the offline note without reload');
assert(restored.pay.disabled === false, 'cached restore: successful probe unlocks a server action without reload');

const briefOffline = createHarness({
    transferSize: 1200,
    onLine: false,
    probe: async () => true,
});
await wait(50);
assert(briefOffline.note.hidden === true, 'brief navigator.onLine false: offline note stays hidden while wake retries');
assert(briefOffline.pay.disabled === false, 'brief navigator.onLine false: successful probe keeps a server action available');
briefOffline.navigator.onLine = true;
await wait(500);
assert(briefOffline.note.hidden === true, 'brief navigator.onLine false: later successful probe keeps the plan online');
assert(briefOffline.pay.disabled === false, 'brief navigator.onLine false: server action stays available after the retry');

const stuckFlag = createHarness({
    transferSize: 1200,
    onLine: false,
    probe: async () => true,
});
await wait(50);
assert(stuckFlag.note.hidden === true, 'stuck navigator.onLine false: successful probe hides the offline note');
assert(stuckFlag.pay.disabled === false, 'stuck navigator.onLine false: successful probe unlocks a server action');
assert(stuckFlag.probeCalls() >= 1, 'stuck navigator.onLine false: the site is probed even when the flag stays false');

let failThenSucceed = 0;
const retried = createHarness({
    transferSize: 1200,
    onLine: true,
    probe: async () => {
        failThenSucceed += 1;

        return failThenSucceed > 1;
    },
});
await wait(50);
assert(retried.note.hidden === true, 'first probe failure: offline note stays hidden during the wake retry');
await wait(500);
assert(retried.note.hidden === true, 'first probe failure: retry success keeps the plan online');
assert(retried.probeCalls() >= 2, 'first probe failure: wake path probes again');

const unreachable = createHarness({
    transferSize: 0,
    onLine: true,
    probe: async () => false,
});
await wait(1000);
assert(unreachable.note.hidden === false, 'unreachable server: offline note appears after wake retries fail');
assert(unreachable.pay.disabled === true, 'unreachable server: server action stays locked');

unreachable.pageshow();
await wait(1000);
assert(unreachable.note.hidden === false, 'persisted pageshow: unreachable server stays offline after another failed probe');

const recovered = createHarness({
    transferSize: 0,
    onLine: true,
    probe: async (calls) => calls > 3,
});
await wait(1000);
assert(recovered.note.hidden === false, 'cached restore: failed wake probes show offline');
recovered.pageshow();
await wait(100);
assert(recovered.note.hidden === true, 'persisted pageshow: successful probe clears the cached offline lock without reload');
assert(recovered.pay.disabled === false, 'persisted pageshow: successful probe unlocks a server action without reload');

console.log('offline-budget wake check passed');
