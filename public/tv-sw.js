/*
 * Lets a TV start without a connection, for example after a power cut. It keeps the page, its files and the
 * pictures of the menu on show. The menu itself is kept by tv.js, and API calls are never touched.
 */
const KEPT = 'fryline-tv';
const plain = (url) => url.origin + url.pathname;
const isPage = (url) => plain(url) === self.registration.scope.replace(/\/$/, '');
const isFile = (url) => /\/(assets|storage)\//.test(url.pathname) && !url.pathname.includes('/storage/pulse/');

self.addEventListener('install', () => self.skipWaiting());
self.addEventListener('activate', (event) => event.waitUntil(self.clients.claim()));

async function save(url, response) {
  if (response.ok && !response.redirected && response.type === 'basic') await (await caches.open(KEPT)).put(url, response.clone());
  return response;
}

/** The newest page when the server answers in time, otherwise the last one. */
async function page(request) {
  const url = plain(new URL(request.url));
  const abort = new AbortController();
  const late = setTimeout(() => abort.abort(), 8000);
  try {
    const response = await fetch(url, { signal: abort.signal, cache: 'no-store' });
    if (!response.ok) throw new Error('server');
    return await save(url, response);
  } catch (error) {
    const saved = await caches.match(url, { cacheName: KEPT });
    if (saved) return saved;
    throw error;
  } finally { clearTimeout(late); }
}

/** Files have their version in the address and a changed picture gets a new name, so a kept one is always right. */
async function file(request) {
  return (await caches.match(request.url, { cacheName: KEPT })) || fetch(request);
}

self.addEventListener('fetch', (event) => {
  const url = new URL(event.request.url);
  if (event.request.method !== 'GET' || url.origin !== location.origin) return;
  if (isPage(url)) event.respondWith(page(event.request));
  else if (isFile(url)) event.respondWith(file(event.request));
});

// tv.js says what belongs to the menu on show. The rest goes, so that a TV never fills up.
self.addEventListener('message', (event) => {
  if (!event.data || event.data.type !== 'keep') return;
  event.waitUntil((async () => {
    const cache = await caches.open(KEPT);
    const wanted = [event.data.page].concat(event.data.files, event.data.images).filter((url) => new URL(url).origin === location.origin);
    for (const url of wanted) {
      if (!(await cache.match(url))) await fetch(url).then((response) => save(url, response)).catch(() => {});
    }
    for (const request of await cache.keys()) if (!wanted.includes(request.url)) await cache.delete(request);
  })());
});
