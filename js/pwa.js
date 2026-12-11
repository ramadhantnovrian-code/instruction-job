/* Instruction Job – PWA + aplikasi Android (dimuat di <head> semua halaman)
 *
 * 1) Android (HP / scanner): tombol "Install" men-download APK dari server ini sendiri
 *    (download/instruction-job.apk) -> bisa di intranet tanpa internet, selalu layar penuh.
 *    Di dalam aplikasi (User-Agent berisi "IJApp/"), tombol yang sama muncul sebagai "Update"
 *    bila ada APK versi lebih baru di server.
 * 2) PC / browser lain: PWA biasa. Chrome hanya mengizinkan install PWA di https atau localhost; untuk
 *    http://10.64.6.28 daftarkan IP di chrome://flags/#unsafely-treat-insecure-origin-as-secure -> Enabled -> Relaunch.
 */
window.IJ_APP = /\bIJApp\//.test(navigator.userAgent) && !!window.IJNative;

(function () {
  'use strict';
  const APP = window.IJ_APP;
  const ANDROID = /Android/i.test(navigator.userAgent);
  const APK = 'download/instruction-job.apk';
  const btn = () => document.getElementById('btnInstall');
  const toast = (msg, type, ms) => (window.IJ && IJ.toast ? IJ.toast(msg, type, ms) : console.info('[IJ]', msg));
  const setLabel = (b, text) => { const s = b.querySelector('span'); if (s) s.textContent = text; b.title = text; };

  // ---------- Aplikasi Android ----------
  if (APP) {
    // Tombol Back HP: tutup popup web yang terbuka dulu (dipanggil MainActivity)
    window.IJNativeBack = () => {
      if (!document.querySelector('.ij-overlay:not([hidden])')) return false;
      document.dispatchEvent(new KeyboardEvent('keydown', { key: 'Escape', bubbles: true, cancelable: true }));
      return true;
    };
    // window.print() tidak jalan di WebView -> pakai print Android
    if (IJNative.print) window.print = () => IJNative.print(document.title);
  }

  // ---------- APK: install (browser Android) / update (di dalam aplikasi) ----------
  async function apkInfo() {
    try {
      const r = await fetch('download/app.json', { cache: 'no-store' });
      return r.ok ? await r.json() : null;
    } catch (e) { return null; }
  }

  function apkDialog(info, update) {
    const size = info.size ? ` · ${(info.size / 1048576).toFixed(1)} MB` : '';
    // urutan layar persis seperti di Android / Chrome (teks Inggris dalam kurung untuk HP berbahasa Inggris)
    const warn = 'Bila Chrome memperingatkan file (<i>download securely / might be harmful</i>), pilih <b>Simpan / Tetap download</b> (<i>Keep / Download anyway</i>).';
    const protect = 'Play Protect: <b>Detail lainnya → Instal tanpa memindai</b> (<i>More details → Install without scanning</i>).';
    const steps = update
      ? ['Tekan <b>Download</b>. ' + warn, 'Buka file <b>instruction-job.apk</b> → <b>Update</b>.', protect]
      : ['Tekan <b>Download</b>. ' + warn,
          'Buka file <b>instruction-job.apk</b> (notifikasi download / folder Download).',
          'Bila diminta izin <b>Install aplikasi tidak dikenal</b>: Setelan → aktifkan → kembali → <b>Instal</b>.',
          protect,
          'Buka aplikasi <b>Instruction Job</b> dari layar utama (selalu layar penuh).'];
    return IJ.confirm({
      title: update ? `Update aplikasi v${info.versionName}` : 'Install aplikasi Instruction Job',
      html: `<p>Aplikasi Android v${info.versionName}${size} — download dari server ini, tidak perlu internet.</p>
        <ol class="ij-confirm-list ij-confirm-steps">${steps.map((s) => `<li>${s}</li>`).join('')}</ol>`,
      okText: 'Download',
      icon: 'download',
      tone: 'info',
    });
  }

  async function setupApk(b) {
    const info = await apkInfo();
    if (!info) return false;
    const update = APP && (IJNative.versionCode ? IJNative.versionCode() : 0) < info.versionCode;
    if (APP && !update) return true;           // aplikasi sudah versi terbaru: tombol tetap tersembunyi
    const start = async () => {
      if (!(await apkDialog(info, update))) return;
      const url = new URL(APK, location.href);
      url.searchParams.set('v', info.versionCode);
      location.href = url.href;                 // di aplikasi: dibuka lewat browser/downloader HP
      toast('Download dimulai… buka file instruction-job.apk setelah selesai', 'success', 6000);
    };
    if (b) {
      setLabel(b, update ? 'Update' : 'Install');
      b.hidden = false;
      b.addEventListener('click', start);
    }
    apkPill(info, update, start);
    return true;
  }

  /* Pill mengambang di bawah layar (seperti IMPACS): operator langsung melihat tombol Install aplikasi,
     tidak memakai menu "Install" bawaan Chrome. × = sembunyikan sampai tab / aplikasi dibuka ulang. */
  function apkPill(info, update, start) {
    const KEY = 'ij_apk_pill_off';
    if (sessionStorage.getItem(KEY) || document.getElementById('ijApkPill')) return;
    const p = document.createElement('div');
    p.id = 'ijApkPill';
    p.className = 'ij-apk-pill';
    p.innerHTML = `<img src="img/icon/pwa-192.png" alt="">
      <span class="t"></span>
      <button type="button" class="go"></button>
      <button type="button" class="x" aria-label="Tutup">&times;</button>`;
    p.querySelector('.t').textContent = update ? `Versi baru v${info.versionName}` : 'Aplikasi Instruction Job';
    p.querySelector('.go').textContent = update ? 'Update' : 'Install';
    p.querySelector('.go').addEventListener('click', start);
    p.querySelector('.x').addEventListener('click', () => { p.remove(); sessionStorage.setItem(KEY, '1'); });
    document.body.appendChild(p);
  }

  // ---------- PWA (PC / browser non-Android) ----------
  let installEvt = null;
  const standalone = () => ['fullscreen', 'standalone'].some((m) => window.matchMedia(`(display-mode: ${m})`).matches) || navigator.standalone === true;
  const needFlag = !window.isSecureContext && location.protocol === 'http:';

  // Android tidak memakai PWA (tanpa manifest, install lewat APK) -> service worker hanya untuk PC
  if (!ANDROID && 'serviceWorker' in navigator) {
    if (window.isSecureContext) {
      window.addEventListener('load', () => {
        navigator.serviceWorker.register('sw.js', { scope: './' })
          .catch((err) => console.warn('[PWA] service worker gagal:', err.message));
      });
    } else {
      console.warn('[PWA] ' + location.origin + ' belum "secure context". Daftarkan di chrome://flags/#unsafely-treat-insecure-origin-as-secure');
    }
  }

  if (!ANDROID) {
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
  }

  // PWA terinstall (full screen / standalone): layar tidak mati sendiri selama aplikasi terbuka.
  // (Aplikasi Android sudah menjaga layar tetap menyala sendiri.)
  let wake = null;
  async function keepAwake() {
    if (APP || !standalone() || !('wakeLock' in navigator) || document.visibilityState !== 'visible' || wake) return;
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
    if (ANDROID) { setupApk(b); return; }
    if (!b) return;      // HP / scanner: selalu lewat APK (tombol topbar + pill)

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
 * Aplikasi Android (IJApp) sudah selalu layar penuh -> bagian ini dilewati.
 */
(function () {
  'use strict';
  const root = document.documentElement;
  if (window.IJ_APP || !root.requestFullscreen) return;     // aplikasi Android / iPhone Safari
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
