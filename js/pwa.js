/* Instruction Job – PWA (dimuat di <head> semua halaman)
 * Chrome hanya mengizinkan install PWA di https atau localhost. Device di jaringan pabrik
 * mengakses lewat http://10.64.6.28, jadi IP server didaftarkan "aman" lewat flag Chrome:
 *   chrome://flags/#unsafely-treat-insecure-origin-as-secure  ->  http://10.64.6.28  ->  Enabled  ->  Relaunch
 */
(function () {
  'use strict';
  if (!('serviceWorker' in navigator)) return;

  if (window.isSecureContext) {
    window.addEventListener('load', () => {
      navigator.serviceWorker.register('sw.js', { scope: './' })
        .catch((err) => console.warn('[PWA] service worker gagal:', err.message));
    });
  } else {
    console.warn('[PWA] ' + location.origin + ' belum "secure context". Daftarkan di chrome://flags/#unsafely-treat-insecure-origin-as-secure');
  }

  let installEvt = null;
  const standalone = () => ['fullscreen', 'standalone'].some((m) => window.matchMedia(`(display-mode: ${m})`).matches) || navigator.standalone === true;
  const needFlag = !window.isSecureContext && location.protocol === 'http:';
  const btn = () => document.getElementById('btnInstall');
  const toast = (msg, type, ms) => (window.IJ && IJ.toast ? IJ.toast(msg, type, ms) : console.info('[PWA]', msg));

  window.addEventListener('beforeinstallprompt', (e) => {
    e.preventDefault();
    installEvt = e;
    const b = btn();
    if (b) b.hidden = false;
  });
  window.addEventListener('appinstalled', () => {
    installEvt = null;
    const b = btn();
    if (b) b.hidden = true;
    toast('Aplikasi terinstall', 'success');
  });

  // Aplikasi terinstall (full screen / standalone): layar HP / scanner tidak mati sendiri selama aplikasi terbuka.
  let wake = null;
  async function keepAwake() {
    if (!standalone() || !('wakeLock' in navigator) || document.visibilityState !== 'visible' || wake) return;
    try {
      wake = await navigator.wakeLock.request('screen');
      wake.addEventListener('release', () => { wake = null; });
    } catch (e) { /* tidak didukung / baterai hemat */ }
  }
  document.addEventListener('visibilitychange', keepAwake);
  document.addEventListener('pointerdown', keepAwake, { once: true });

  document.addEventListener('DOMContentLoaded', () => {
    keepAwake();
    const b = btn();
    if (!b) return;
    // dibuka lewat http://IP tanpa flag -> tombol Install tetap muncul, isinya cara setting
    if (needFlag && !standalone()) b.hidden = false;
    b.addEventListener('click', async () => {
      if (installEvt) {
        installEvt.prompt();
        await installEvt.userChoice;
        installEvt = null;
        b.hidden = true;
        return;
      }
      toast(needFlag
        ? `Agar bisa install: buka chrome://flags/#unsafely-treat-insecure-origin-as-secure → isi ${location.origin} → Enabled → Relaunch. Lalu menu ⋮ → Install app.`
        : 'Gunakan menu browser ⋮ → Install app / Tambahkan ke layar utama.', needFlag ? 'error' : 'success', 12000);
    });
  });
})();

/* ===== Layar penuh otomatis untuk SHORTCUT Chrome (tanpa install, tanpa flag, tanpa internet) =====
 * Shortcut Chrome selalu terbuka sebagai tab biasa. Fullscreen API boleh dipakai di http, tapi Chrome
 * mewajibkan ada interaksi dulu: sentuhan pertama ATAU scan pertama (scanner = keyboard) langsung
 * membuat halaman full screen (address bar & bar sistem hilang, orientasi dikunci portrait).
 * Keluar (Back / pindah halaman) -> sentuhan / scan berikutnya masuk lagi.
 * Saklar on/off: window.IJFS.set(true|false) (tombol ⛶ di layar Scan), disimpan per device.
 */
(function () {
  'use strict';
  const root = document.documentElement;
  if (!root.requestFullscreen) return;                       // iPhone Safari: tidak didukung
  const KEY = 'ij_autofs';
  const touch = window.matchMedia('(pointer: coarse)').matches;
  // sudah full screen dari manifest (PWA terinstall mode fullscreen) -> tidak perlu apa-apa.
  // PWA terinstall mode standalone / tab Chrome / shortcut -> masuk full screen saat sentuhan / scan pertama.
  const installed = () => window.matchMedia('(display-mode: fullscreen)').matches;
  const enabled = () => (localStorage.getItem(KEY) ?? (touch ? '1' : '0')) === '1';

  async function enter() {
    if (!enabled() || installed() || document.fullscreenElement) return;
    try {
      await root.requestFullscreen({ navigationUI: 'hide' });
      if (screen.orientation && screen.orientation.lock) screen.orientation.lock('portrait').catch(() => {});
    } catch (e) { /* belum ada interaksi / ditolak browser */ }
  }
  // event yang dianggap "interaksi pengguna" oleh Chrome (Escape tidak termasuk)
  ['click', 'touchend', 'keydown'].forEach((ev) => document.addEventListener(ev, (e) => {
    if (ev === 'keydown' && e.key === 'Escape') return;
    enter();
  }, true));

  window.IJFS = {
    enabled,
    set(on) {
      localStorage.setItem(KEY, on ? '1' : '0');
      if (on) enter();
      else if (document.fullscreenElement) document.exitFullscreen().catch(() => {});
    },
    toggle() { this.set(!(enabled() && document.fullscreenElement)); },
  };

  // petunjuk sekali per sesi tab (HP, belum full screen, bukan aplikasi terinstall)
  document.addEventListener('DOMContentLoaded', () => {
    if (!touch || !enabled() || installed() || sessionStorage.getItem('ij_fs_hint')) return;
    sessionStorage.setItem('ij_fs_hint', '1');
    setTimeout(() => {
      if (!document.fullscreenElement && window.IJ && IJ.toast) IJ.toast('Ketuk layar / scan untuk mode layar penuh', 'info', 3500);
    }, 800);
  });
})();
