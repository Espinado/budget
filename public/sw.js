const VERSION = 'family-money-25';
const CACHE = 'family-money-budget-25';
const SHELL = [
    '/offline-budget.js',
    '/site-reachable.js',
    '/pwa.js',
    '/manifest.webmanifest',
    '/favicon.ico',
    '/icons/family-money-180.png',
    '/icons/family-money-192.png',
    '/icons/family-money-512.png',
    '/icons/family-money-maskable-512.png',
];

self.addEventListener('install', (event) => {
    event.waitUntil((async () => {
        const cache = await caches.open(CACHE);
        await cache.addAll(SHELL);
        await precacheBuild(cache);
    })());
});

self.addEventListener('activate', (event) => {
    event.waitUntil((async () => {
        const keys = await caches.keys();
        await Promise.all(keys.filter((key) => key !== CACHE).map((key) => caches.delete(key)));
        await self.clients.claim();
    })());
});

self.addEventListener('message', (event) => {
    if (event.data === 'skip-waiting') {
        self.skipWaiting();
    }

    if (event.data === 'clear-budget-cache') {
        event.waitUntil(clearBudgetPages());
    }

    if (event.data && event.data.type === 'cache-budget-shell') {
        event.waitUntil(cacheBudgetShell(event.data.urls || []));
    }
});

self.addEventListener('fetch', (event) => {
    const request = event.request;

    if (request.method !== 'GET') {
        return;
    }

    const url = new URL(request.url);

    if (url.origin !== self.location.origin || blocked(url)) {
        return;
    }

    if (url.pathname === '/budget') {
        event.respondWith(budgetPage(request));

        return;
    }

    if (request.mode === 'navigate') {
        event.respondWith(appPage(request));

        return;
    }

    if (shellAsset(url)) {
        event.respondWith(shellFile(request));
    }
});

function blocked(url) {
    return url.pathname.startsWith('/vault')
        || url.pathname === '/login'
        || url.pathname === '/register'
        || url.pathname === '/logout'
        || url.pathname.startsWith('/storage/')
        || url.pathname.startsWith('/family/pulse')
        || url.pathname === '/app-version';
}

function shellAsset(url) {
    return url.pathname.startsWith('/build/')
        || url.pathname.startsWith('/livewire-')
        || url.pathname === '/offline-budget.js'
        || url.pathname === '/site-reachable.js'
        || url.pathname === '/pwa.js'
        || url.pathname === '/manifest.webmanifest'
        || url.pathname.startsWith('/icons/')
        || url.pathname === '/favicon.ico';
}

async function budgetPage(request) {
    try {
        const fresh = await fetch(request);

        if (isBudgetHtml(fresh)) {
            await rememberBudget(request, fresh.clone());
        }

        return fresh;
    } catch (error) {
        const cached = await cachedBudget(request);

        if (cached) {
            return cached;
        }

        return offlinePage();
    }
}

async function appPage(request) {
    try {
        const fresh = await fetch(request);

        if (fresh.ok && !fresh.redirected) {
            const cache = await caches.open(CACHE);
            await cache.put(request, fresh.clone());
        }

        return fresh;
    } catch (error) {
        const cached = await caches.match(request) || await caches.match(request, { ignoreSearch: true });

        if (cached) {
            return cached;
        }

        return offlinePage();
    }
}

function offlineCopy() {
    const lang = String(self.navigator?.language || 'ru').toLowerCase();

    if (lang.startsWith('lv')) {
        return { lang: 'lv', text: 'Bezsaistē' };
    }

    if (lang.startsWith('en')) {
        return { lang: 'en', text: 'Offline' };
    }

    return { lang: 'ru', text: 'Офлайн' };
}

function offlinePage() {
    const copy = offlineCopy();

    return new Response(
        '<!DOCTYPE html><html lang="' + copy.lang + '"><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1"><title>Family Money</title><body style="font-family: sans-serif; padding: 1.5rem;"><p>' + copy.text + '</p></body></html>',
        { status: 503, headers: { 'Content-Type': 'text/html; charset=utf-8' } },
    );
}

