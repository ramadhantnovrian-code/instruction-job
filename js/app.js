/* Instruction Job – helper bersama (clock, toast, api, sound) */
(function () {
  'use strict';

  const IJ = (window.IJ = {});

  // ---------- Clock ----------
  const pad = (n) => String(n).padStart(2, '0');
  function tick() {
    const d = new Date();
    const full = `${pad(d.getHours())}:${pad(d.getMinutes())}:${pad(d.getSeconds())}`;
    document.querySelectorAll('[data-clock]').forEach((el) => { el.textContent = full; });
  }
  tick();
  setInterval(tick, 1000);

  IJ.fmtTime = (iso) => {
    if (!iso) return '-';
    const d = new Date(iso);
    return `${pad(d.getHours())}:${pad(d.getMinutes())}:${pad(d.getSeconds())}`;
  };

  IJ.esc = (s) => String(s ?? '').replace(/[&<>"']/g, (c) => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]));

  // ---------- Sidebar show / hide (desktop) ----------
  const root = document.documentElement;
  const sideBtn = document.getElementById('btnSidebar');
  const syncSideBtn = () => {
    if (!sideBtn) return;
    const hidden = root.classList.contains('ij-side-hidden');
    sideBtn.setAttribute('aria-expanded', String(!hidden));
    sideBtn.title = hidden ? 'Tampilkan sidebar' : 'Sembunyikan sidebar';
  };
  syncSideBtn();
  // aktifkan animasi setelah render pertama (supaya tidak animasi saat halaman dibuka)
  requestAnimationFrame(() => requestAnimationFrame(() => root.classList.add('ij-ready')));
  if (sideBtn) {
    sideBtn.addEventListener('click', () => {
      const hidden = root.classList.toggle('ij-side-hidden');
      localStorage.setItem('ij_sidebar', hidden ? 'hidden' : 'shown');
      syncSideBtn();
    });
  }

  // ---------- Status server (sidebar) ----------
  IJ.setOnline = (on) => {
    const el = document.getElementById('serverStatus');
    if (!el) return;
    el.classList.toggle('is-off', !on);
    el.querySelector('span').textContent = on ? 'Server online' : 'Server offline';
  };

  // ---------- API ----------
  IJ.api = async (action, params = {}, method = 'GET') => {
    let url = `api/scan.php?action=${encodeURIComponent(action)}`;
    const opt = { method, headers: { Accept: 'application/json' } };
    if (method === 'GET') {
      Object.entries(params).forEach(([k, v]) => { url += `&${encodeURIComponent(k)}=${encodeURIComponent(v)}`; });
    } else {
      opt.headers['Content-Type'] = 'application/json';
      opt.body = JSON.stringify(params);
    }
    let res;
    try {
      res = await fetch(url, opt);
    } catch (e) {
      IJ.setOnline(false);
      throw new Error('Tidak bisa terhubung ke server');
    }
    IJ.setOnline(true);
    let data;
    try { data = await res.json(); } catch (e) { throw new Error('Respon server tidak valid'); }
    if (!res.ok || data.ok === false) throw new Error(data.message || `HTTP ${res.status}`);
    return data;
  };

  // ---------- Upload (multipart) ----------
  IJ.upload = async (action, formData) => {
    let res;
    try {
      res = await fetch(`api/scan.php?action=${encodeURIComponent(action)}`, { method: 'POST', body: formData, headers: { Accept: 'application/json' } });
    } catch (e) {
      throw new Error('Tidak bisa terhubung ke server');
    }
    let data;
    try { data = await res.json(); } catch (e) { throw new Error('Respon server tidak valid'); }
    if (!res.ok || data.ok === false) throw new Error(data.message || `HTTP ${res.status}`);
    return data;
  };

  // ---------- Icon kecil (SVG inline) ----------
  const ICONS = {
    file: '<path d="M14 2H6a2 2 0 0 0-2 2v16a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V8z"/><path d="M14 2v6h6"/>',
    alert: '<path d="M10.3 3.9 1.8 18a2 2 0 0 0 1.7 3h17a2 2 0 0 0 1.7-3L13.7 3.9a2 2 0 0 0-3.4 0z"/><path d="M12 9v4M12 17h.01"/>',
    check: '<path d="M20 6 9 17l-5-5"/>',
    download: '<path d="M21 15v4a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2v-4"/><path d="m7 10 5 5 5-5"/><path d="M12 15V3"/>',
    history: '<path d="M3 12a9 9 0 1 0 3-6.7L3 8"/><path d="M3 3v5h5"/><path d="M12 7v5l3 2"/>',
  };
  IJ.icon = (name) => `<svg class="ij-ic" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">${ICONS[name] || ''}</svg>`;

  // ---------- Konfirmasi (pengganti window.confirm bawaan browser) ----------
  /**
   * IJ.confirm({ title, message, html, okText, cancelText, icon, tone: 'warn' | 'danger' | 'info' }) -> Promise<boolean>
   * Fokus awal di tombol Batal supaya Enter dari scanner tidak langsung menyetujui.
   */
  IJ.confirm = (opt = {}) => new Promise((resolve) => {
    const tone = opt.tone || 'warn';
    const ov = document.createElement('div');
    ov.className = 'ij-overlay ij-confirm';
    ov.innerHTML = `<div class="ij-modal ij-modal-confirm is-${tone}" role="alertdialog" aria-modal="true">
        <div class="ij-modal-icon">${IJ.icon(opt.icon || (tone === 'info' ? 'history' : 'alert'))}</div>
        <h3></h3>
        <div class="ij-confirm-msg"></div>
        <div class="ij-modal-actions">
          <button type="button" class="ij-btn ij-btn-ghost" data-act="no"></button>
          <button type="button" class="ij-btn ${tone === 'danger' ? 'ij-btn-danger' : tone === 'warn' ? 'ij-btn-warn' : 'ij-btn-primary'}" data-act="yes"></button>
        </div>
      </div>`;
    ov.querySelector('h3').textContent = opt.title || 'Konfirmasi';
    const msg = ov.querySelector('.ij-confirm-msg');
    if (opt.html) msg.innerHTML = opt.html; else msg.textContent = opt.message || '';
    ov.querySelector('[data-act="no"]').textContent = opt.cancelText || 'Batal';
    ov.querySelector('[data-act="yes"]').textContent = opt.okText || 'Ya';
    const prevActive = document.activeElement;
    const done = (val) => {
      document.removeEventListener('keydown', onKey, true);
      ov.remove();
      if (!document.querySelector('.ij-overlay:not([hidden])')) document.body.classList.remove('ij-lock');
      if (prevActive && prevActive.focus) prevActive.focus({ preventScroll: true });
      resolve(val);
    };
    const onKey = (e) => {
      if (e.key === 'Escape') { e.preventDefault(); e.stopImmediatePropagation(); done(false); }
    };
    ov.addEventListener('click', (e) => {
      const b = e.target.closest('[data-act]');
      if (b) done(b.dataset.act === 'yes');
      else if (e.target === ov) done(false);
    });
    document.addEventListener('keydown', onKey, true);
    document.body.appendChild(ov);
    document.body.classList.add('ij-lock');
    ov.querySelector('[data-act="no"]').focus();
  });

  // ---------- Toast ----------
  IJ.toast = (msg, type = 'info', ms = 2600) => {
    const wrap = document.getElementById('toastWrap');
    if (!wrap) return;
    const el = document.createElement('div');
    el.className = `ij-toast is-${type} animate__animated animate__fadeInDown`;
    el.innerHTML = `<i></i><span>${IJ.esc(msg)}</span>`;
    wrap.appendChild(el);
    setTimeout(() => {
      el.classList.replace('animate__fadeInDown', 'animate__fadeOutUp');
      setTimeout(() => el.remove(), 500);
    }, ms);
  };

  // ---------- Sound (WebAudio, tanpa file) ----------
  let ctx = null;
  IJ.sound = { enabled: localStorage.getItem('ij_sound') !== '0' };
  IJ.sound.toggle = () => {
    IJ.sound.enabled = !IJ.sound.enabled;
    localStorage.setItem('ij_sound', IJ.sound.enabled ? '1' : '0');
    return IJ.sound.enabled;
  };
  function tone(freq, start, dur, type = 'sine', vol = 0.2) {
    const o = ctx.createOscillator();
    const g = ctx.createGain();
    o.type = type;
    o.frequency.value = freq;
    g.gain.setValueAtTime(0.0001, ctx.currentTime + start);
    g.gain.exponentialRampToValueAtTime(vol, ctx.currentTime + start + 0.01);
    g.gain.exponentialRampToValueAtTime(0.0001, ctx.currentTime + start + dur);
    o.connect(g).connect(ctx.destination);
    o.start(ctx.currentTime + start);
    o.stop(ctx.currentTime + start + dur + 0.05);
  }
  IJ.beep = (kind) => {
    if (!IJ.sound.enabled) return;
    try {
      ctx = ctx || new (window.AudioContext || window.webkitAudioContext)();
      if (ctx.state === 'suspended') ctx.resume();
      if (kind === 'ok') { tone(880, 0, 0.12); tone(1320, 0.1, 0.18); }
      else if (kind === 'done') { [660, 880, 1100, 1320].forEach((f, i) => tone(f, i * 0.12, 0.2)); }
      else { tone(220, 0, 0.25, 'square', 0.15); tone(180, 0.28, 0.35, 'square', 0.15); }
    } catch (e) { /* audio tidak tersedia */ }
    if (navigator.vibrate) navigator.vibrate(kind === 'ng' ? [200, 80, 200] : 60);
  };
})();
