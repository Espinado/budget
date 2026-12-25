import { readFileSync } from 'node:fs';
import { dirname, join } from 'node:path';
import { fileURLToPath } from 'node:url';
import vm from 'node:vm';

const root = join(dirname(fileURLToPath(import.meta.url)), '..', '..');
const source = readFileSync(join(root, 'public', 'site-reachable.js'), 'utf8');

function loadChecker(overrides) {
    const context = {
        AbortController,
        Date,
        Error,
        Promise,
        clearTimeout,
        console,
        setTimeout,
        ...overrides,
    };
    context.globalThis = context;
    vm.createContext(context);
    vm.runInContext(source, context);

    return context.FamilyMoneySiteReachable;
}

function assert(condition, message) {
    if (!condition) {
        throw new Error(message);
    }
}

let offlineProbeCalls = 0;
const browserOffline = loadChecker({
    navigator: { onLine: false },
    fetch: async () => {
        offlineProbeCalls += 1;

        return { ok: true, status: 200 };
    },
});

assert(browserOffline.browserOffline() === true, 'browser offline: navigator.onLine false must count as offline');
assert(await browserOffline.programOnline() === true, 'browser offline: a successful site probe still means the program is online');
assert(offlineProbeCalls === 1, 'browser offline: the site must still be probed');

const browserOfflineFailed = loadChecker({
    navigator: { onLine: false },
    fetch: async () => {
        throw new TypeError('Failed to fetch');
    },
});

assert(await browserOfflineFailed.programOnline() === false, 'browser offline: a failed site probe means the program is offline');

let failedCalls = 0;
const requestFailed = loadChecker({
    navigator: { onLine: true },
    fetch: async () => {
        failedCalls += 1;
        throw new TypeError('Failed to fetch');
    },
});

assert(requestFailed.browserOffline() === false, 'failed request: browser still reports online');
assert(await requestFailed.programOnline() === false, 'failed request: program online must be false');
assert(failedCalls === 1, 'failed request: the site must be probed once');

let timeoutCalls = 0;
const requestTimedOut = loadChecker({
    navigator: { onLine: true },
    fetch: () => {
        timeoutCalls += 1;

        return new Promise(() => {});
    },
});

assert(await requestTimedOut.programOnline({ timeoutMs: 20 }) === false, 'timeout: program online must be false');
assert(timeoutCalls === 1, 'timeout: the site must be probed once');

let successUrl = '';
let successCache = '';
const requestSucceeded = loadChecker({
    navigator: { onLine: true },
    fetch: async (url, options) => {
        successUrl = String(url);
        successCache = options.cache;

        return { ok: true, status: 200 };
    },
});

assert(await requestSucceeded.programOnline() === true, 'successful request: program online must be true');
assert(successUrl.startsWith('/app-version?t='), 'successful request: probe must hit this app');
assert(successCache === 'no-store', 'successful request: probe must not use the cache');

const httpError = loadChecker({
    navigator: { onLine: true },
    fetch: async () => ({ ok: false, status: 500 }),
});

assert(await httpError.programOnline() === true, 'HTTP 500: an application error is not offline');

for (const status of [502, 503, 504]) {
    const gateway = loadChecker({
        navigator: { onLine: true },
        fetch: async () => ({ ok: false, status }),
    });

    assert(await gateway.programOnline() === false, 'HTTP ' + status + ': a gateway page means the site is unavailable');
}

console.log('site-reachable check passed');
