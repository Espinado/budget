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
        this.listeners = {};
        this.files = [];
    }

    setAttribute(name, value) {
        this.attributes[name] = String(value);
    }

    getAttribute(name) {
        return Object.hasOwn(this.attributes, name) ? this.attributes[name] : null;
    }

    closest(selector) {
        let node = this;

        while (node) {
            if (node.matches(selector)) {
                return node;
            }

            node = node.parent;
        }

        return null;
    }

    matches(selector) {
        return selector.split(',').map((part) => part.trim()).some((part) => {
            if (part === '[data-offline-allow]') {
                return Object.hasOwn(this.attributes, 'data-offline-allow');
            }

            if (part === '[wire\\:click]') {
                return Object.hasOwn(this.attributes, 'wire:click');
            }

            if (part === '[wire\\:submit]') {
                return Object.hasOwn(this.attributes, 'wire:submit');
            }

            if (part === 'button[type="submit"]') {
                return this.attributes.type === 'submit';
            }

            if (part.startsWith('form[action$=')) {
                return this.id === 'logout-form';
            }

            if (part.startsWith('#')) {
                return this.id === part.slice(1);
            }

            return false;
        });
    }

    addEventListener(type, listener) {
        this.listeners[type] = this.listeners[type] || [];
        this.listeners[type].push(listener);
    }

    click() {
        const event = {
            target: this,
            defaultPrevented: false,
            preventDefault() {
                this.defaultPrevented = true;
            },
            stopPropagation() {},
        };

        for (const listener of this.documentClickListeners || []) {
            listener(event);
        }

        this.clicked = (this.clicked || 0) + 1;
        this.lastClickPrevented = event.defaultPrevented;
    }

    focus() {}

    replaceChildren() {
        this.childElementCount = 0;
    }

    appendChild() {
        this.childElementCount += 1;
    }
}

function createHarness(probe) {
    const nodes = {};
    const documentClickListeners = [];

    function node(id, hidden = false) {
        const element = new FakeElement(id);
        element.hidden = hidden;
        element.documentClickListeners = documentClickListeners;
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
    });
    node('budget-offline');
    const note = node('budget-snapshot-note', true);
    const panel = node('budget-draft-panel', true);
    node('budget-draft-list');
    const form = node('budget-draft-form', true);
    node('budget-draft-category');
    node('budget-draft-account');
    node('budget-draft-recent');
    node('budget-draft-date');
    node('budget-draft-line-wrap', true);
    node('budget-draft-line');
    node('budget-draft-amount');
    node('budget-draft-error', true);
    node('budget-draft-receipt');

    const expense = node('add-expense');
    expense.setAttribute('wire:click', "openQuick('expense')");

    const document = {
        hidden: false,
        getElementById(id) {
            return nodes[id] || null;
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
            programOnline: probe,
        },
    };
    context.window = context;
    context.globalThis = context;
    vm.createContext(context);
    vm.runInContext(source, context);

    return { note, panel, form, expense };
}

let resolveProbe;
let pendingCalls = 0;
const pendingProbe = () => {
    pendingCalls += 1;

    if (pendingCalls === 1) {
        return new Promise((resolve) => {
            resolveProbe = resolve;
        });
    }

    return Promise.resolve(false);
};

const pending = createHarness(pendingProbe);

assert(pending.note.hidden === true, 'pending probe: offline note must stay hidden');
assert(pending.panel.hidden === true, 'pending probe: draft panel must stay hidden');

pending.expense.click();

assert(pending.expense.lastClickPrevented === true, 'pending probe: expense tap must not go through as a normal request');
assert(pending.form.hidden === true, 'pending probe: draft form waits for the probe instead of flashing open');
assert(pending.note.hidden === true, 'pending probe: expense tap must not show the offline note');

resolveProbe(false);
await Promise.resolve();
await Promise.resolve();
await new Promise((resolve) => setTimeout(resolve, 1000));

assert(pending.form.hidden === false, 'failed probe: expense tap must open the offline draft form');
assert(pending.note.hidden === false, 'failed probe: offline note may appear after the site does not answer');

let resolveOnline;
const onlineHarness = createHarness(() => new Promise((resolve) => {
    resolveOnline = resolve;
}));

onlineHarness.expense.click();
assert(onlineHarness.expense.lastClickPrevented === true, 'pending online probe: expense tap is held');
assert(onlineHarness.form.hidden === true, 'pending online probe: draft form stays closed');
assert(onlineHarness.note.hidden === true, 'pending online probe: offline note stays hidden');

resolveOnline(true);
await Promise.resolve();
await Promise.resolve();
await new Promise((resolve) => setTimeout(resolve, 0));

assert(onlineHarness.expense.clicked === 2, 'successful probe: held expense tap is replayed for the normal form');
assert(onlineHarness.expense.lastClickPrevented === false, 'successful probe: replayed tap is not intercepted');
assert(onlineHarness.form.hidden === true, 'successful probe: offline draft form stays closed');
assert(onlineHarness.note.hidden === true, 'successful probe: offline note stays hidden');

console.log('offline-budget pending check passed');
