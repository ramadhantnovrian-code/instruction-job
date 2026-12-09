/* Instruction Job – Service Worker (PWA) minimal
 * - Tidak ada yang di-cache selain halaman offline: AJAX, form, scan, data selalu langsung dari server.
 * - Satu-satunya yang ditangani: bila server tidak terjangkau saat pindah halaman,
 *   tampilkan offline.html (coba lagi otomatis tiap 10 detik), bukan error Chrome.
 */
const CACHE = 'ij-offline-v3';
const OFFLINE = 'offline.html';

self.addEventListener('install', (e) => {
  e.waitUntil(caches.open(CACHE).then((c) => c.addAll([OFFLINE, 'img/icon/pwa-192.png'])).then(() => self.skipWaiting()));
});

self.addEventListener('activate', (e) => {
  e.waitUntil(
    caches.keys()
      .then((keys) => Promise.all(keys.filter((k) => k !== CACHE).map((k) => caches.delete(k))))
      .then(() => self.clients.claim())
  );
});

self.addEventListener('fetch', (e) => {
  if (e.request.mode !== 'navigate') return;   // selain pindah halaman: biarkan browser (tanpa cache SW)
  e.respondWith(fetch(e.request).catch(() => caches.match(OFFLINE)));
});
