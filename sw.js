/**
 * LocalEvent Portal - Service Worker for PWA Mobile App
 */
const CACHE_NAME = 'localevent-cache-v14';
const ASSETS_TO_CACHE = [
  'assets/style.css',
  'assets/js/main.js',
  'assets/js/qrcode.min.js',
  'manifest.json'
];

self.addEventListener('install', (e) => {
  e.waitUntil(
    caches.open(CACHE_NAME).then((cache) => {
      return cache.addAll(ASSETS_TO_CACHE);
    })
  );
  self.skipWaiting();
});

self.addEventListener('activate', (e) => {
  e.waitUntil(
    caches.keys().then((keys) => {
      return Promise.all(
        keys.map((key) => {
          if (key !== CACHE_NAME) {
            return caches.delete(key);
          }
        })
      );
    })
  );
  self.clients.claim();
});

self.addEventListener('fetch', (e) => {
  // Network-first for static assets so updates apply immediately while keeping offline fallback
  if (e.request.method === 'GET' && (
      e.request.url.includes('/assets/') ||
      e.request.url.includes('manifest.json')
  )) {
    e.respondWith(
      fetch(e.request).then((res) => {
        const copy = res.clone();
        caches.open(CACHE_NAME).then((cache) => {
          cache.put(e.request, copy);
        });
        return res;
      }).catch(() => caches.match(e.request))
    );
  }
});
