// MarcoPolo POS service worker — offline-first app shell + product image caching.
// The app handles API data offline via IndexedDB (see src/utils/db.js); this
// worker only guarantees the shell loads and product images are available offline.

// Cache name embeds the build hash so a new deploy creates a fresh cache and
// prunes the old one on activate — an offline load never serves a stale shell
// that references old hashed chunks. Version bump on every build.
const VERSION = '2026-12-21'
const CACHE = `marcopolo-pos-${VERSION}`
const SHELL = ['/', '/index.html', '/manifest.webmanifest', '/icon.svg']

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
  // On a 5xx (e.g. the backend is briefly down) we also serve the cached shell
  // instead of a hard error, so the SPA can render and show its own retry UI.
  if (request.mode === 'navigate') {
    event.respondWith(
      fetch(request)
        .then((res) => {
          if (res.ok) return res
          // Non-ok but not a network failure: fall through to the cached shell.
          throw new Error(`status ${res.status}`)
        })
        .catch(() => caches.match('/index.html'))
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