function hashedBuild(url) {
    return url.pathname.startsWith('/build/assets/');
}

async function shellFile(request) {
    const url = new URL(request.url);

    if (hashedBuild(url)) {
        const cached = await caches.match(request);

        if (cached) {
            return cached;
        }
    }

    try {
        const fresh = await fetch(request, hashedBuild(url) ? undefined : { cache: 'no-store' });

        if (fresh.ok) {
            const cache = await caches.open(CACHE);
            await cache.put(request, fresh.clone());
        }

        return fresh;
    } catch (error) {
        const cached = await caches.match(request) || await caches.match(request, { ignoreSearch: true });

        if (cached) {
            return cached;
        }

        throw error;
    }
}

function isBudgetHtml(response) {
    return response.ok
        && !response.redirected
        && (response.headers.get('content-type') || '').includes('text/html')
        && new URL(response.url).pathname === '/budget';
}

async function rememberBudget(request, response) {
    const cache = await caches.open(CACHE);
    await cache.put(request, response.clone());
    await cache.put('/budget', response);
}

async function cachedBudget(request) {
    return await caches.match(request)
        || await caches.match(request, { ignoreSearch: true })
        || await caches.match('/budget')
        || await caches.match('/budget', { ignoreSearch: true });
}

async function cacheBudgetShell(urls) {
    const cache = await caches.open(CACHE);

    try {
        const page = await fetch('/budget', { credentials: 'include', cache: 'no-store' });

        if (isBudgetHtml(page)) {
            await rememberBudget('/budget', page);
        }
    } catch (error) {
        // The next online visit stores the budget page again.
    }

    await Promise.all(urls.map(async (value) => {
        try {
            const url = new URL(value, self.location.origin);

            if (url.origin !== self.location.origin || blocked(url) || !shellAsset(url)) {
                return;
            }

            const response = await fetch(url.href, { credentials: 'same-origin' });

            if (response.ok) {
                await cache.put(url.href, response);
            }
        } catch (error) {
            // A missing file can be cached on the next visit.
        }
    }));
}

async function precacheBuild(cache) {
    try {
        const response = await fetch('/build/manifest.json', { cache: 'no-store' });

        if (!response.ok) {
            return;
        }

        await cache.put('/build/manifest.json', response.clone());
        const manifest = await response.json();
        const files = new Set();

        Object.values(manifest).forEach((entry) => {
            if (entry.file) {
                files.add('/build/' + entry.file);
            }

            (entry.css || []).forEach((file) => files.add('/build/' + file));
            (entry.assets || []).forEach((file) => files.add('/build/' + file));
        });

        await Promise.all([...files].map((url) => cache.add(url).catch(() => {})));
    } catch (error) {
        // The page visit still caches build files through the fetch handler.
    }
}

self.addEventListener('push', (event) => {
    let payload = {};

    try {
        payload = event.data ? event.data.json() : {};
    } catch (error) {
        payload = { body: event.data ? event.data.text() : '' };
    }

    const title = payload.title || 'Family Money';
    const options = {
        body: payload.body || '',
        icon: '/icons/family-money-192.png',
        badge: '/icons/family-money-192.png',
        data: { url: payload.url || '/budget' },
    };

    event.waitUntil(self.registration.showNotification(title, options));
});

self.addEventListener('notificationclick', (event) => {
    event.notification.close();
    const target = event.notification.data?.url || '/budget';

    event.waitUntil((async () => {
        const windows = await self.clients.matchAll({ type: 'window', includeUncontrolled: true });

        for (const client of windows) {
            if (new URL(client.url).pathname === target && 'focus' in client) {
                await client.focus();

                return;
            }
        }

        await self.clients.openWindow(target);
    })());
});

async function clearBudgetPages() {
    const cache = await caches.open(CACHE);
    const requests = await cache.keys();

    await Promise.all(requests
        .filter((request) => new URL(request.url).pathname === '/budget')
        .map((request) => cache.delete(request)));
}
