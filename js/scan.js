/* Instruction Job – halaman Scan Supply (Rit / Cycle / SEQ) */
(function () {
  'use strict';

  const $ = (id) => document.getElementById(id);
  const esc = IJ.esc;

  const st = {
    master: null,
    part: localStorage.getItem('ij_ptype') || '',
    data: null,
    busy: false,
  };

  const NG_TITLES = {
    SKIP_SEQ: ['MELOMPATI SEQ', 'Jangan lompat urutan!'],
    ALREADY_SUPPLIED: ['SEQ SUDAH DISUPPLY', 'SEQ ini sudah disupply!'],
    OUT_OF_CYCLE: ['BUKAN ISI CYCLE INI', 'SEQ milik cycle lain!'],
    NOT_IN_ORDER: ['SEQ TIDAK TERDAFTAR', 'Tidak ada di data Fix Order'],
    PART_MISMATCH: ['PART TIDAK SESUAI', 'Label part lain!'],
    NO_CYCLE: ['BELUM ADA CYCLE', 'Lakukan adjust dulu'],
    INVALID: ['LABEL TIDAK DIKENALI', 'Format QR salah'],
    EMPTY: ['SCAN KOSONG', 'Tidak ada data'],
  };
  const SOURCE_LABEL = { scanner: 'Scanner', manual: 'Manual', camera: 'Kamera' };
  const STATUS_LABEL = { done: 'Supplied', current: 'Next', pending: 'Waiting' };
  const CYCLE_STATUS = { OPEN: ['Berjalan', 'current'], DONE: ['Selesai', 'done'], ADJUSTED: ['Di-adjust', 'warn'] };

  const input = $('scanInput');
  const anyModalOpen = () => document.querySelector('.ij-overlay:not([hidden])') !== null;
  const focusInput = () => { if (!anyModalOpen() && document.activeElement !== input) input.focus({ preventScroll: true }); };
  const ptype = (code) => st.master.part_types.find((p) => p.code === code);
  const fmtDate = (d) => (d ? d.split('-').reverse().join('-') : '-');

  // ================= MASTER =================
  async function loadMaster() {
    st.master = await IJ.api('master');
    if (!ptype(st.part)) st.part = st.master.part_types[0].code;
    renderParts();
    renderUpload();
  }

  function renderParts() {
    $('partList').innerHTML = st.master.part_types.map((p) => {
      const s = st.master.summary[p.code] || {};
      const pct = s.item_count ? Math.round((s.done_count / s.item_count) * 100) : 0;
      const pos = s.rit ? `RIT-${s.rit} · Cycle ${s.cycle}` : 'Belum di-adjust';
      const seq = s.active ? `SEQ ${s.seq_start}–${s.seq_end}` : s.seq_start ? `Menunggu SEQ ${s.seq_start}` : '-';
      return `<button type="button" class="ij-ptype ${p.code === st.part ? 'is-active' : ''}" data-part="${esc(p.code)}">
        <span class="ij-ptype-no">#${p.sheet_no}</span>
        <span class="ij-ptype-txt">
          <b>${esc(p.name)}</b>
          <small>${esc(pos)} · ${esc(seq)}</small>
          <span class="ij-bar"><i style="width:${pct}%"></i></span>
        </span>
        <span class="ij-part-prog">${s.active ? `${s.done_count}/${s.item_count}` : '—'}</span>
      </button>`;
    }).join('');
  }

  function renderUpload() {
    const u = st.master.upload;
    $('uploadInfo').classList.toggle('is-empty', !u);
    $('uploadInfo').innerHTML = u
      ? `${IJ.icon('file')}<span><b>${fmtDate(u.shift_date)} · Shift ${u.shift}</b>
         <small>SEQ ${u.seq_first}–${u.seq_last} · ${u.row_count} unit · ${esc(u.time_first || '')}–${esc(u.time_last || '')}</small></span>`
      : `${IJ.icon('alert')}<span><b>Belum ada data Fix Order</b><small>Upload file di menu Upload Fix Order</small></span>`;
  }

  $('partList').addEventListener('click', (e) => {
    const b = e.target.closest('[data-part]');
    if (!b || b.dataset.part === st.part) return;
    st.part = b.dataset.part;
    localStorage.setItem('ij_ptype', st.part);
    renderParts();
    loadState();
  });

  // ================= STATE =================
  async function loadState() {
    try {
      apply(await IJ.api('state', { part: st.part }));
    } catch (err) {
      IJ.toast(err.message, 'error', 4000);
    }
    focusInput();
  }

  function apply(data) {
    st.data = data;
    const { part_type: pt, cycle, items, expected, pending, upload } = data;
    if (data.summary) st.master.summary = data.summary;
    if (upload !== undefined) st.master.upload = upload;
    // sinkron ringkasan tab part
    const sm = st.master.summary[pt.code] || {};
    if (cycle) Object.assign(sm, { rit: cycle.rit, cycle: cycle.cycle, seq_start: cycle.seq_start, seq_end: cycle.seq_end, done_count: cycle.done_count, item_count: cycle.item_count, active: true });
    else if (pending) Object.assign(sm, { rit: pending.rit, cycle: pending.cycle, seq_start: pending.seq_start, seq_end: null, done_count: 0, active: false });
    st.master.summary[pt.code] = sm;
    renderParts();
    renderUpload();

    // ---- hero
    $('heroPart').textContent = `#${pt.sheet_no} ${pt.name}`;
    $('hintPart').textContent = `${pt.code}|501`;
    $('heroRit').textContent = cycle ? `RIT-${cycle.rit}` : pending && pending.rit ? `RIT-${pending.rit}` : 'RIT -';
    $('heroCyc').textContent = cycle ? `CYCLE ${cycle.cycle}` : pending && pending.cycle ? `CYCLE ${pending.cycle}` : 'CYCLE -';
    const total = cycle ? cycle.item_count : pt.seq_per_cycle;
    const done = cycle ? cycle.done_count : 0;
    $('heroSeq').textContent = expected ? expected.seq : '---';
    $('heroPos').textContent = expected ? expected.position : '-';
    $('heroTotal').textContent = total;
    $('heroRange').textContent = cycle ? `SEQ ${cycle.seq_start}–${cycle.seq_end}` : 'SEQ -';
    $('ring').style.setProperty('--p', Math.round((done / total) * 100));
    $('ringPct').textContent = `${done}/${total}`;

    $('heroDl').innerHTML = pt.columns.map((c) => {
      const val = expected ? expected[c.key] : null;
      const miss = expected && c.spec && (val === null || val === undefined);
      return `<div class="${c.spec ? 'is-spec' : ''} ${miss ? 'is-missing' : ''}"><dt>${esc(c.label)}</dt><dd>${esc(miss ? '? belum ada master' : val ?? '-')}</dd></div>`;
    }).join('');
    $('hero').classList.toggle('is-pending', !cycle);
    $('heroPending').hidden = !!cycle;
    if (!cycle && pending) {
      $('pendingTitle').textContent = pending.rit ? `Menunggu RIT-${pending.rit} Cycle ${pending.cycle} (SEQ ${pending.seq_start})` : 'Belum ada cycle aktif';
      $('pendingMsg').textContent = pending.reason;
    }

    // ---- kanban table
    $('kanbanTitle').textContent = cycle ? `· #${pt.sheet_no} ${pt.name} · RIT-${cycle.rit} · Cycle ${cycle.cycle}` : '';
    $('nextInfo').textContent = cycle ? `Berikutnya: RIT-${cycle.next.rit} · Cycle ${cycle.next.cycle} · SEQ ${cycle.next.seq_start}` : 'Berikutnya: -';
    $('kanbanHead').innerHTML = `<tr><th>#</th><th>SEQ</th>${pt.columns.map((c) => `<th>${esc(c.label)}</th>`).join('')}<th>Status</th><th class="ij-hide-sm">Jam Order</th><th class="ij-hide-sm">Waktu Supply</th></tr>`;
    $('kanbanBody').innerHTML = items.length
      ? items.map((r) => `
        <tr class="is-${r.status}">
          <td class="ij-mono ij-muted">${r.position}</td>
          <td><span class="ij-seq-pill">${r.seq}</span></td>
          ${pt.columns.map((c) => {
            const v = r[c.key];
            const miss = c.spec && (v === null || v === undefined);
            return `<td class="${c.spec ? 'ij-spec' : ''} ${miss ? 'is-missing' : ''}">${esc(miss ? '?' : v ?? '-')}</td>`;
          }).join('')}
          <td><span class="ij-badge is-${r.status}">${STATUS_LABEL[r.status]}</span></td>
          <td class="ij-mono ij-hide-sm">${esc(r.time || '-')}</td>
          <td class="ij-mono ij-hide-sm">${IJ.fmtTime(r.supplied_at)}</td>
        </tr>`).join('')
      : `<tr><td colspan="${pt.columns.length + 5}" class="ij-empty">Belum ada cycle aktif. Klik <b>Adjust</b> untuk set RIT, Cycle &amp; SEQ awal.</td></tr>`;

    // ---- stats
    $('statOk').textContent = cycle ? cycle.ok_count : 0;
    $('statNg').textContent = cycle ? cycle.ng_count : 0;
    $('statLeft').textContent = cycle ? total - done : 0;

    renderLogs(data.logs);
    renderHistory(data.history, pt);
  }

  function renderLogs(logs) {
    if (!logs.length) {
      $('logList').innerHTML = '<li class="ij-empty">Belum ada aktivitas scan.</li>';
      return;
    }
    $('logList').innerHTML = logs.map((l) => {
      const ok = l.result === 'OK';
      const pos = l.rit ? `RIT-${l.rit} C${l.cycle} · ` : '';
      const title = ok ? `${pos}SEQ ${l.scanned} supplied` : `${pos}${(NG_TITLES[l.type] || ['NG'])[0]}`;
      return `<li class="${ok ? 'is-ok' : 'is-ng'}">
        <span class="ij-log-dot">${ok ? '✓' : '!'}</span>
        <div><b>${esc(title)}</b><small>${esc(l.message)}</small></div>
        <span class="ij-log-meta"><time>${IJ.fmtTime(l.at)}</time>${l.source ? `<em class="ij-src is-${esc(l.source)}">${esc(SOURCE_LABEL[l.source] || l.source)}</em>` : ''}</span>
      </li>`;
    }).join('');
  }

  function renderHistory(rows, pt) {
    $('historyTitle').textContent = `· #${pt.sheet_no} ${pt.name}`;
    $('historyBody').innerHTML = rows.length
      ? rows.map((h) => {
        const [lbl, cls] = CYCLE_STATUS[h.status] || [h.status, 'pending'];
        return `<tr>
          <td class="ij-mono"><b>RIT-${h.rit}</b></td>
          <td class="ij-mono">${h.cycle}</td>
          <td class="ij-mono">${h.seq_start}–${h.seq_end}</td>
          <td><span class="ij-badge is-${cls}">${lbl}</span></td>
          <td class="ij-mono">${h.ok}/${h.item_count} · <span class="${h.ng ? 'ij-text-ng' : ''}">${h.ng} NG</span></td>
          <td class="ij-hide-sm">${h.source === 'ADJUST' ? 'Adjust' : 'Auto'}</td>
          <td class="ij-mono ij-hide-sm">${IJ.fmtTime(h.started_at)}</td>
          <td class="ij-mono ij-hide-sm">${IJ.fmtTime(h.finished_at)}</td>
        </tr>`;
      }).join('')
      : '<tr><td colspan="8" class="ij-empty">Belum ada riwayat cycle.</td></tr>';
  }

  // ================= SCAN =================
  async function submitScan(raw, source = 'manual') {
    const code = String(raw || '').trim();
    resetBurst();
    if (!code || st.busy) return;
    st.busy = true;
    $('btnScan').disabled = true;
    try {
      const data = await IJ.api('scan', { part: st.part, code, source }, 'POST');
      apply(data);
      const s = data.scan;
      if (s.result === 'OK') {
        flashHero('ok');
        const ev = s.event;
        if (ev && ev.cycle_done) {
          IJ.beep('done');
          const n = ev.next;
          IJ.toast(n.pending
            ? `RIT-${ev.done.rit} Cycle ${ev.done.cycle} selesai! ${n.reason}`
            : `RIT-${ev.done.rit} Cycle ${ev.done.cycle} selesai → lanjut RIT-${n.rit} Cycle ${n.cycle} (SEQ ${n.seq_start})`, n.pending ? 'error' : 'success', 5000);
        } else {
          IJ.beep('ok');
          IJ.toast(`SEQ ${s.scanned} OK → lanjut SEQ ${data.expected ? data.expected.seq : '-'}`, 'success');
        }
      } else {
        flashHero('ng');
        IJ.beep('ng');
        showNg(s);
      }
    } catch (err) {
      IJ.beep('ng');
      IJ.toast(err.message, 'error', 4000);
    } finally {
      st.busy = false;
      $('btnScan').disabled = false;
      input.value = '';
      focusInput();
    }
  }

  // ================= DETEKSI SCANNER (BURST) vs KETIK MANUAL =================
  // Scanner HID mengetik ~5-20 ms per karakter, manusia biasanya > 80 ms.
  const BURST_GAP = 35;
  const BURST_IDLE = 80;
  const BURST_MIN = 2;
  let keyTimes = [];
  let edited = false;
  let idleTimer = null;
  const modeBadge = $('inputMode');

  function isBurst(times = keyTimes) {
    if (edited || times.length < BURST_MIN) return false;
    for (let i = 1; i < times.length; i++) {
      if (times[i] - times[i - 1] > BURST_GAP) return false;
    }
    return true;
  }
  function setMode(mode) {
    modeBadge.textContent = mode ? SOURCE_LABEL[mode] : '';
    modeBadge.className = `ij-src ${mode ? 'is-' + mode : ''}`;
    modeBadge.hidden = !mode;
  }
  function resetBurst() {
    keyTimes = [];
    edited = false;
    clearTimeout(idleTimer);
    setMode('');
  }

  input.addEventListener('keydown', (e) => {
    if (e.isComposing) return;
    if (e.key === 'Enter') {
      e.preventDefault();
      clearTimeout(idleTimer);
      submitScan(input.value, isBurst([...keyTimes, performance.now()]) ? 'scanner' : 'manual');
      return;
    }
    if (e.key === 'Backspace' || e.key === 'Delete') { edited = true; setMode('manual'); return; }
    if (e.key.length !== 1 || e.ctrlKey || e.metaKey || e.altKey) return;

    if (input.value === '') { keyTimes = []; edited = false; }
    keyTimes.push(performance.now());
    if (keyTimes.length >= BURST_MIN) setMode(isBurst() ? 'scanner' : 'manual');

    clearTimeout(idleTimer);
    idleTimer = setTimeout(() => {
      if (isBurst() && input.value.trim()) submitScan(input.value, 'scanner');
    }, BURST_IDLE);
  });
  input.addEventListener('paste', () => { edited = true; setMode('manual'); });

  $('scanForm').addEventListener('submit', (e) => {
    e.preventDefault();
    submitScan(input.value, isBurst() ? 'scanner' : 'manual');
  });

  function flashHero(kind) {
    const h = $('hero');
    h.dataset.state = kind;
    h.classList.remove('animate__headShake', 'animate__pulse');
    void h.offsetWidth;
    h.classList.add('animate__animated', kind === 'ok' ? 'animate__pulse' : 'animate__headShake');
    clearTimeout(flashHero.t);
    flashHero.t = setTimeout(() => { h.dataset.state = 'idle'; }, 1400);
  }

  // ================= MODALS =================
  let ngOpenedAt = 0;
  function openModal(el) { el.hidden = false; document.body.classList.add('ij-lock'); }
  function closeModal(el) {
    el.hidden = true;
    if (!anyModalOpen()) document.body.classList.remove('ij-lock');
    focusInput();
  }

  function showNg(s) {
    const [type, title] = NG_TITLES[s.type] || ['NG', 'Supply ditolak'];
    $('ngType').textContent = type;
    $('ngTitle').textContent = title;
    $('ngScanned').textContent = s.scanned ?? (s.code || '-');
    $('ngExpected').textContent = s.expected ?? '-';
    $('ngMsg').textContent = s.message;
    const m = $('ngModal');
    openModal(m);
    const box = m.querySelector('.ij-modal');
    box.classList.remove('animate__zoomIn');
    void box.offsetWidth;
    box.classList.add('animate__zoomIn');
    ngOpenedAt = Date.now();
    $('ngClose').focus();
  }
  $('ngClose').addEventListener('click', () => closeModal($('ngModal')));

  document.addEventListener('keydown', (e) => {
    if (e.key === 'Escape') {
      document.querySelectorAll('.ij-overlay:not([hidden])').forEach((m) => (m.id === 'camModal' ? stopCamera() : closeModal(m)));
    }
    // cegah Enter dari scanner langsung menutup popup NG (beri jeda 800ms)
    if (e.key === 'Enter' && !$('ngModal').hidden) {
      e.preventDefault();
      if (Date.now() - ngOpenedAt > 800) closeModal($('ngModal'));
    }
  });

  // ================= ADJUST =================
  const adj = { scope: 'ONE', cycle: 1, timer: null, reqId: 0, valid: false };

  function openAdjust() {
    if (!st.data) return;
    const { part_type: pt, cycle, pending } = st.data;
    const u = st.master.upload;
    const src = cycle || (pending && pending.rit ? pending : null);
    $('adjRit').value = src ? src.rit : 1;
    adj.cycle = src ? src.cycle : 1;
    $('adjSeq').value = src ? src.seq_start : (u ? u.seq_first : '');
    $('adjReason').value = '';
    $('adjSeqRange').textContent = u ? `(data aktif SEQ ${u.seq_first}–${u.seq_last})` : '(belum ada data upload)';
    $('adjScopeOne').textContent = `Hanya ${pt.name}`;
    $('adjCycle').innerHTML = Array.from({ length: pt.cycles_per_rit }, (_, i) => i + 1)
      .map((c) => `<button type="button" data-cycle="${c}" class="${c === adj.cycle ? 'is-active' : ''}">${c}</button>`).join('');
    setScope(adj.scope);
    openModal($('adjustModal'));
    $('adjSeq').focus();
    $('adjSeq').select();
    previewAdjust();
  }
  function setScope(scope) {
    adj.scope = scope;
    $('adjScope').querySelectorAll('[data-scope]').forEach((b) => b.classList.toggle('is-active', b.dataset.scope === scope));
  }
  $('adjScope').addEventListener('click', (e) => { const b = e.target.closest('[data-scope]'); if (b) setScope(b.dataset.scope); });
  $('adjCycle').addEventListener('click', (e) => {
    const b = e.target.closest('[data-cycle]');
    if (!b) return;
    adj.cycle = Number(b.dataset.cycle);
    $('adjCycle').querySelectorAll('[data-cycle]').forEach((x) => x.classList.toggle('is-active', x === b));
  });
  $('adjustModal').querySelectorAll('[data-step]').forEach((b) => b.addEventListener('click', () => {
    const v = Math.max(1, Math.min(999, (parseInt($('adjRit').value, 10) || 1) + Number(b.dataset.step)));
    $('adjRit').value = v;
  }));
  $('adjSeq').addEventListener('input', () => { clearTimeout(adj.timer); adj.timer = setTimeout(previewAdjust, 250); });

  async function previewAdjust() {
    const seq = $('adjSeq').value.trim();
    const box = $('adjPreview');
    adj.valid = false;
    if (!/^\d+$/.test(seq)) { box.innerHTML = '<p class="ij-muted">Isi SEQ awal untuk melihat isi cycle.</p>'; return; }
    const id = ++adj.reqId;
    try {
      const res = await IJ.api('preview', { part: st.part, seq });
      if (id !== adj.reqId) return;
      adj.valid = true;
      const pt = st.data.part_type;
      const specCols = pt.columns.filter((c) => c.spec);
      box.innerHTML = `<p class="ij-adj-ok">${IJ.icon('check')} Cycle berisi SEQ <b>${res.items[0].seq}–${res.items[res.items.length - 1].seq}</b></p>
        <div class="ij-adj-items">${res.items.map((r, i) => `<span><small>${i + 1}</small><b>${r.seq}</b><em>${esc(r.prod_suffix || '')}</em><em>${esc(specCols.map((c) => r[c.key] ?? '?').join(' · '))}</em></span>`).join('')}</div>`;
    } catch (err) {
      if (id !== adj.reqId) return;
      box.innerHTML = `<p class="ij-adj-err">${IJ.icon('alert')} ${esc(err.message)}</p>`;
    }
  }

  $('adjustForm').addEventListener('submit', async (e) => {
    e.preventDefault();
    const btn = $('adjSave');
    btn.disabled = true;
    try {
      const data = await IJ.api('adjust', {
        part: adj.scope === 'ALL' ? 'ALL' : st.part,
        view: st.part,
        rit: $('adjRit').value,
        cycle: adj.cycle,
        seq_start: $('adjSeq').value,
        reason: $('adjReason').value,
      }, 'POST');
      closeModal($('adjustModal'));
      apply(data);
      const c = data.cycle;
      IJ.toast(`${adj.scope === 'ALL' ? 'Semua part' : data.part_type.name}: RIT-${c.rit} Cycle ${c.cycle} · SEQ ${c.seq_start}–${c.seq_end}`, 'success', 3500);
    } catch (err) {
      IJ.toast(err.message, 'error', 4500);
    } finally {
      btn.disabled = false;
    }
  });
  $('adjustModal').querySelectorAll('[data-close]').forEach((b) => b.addEventListener('click', () => closeModal($('adjustModal'))));
  $('btnAdjust').addEventListener('click', openAdjust);
  document.addEventListener('click', (e) => { if (e.target.closest('[data-open-adjust]')) openAdjust(); });

  // ================= Sound & fullscreen =================
  const soundBtn = $('btnSound');
  const syncSound = () => soundBtn.classList.toggle('is-off', !IJ.sound.enabled);
  syncSound();
  soundBtn.addEventListener('click', () => { IJ.sound.toggle(); syncSound(); IJ.toast(IJ.sound.enabled ? 'Suara aktif' : 'Suara dimatikan'); focusInput(); });
  $('btnFullscreen').addEventListener('click', () => {
    if (!document.fullscreenElement) document.documentElement.requestFullscreen?.();
    else document.exitFullscreen?.();
    focusInput();
  });

  // ================= CAMERA (BarcodeDetector native) =================
  let stream = null, raf = null, detector = null;

  async function startCamera() {
    if (!('BarcodeDetector' in window)) {
      IJ.toast('Browser ini belum mendukung scan kamera native. Gunakan Chrome Android / scanner USB.', 'error', 4500);
      return;
    }
    if (!navigator.mediaDevices?.getUserMedia) {
      IJ.toast('Kamera butuh HTTPS atau localhost.', 'error', 4500);
      return;
    }
    try {
      detector = detector || new BarcodeDetector({ formats: ['qr_code'] });
      stream = await navigator.mediaDevices.getUserMedia({ video: { facingMode: 'environment' }, audio: false });
      const v = $('camVideo');
      v.srcObject = stream;
      await v.play();
      openModal($('camModal'));
      $('camHint').textContent = 'Arahkan QR label ke dalam kotak.';
      let last = 0;
      const loop = async (t) => {
        if (!stream) return;
        if (t - last > 200) {
          last = t;
          try {
            const codes = await detector.detect(v);
            if (codes.length) {
              const val = codes[0].rawValue;
              stopCamera();
              submitScan(val, 'camera');
              return;
            }
          } catch (e) { /* frame belum siap */ }
        }
        raf = requestAnimationFrame(loop);
      };
      raf = requestAnimationFrame(loop);
    } catch (err) {
      IJ.toast('Tidak bisa membuka kamera: ' + err.message, 'error', 4500);
      stopCamera();
    }
  }
  function stopCamera() {
    cancelAnimationFrame(raf);
    if (stream) stream.getTracks().forEach((t) => t.stop());
    stream = null;
    closeModal($('camModal'));
  }
  $('btnCamera').addEventListener('click', startCamera);
  $('camClose').addEventListener('click', stopCamera);

  // ================= Fokus selalu ke input scan =================
  document.addEventListener('click', (e) => {
    if (!e.target.closest('input, select, textarea, .ij-overlay')) setTimeout(focusInput, 50);
  });
  window.addEventListener('focus', focusInput);

  // Sinkron berkala (mis. ada scanner lain / upload baru) saat layar idle
  setInterval(() => {
    if (!st.busy && !anyModalOpen() && document.visibilityState === 'visible' && input.value === '') {
      IJ.api('state', { part: st.part }).then(apply).catch(() => {});
    }
  }, 15000);

  // ================= INIT =================
  (async function init() {
    try {
      await loadMaster();
      await loadState();
    } catch (err) {
      IJ.toast('Gagal memuat data: ' + err.message, 'error', 6000);
    }
  })();
})();
