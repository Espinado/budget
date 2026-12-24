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

class FakeClassList {
    constructor(owner) {
        this.owner = owner;
    }

    contains(name) {
        return String(this.owner.className || '').split(/\s+/).includes(name);
    }
}

class FakeElement {
    constructor(id = '') {
        this.id = id;
        this.hidden = false;
        this.disabled = false;
        this.textContent = '';
        this.value = '';
        this.className = '';
        this.options = [];
        this.childElementCount = 0;
        this.attributes = {};
        this.parent = null;
        this.children = [];
        this.nextElementSibling = null;
        this.files = [];
        this.classList = new FakeClassList(this);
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

            if (part === '.budget-line-actions') {
                return String(this.className || '').split(/\s+/).includes('budget-line-actions');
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

    querySelector(selector) {
        if (selector === '.offline-need-connection') {
            return this.children.find((child) => child.classList.contains('offline-need-connection')) || null;
        }

        return null;
    }

    insertAdjacentElement(_position, element) {
        element.parent = this.parent;
        this.nextElementSibling = element;
        this.parent?.children.push(element);
    }

    remove() {
        if (this.parent) {
            this.parent.children = this.parent.children.filter((child) => child !== this);
        }
    }

    addEventListener() {}

    focus() {}

    replaceChildren() {
        this.childElementCount = 0;
    }

    appendChild(element) {
        element.parent = this;
        this.children.push(element);
        this.childElementCount += 1;

        if (this.children.length === 1) {
            this.nextElementSibling = element;
        }
    }
}

function createHarness() {
    const nodes = {};
    const documentClickListeners = [];
    const extras = [];

    function node(id, hidden = false) {
        const element = new FakeElement(id);
        element.hidden = hidden;
        nodes[id] = element;

        return element;
    }

    const catalog = node('budget-offline-catalog');
    catalog.textContent = JSON.stringify({
        user_id: 7,
        today: '18/10/2026',
        default_account_id: 1,
        accept_url: '/budget/expense-drafts',
        labels: {
            offline: 'offline-note',
            snapshot: 'snapshot-time',
            need_connection: 'need-connection',
        },
        categories: [{ id: 3, name: 'Питание' }],
        accounts: [{ id: 1, name: 'Наличные' }],
        lines: [{ id: 11, category_id: 3, title: 'Яблоки', remaining: '15,00' }],
    });
    node('budget-offline');
    const note = node('budget-snapshot-note', true);
    node('budget-draft-panel', true);
    node('budget-draft-list');
    const form = node('budget-draft-form', true);
    const category = node('budget-draft-category');
    category.options = [];
    const account = node('budget-draft-account');
    account.options = [];
    node('budget-draft-recent');
    node('budget-draft-date');
    const lineWrap = node('budget-draft-line-wrap', true);
    const line = node('budget-draft-line');
    const amount = node('budget-draft-amount');
    node('budget-draft-error', true);
    node('budget-draft-receipt');

    const toggle = new FakeElement('toggle-food');
    toggle.setAttribute('wire:click', 'toggleCategory(3)');
    toggle.setAttribute('aria-expanded', 'false');
    extras.push(toggle);

    const nested = new FakeElement('line-row');
    nested.hidden = true;
    nested.setAttribute('data-offline-under', '3');
    extras.push(nested);

    const record = new FakeElement('record-line');
    record.setAttribute('wire:click', 'toggleDetail(11)');
    record.setAttribute('data-offline-draft-line', '11');
    extras.push(record);

    const payRow = new FakeElement('pay-row');
    const payGroup = new FakeElement('pay-group');
    payGroup.className = 'budget-line-actions';
    payGroup.parent = payRow;
    payGroup.parentElement = payRow;
    const pay = new FakeElement('pay-credit');
    pay.setAttribute('wire:click', 'payLine(22)');
    pay.parent = payGroup;
    pay.parentElement = payGroup;
    extras.push(payRow);
    extras.push(payGroup);
    extras.push(pay);

    const month = new FakeElement('prev-month');
    month.setAttribute('wire:click', 'previous');
    extras.push(month);

    const forecast = new FakeElement('forecast-total');
    forecast.textContent = '1 300,00 €';

    const document = {
        hidden: false,
        getElementById(id) {
            return nodes[id] || extras.find((item) => item.id === id) || null;
        },
        querySelector(selector) {
            return this.querySelectorAll(selector)[0] || null;
        },
        querySelectorAll(selector) {
            const all = [...Object.values(nodes), ...extras];

            if (selector === '[wire\\:click], [wire\\:submit], button[type="submit"]') {
                return all.filter((item) => item.hasAttribute('wire:click') || item.hasAttribute('wire:submit') || item.getAttribute('type') === 'submit');
            }

            if (selector === '.offline-need-connection') {
                return all.flatMap((item) => item.children.filter((child) => child.classList.contains('offline-need-connection')));
            }

            const under = /^\[data-offline-under="(\d+)"\]$/.exec(selector);

            if (under) {
                return extras.filter((item) => item.getAttribute('data-offline-under') === under[1]);
            }

            const click = /^\[wire\\:click="toggleCategory\((\d+)\)"\]$/.exec(selector);

            if (click) {
                return extras.filter((item) => item.getAttribute('wire:click') === 'toggleCategory(' + click[1] + ')');
            }

            return [];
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

    function click(element) {
        const event = {
            target: element,
            defaultPrevented: false,
            preventDefault() {
                this.defaultPrevented = true;
            },
            stopPropagation() {},
        };

        for (const listener of documentClickListeners) {
            listener(event);
        }

        return event;
    }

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
        navigator: { onLine: false },
        performance: {
            getEntriesByType() {
                return [{ transferSize: 0 }];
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
                return true;
            },
            async programOnline() {
                return false;
            },
        },
    };
    context.window = context;
    context.globalThis = context;
    vm.createContext(context);
    vm.runInContext(source, context);

    return { note, form, category, line, amount, lineWrap, toggle, nested, record, pay, payGroup, payRow, month, forecast, click, store };
}

const harness = createHarness();

assert(harness.note.hidden === false, 'offline snapshot note is visible');
assert(harness.note.textContent.includes('snapshot-time'), 'offline note shows the snapshot time');
assert(harness.note.textContent.includes('need-connection'), 'offline note shows the connection reason');
assert(harness.pay.disabled === true, 'credit pay stays visible and disabled');
assert(harness.pay.getAttribute('title') === 'need-connection', 'disabled credit pay has the connection reason');
assert(harness.payRow.nextElementSibling?.textContent === 'need-connection', 'disabled credit pay shows the connection reason');
assert(harness.month.disabled === true, 'month switching stays disabled');
assert(harness.month.getAttribute('title') === 'need-connection', 'disabled month switch has the connection reason');
assert(!harness.month.nextElementSibling, 'month switch does not grow a neighbouring reason label');
assert(harness.record.disabled === false, 'ordinary record stays enabled for a draft');
assert(harness.toggle.disabled === false, 'category expand stays enabled');

harness.click(harness.toggle);
assert(harness.nested.hidden === false, 'offline expand shows the snapshot line');
assert(harness.toggle.getAttribute('aria-expanded') === 'true', 'offline expand marks the category open');

harness.click(harness.record);
assert(harness.form.hidden === false, 'ordinary record opens the expense draft');
assert(harness.category.value === '3', 'draft category is prefilled from the plan line');
assert(harness.amount.value === '15,00', 'draft amount is prefilled from the line remainder');
assert(harness.forecast.textContent === '1 300,00 €', 'opening a draft does not change the remainder figure');

console.log('offline-budget snapshot check passed');
