// ASIREM web app service worker. Caches only the hashed build files (they never
// change under the same name) and an offline page. Club data — pages, Inertia
// requests, API, /media — always comes from the server and is never stored, so
// a shared phone keeps nothing.
const CACHE = 'asirem-v1';
const OFFLINE = '/offline.html';
const MAX_ASSETS = 300;

self.addEventListener('install', (event) => {
    event.waitUntil(caches.open(CACHE).then((cache) => cache.add(OFFLINE)).then(() => self.skipWaiting()));
});

self.addEventListener('activate', (event) => {
    event.waitUntil(
        caches.keys()
            .then((keys) => Promise.all(keys.filter((key) => key !== CACHE).map((key) => caches.delete(key))))
            .then(() => self.clients.claim()),
    );
});

async function trim(cache) {
    const keys = await cache.keys();
    const assets = keys.filter((request) => new URL(request.url).pathname.startsWith('/build/assets/'));
    await Promise.all(assets.slice(0, Math.max(0, assets.length - MAX_ASSETS)).map((request) => cache.delete(request)));
}

self.addEventListener('fetch', (event) => {
    const { request } = event;
    if (request.method !== 'GET') return;
    const url = new URL(request.url);
    if (url.origin !== self.location.origin) return;

    if (url.pathname.startsWith('/build/assets/')) {
        event.respondWith((async () => {
            try {
                const cache = await caches.open(CACHE);
                const hit = await cache.match(request);
                if (hit) return hit;
                const response = await fetch(request);
                // Storing is best effort and never delays or breaks the response.
                if (response.ok) {
                    event.waitUntil(cache.put(request, response.clone()).then(() => trim(cache)).catch(() => {}));
                }
                return response;
            } catch (error) {
                return fetch(request);
            }
        })());
        return;
    }

    // A full page load (not an Inertia XHR): network, offline page on failure.
    if (request.mode === 'navigate') {
        event.respondWith(fetch(request).catch(() => caches.match(OFFLINE)));
    }
});
