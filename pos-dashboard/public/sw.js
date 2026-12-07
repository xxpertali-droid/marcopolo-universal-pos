// MarcoPolo POS service worker — offline-first app shell + product image caching.
// The app handles API data offline via IndexedDB (see src/utils/db.js); this
// worker only guarantees the shell loads and product images are available offline.

const CACHE = 'marcopolo-pos-v1'
const SHELL = ['/', '/index.html', '/manifest.webmanifest']

self.addEventListener('install', (event) => {
  event.waitUntil(
    caches.open(CACHE).then((cache) => cache.addAll(SHELL)).then(() => self.skipWaiting())
  )
})

self.addEventListener('activate', (event) => {
  event.waitUntil(
    caches.keys()
      .then((keys) => Promise.all(keys.filter((k) => k !== CACHE).map((k) => caches.delete(k))))
      .then(() => self.clients.claim())
  )
})

self.addEventListener('fetch', (event) => {
  const { request } = event
  if (request.method !== 'GET') return

  const url = new URL(request.url)
  // Never cache API responses — the app decides how to go offline.
  if (url.origin === self.location.origin && url.pathname.startsWith('/api/')) return

  // Navigation: network-first, fall back to the cached shell (offline load).
  if (request.mode === 'navigate') {
    event.respondWith(
      fetch(request).catch(() => caches.match('/index.html'))
    )
    return
  }

  // Product images (/storage/..., served by the API origin) + static assets:
  // cache-first with network fill, so images survive offline.
  const isImage = url.pathname.startsWith('/storage/')
  event.respondWith(
    caches.match(request).then((hit) => hit || fetch(request).then((res) => {
      if (res.ok || res.type === 'opaque') {
        const copy = res.clone()
        caches.open(CACHE).then((cache) => cache.put(request, copy))
      }
      return res
    }).catch(() => (isImage ? caches.match('/index.html') : undefined)))
  )
})
