/*
 * Lets the POS page open without a connection. It never touches API calls: sales are queued
 * by pos.js, so nothing here can lose or repeat one.
 */
const PAGES = 'usfms-pos-pages';
const ASSETS = 'usfms-pos-assets';
const isPos = (url) => /^(\/[^/]+){0,2}\/shops\/\d+\/pos$/.test(url.pathname);
const isAsset = (url) => /^(\/[^/]+)?\/(assets|fonts|livewire|storage|vendor)\//.test(url.pathname) && !/\/livewire\/(update|upload-file|preview-file)/.test(url.pathname);

self.addEventListener('install', () => self.skipWaiting());
self.addEventListener('activate', (event) => event.waitUntil(self.clients.claim()));

async function store(cacheName, request, response) {
  // A redirect here means the login page, which must not replace the till.
  if (response.ok && !response.redirected && response.type === 'basic') await (await caches.open(cacheName)).put(request, response.clone());
  return response;
}

async function page(request) {
  const key = new URL(request.url).pathname;
  try {
    const response = await fetch(request, { signal: AbortSignal.timeout(6000) });
    if (response.status >= 500) throw new Error('server');
    return await store(PAGES, key, response);
  } catch (error) {
    const saved = await caches.match(key, { cacheName: PAGES });
    if (saved) return saved;
    throw error;
  }
}

async function asset(event) {
  const saved = await caches.match(event.request, { cacheName: ASSETS });
  const fresh = fetch(event.request).then((response) => store(ASSETS, event.request, response));
  if (!saved) return fresh;
  event.waitUntil(fresh.catch(() => {}));
  return saved;
}

self.addEventListener('fetch', (event) => {
  const url = new URL(event.request.url);
  if (event.request.method !== 'GET' || url.origin !== location.origin) return;
  if (isPos(url)) event.respondWith(page(event.request));
  else if (isAsset(url)) event.respondWith(asset(event));
});

// The page sends its own files after the first visit, when this worker was not yet running.
self.addEventListener('message', (event) => {
  if (event.data?.type !== 'keep') return;
  event.waitUntil(Promise.all(event.data.urls.map(async (value) => {
    const url = new URL(value, location.origin);
    if (url.origin !== location.origin) return;
    if (isPos(url)) await fetch(url.pathname, { credentials: 'same-origin' }).then((r) => store(PAGES, url.pathname, r)).catch(() => {});
    else if (isAsset(url) && !(await caches.match(url.href, { cacheName: ASSETS }))) await fetch(url.href).then((r) => store(ASSETS, url.href, r)).catch(() => {});
  })));
});
