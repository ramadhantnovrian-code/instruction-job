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
  const standalone = () => window.matchMedia('(display-mode: standalone)').matches || navigator.standalone === true;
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

  document.addEventListener('DOMContentLoaded', () => {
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
