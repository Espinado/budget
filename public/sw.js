const VERSION = 'family-money-8';
const CACHE = 'family-money-budget-8';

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
        || url.pathname === '/offline-budget.js'
        || url.pathname === '/pwa.js'
        || url.pathname === '/manifest.webmanifest'
        || url.pathname.startsWith('/icons/')
        || url.pathname === '/favicon.ico';
}

async function budgetPage(request) {
    try {
        const fresh = await fetch(request);

        if (fresh.ok && !fresh.redirected && (fresh.headers.get('content-type') || '').includes('text/html')) {
            const cache = await caches.open(CACHE);
            await cache.put(request, fresh.clone());
        }

        return fresh;
    } catch (error) {
        const cached = await caches.match(request) || await caches.match('/budget');

        if (cached) {
            return cached;
        }

        return new Response(
            '<!DOCTYPE html><html lang="ru"><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1"><title>Family Money</title><body style="font-family: sans-serif; padding: 1.5rem;"><p>Нет связи. Последний бюджет мог устареть. Запись появится, когда связь вернётся.</p></body></html>',
            { status: 503, headers: { 'Content-Type': 'text/html; charset=utf-8' } },
        );
    }
}

async function shellFile(request) {
    try {
        const fresh = await fetch(request);

        if (fresh.ok) {
            const cache = await caches.open(CACHE);
            await cache.put(request, fresh.clone());
        }

        return fresh;
    } catch (error) {
        const cached = await caches.match(request);

        if (cached) {
            return cached;
        }

        throw error;
    }
}

async function clearBudgetPages() {
    const cache = await caches.open(CACHE);
    const requests = await cache.keys();

    await Promise.all(requests
        .filter((request) => new URL(request.url).pathname === '/budget')
        .map((request) => cache.delete(request)));
}
