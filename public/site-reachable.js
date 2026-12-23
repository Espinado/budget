(function (root) {
    const PROBE_PATH = '/app-version';
    const TIMEOUT_MS = 4000;

    function browserOffline(nav) {
        const navigatorRef = nav || root.navigator;

        return Boolean(navigatorRef && navigatorRef.onLine === false);
    }

    function gatewayUnavailable(status) {
        return status === 502 || status === 503 || status === 504;
    }

    function probeUrl() {
        return PROBE_PATH + '?t=' + Date.now();
    }

    async function probe(fetchFn, timeoutMs) {
        const request = fetchFn || root.fetch;
        const wait = timeoutMs || TIMEOUT_MS;
        const controller = typeof root.AbortController === 'function' ? new root.AbortController() : null;
        let timer = 0;

        const timeout = new Promise((_, reject) => {
            timer = root.setTimeout(() => {
                if (controller) {
                    controller.abort();
                }

                reject(new Error('timeout'));
            }, wait);
        });

        try {
            const response = await Promise.race([
                request(probeUrl(), {
                    method: 'GET',
                    cache: 'no-store',
                    credentials: 'same-origin',
                    headers: { Accept: 'application/json' },
                    signal: controller ? controller.signal : undefined,
                }),
                timeout,
            ]);

            if (! response) {
                return false;
            }

            // A gateway page means the site is unavailable. An application 500 still means the app answered.
            return ! gatewayUnavailable(response.status);
        } catch (error) {
            return false;
        } finally {
            root.clearTimeout(timer);
        }
    }

    async function programOnline(options) {
        const opts = options || {};

        if (browserOffline(opts.navigator)) {
            return false;
        }

        return probe(opts.fetch, opts.timeoutMs);
    }

    root.FamilyMoneySiteReachable = {
        probePath: PROBE_PATH,
        timeoutMs: TIMEOUT_MS,
        browserOffline,
        gatewayUnavailable,
        probe,
        programOnline,
    };
})(typeof globalThis !== 'undefined' ? globalThis : window);
