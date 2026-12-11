/* Instruction Job – halaman Scan Supply (Rit / Cycle / SEQ) */
(function () {
  'use strict';

  const $ = (id) => document.getElementById(id);
  const esc = IJ.esc;

  const st = {
    master: null,
    data: null,
    busy: false,
  };

  const NG_TITLES = {
    WRONG_ORDER: ['URUTAN SALAH', 'Urutan part salah!'],
    WRONG_CYCLE: ['SALAH CYCLE', 'Cycle tertukar!'],
    PART_REQUIRED: ['LABEL LAMA', 'Label tanpa kode part'],
    UNKNOWN_PART: ['PART TIDAK DIKENAL', 'Kode part salah'],
    OUT_OF_RANGE: ['CYCLE TIDAK ADA', 'Nomor cycle di luar range'],
    PART_MISMATCH: ['PART TIDAK SESUAI', 'Label part lain!'],
    NO_CYCLE: ['BELUM ADA CYCLE', 'Lakukan adjust dulu'],
    INVALID: ['LABEL TIDAK DIKENALI', 'Format QR salah'],
    EMPTY: ['SCAN KOSONG', 'Tidak ada data'],
  };
  const SOURCE_LABEL = { scanner: 'Scanner', manual: 'Manual', camera: 'Kamera' };
  const PART_STATUS = { OPEN: ['Berjalan', 'current'], DONE: ['✓ OK', 'done'], ADJUSTED: ['Dilewati', 'skip'] };

  const input = $('scanInput');
  const anyModalOpen = () => document.querySelector('.ij-overlay:not([hidden])') !== null;
  const focusInput = () => { if (!anyModalOpen() && document.activeElement !== input) input.focus({ preventScroll: true }); };
  // HP / handheld: input tetap fokus (scanner bawaan handheld = keyboard) tapi keyboard layar tidak muncul
  // kecuali kolom scan disentuh langsung untuk ketik manual.
  if (window.matchMedia('(pointer: coarse)').matches) {
    input.setAttribute('inputmode', 'none');
    input.addEventListener('pointerdown', () => input.setAttribute('inputmode', 'text'));
    input.addEventListener('blur', () => input.setAttribute('inputmode', 'none'));
  }
  const fmtDate = (d) => (d ? d.split('-').reverse().join('-') : '-');
  const cpr = () => (st.master && st.master.part_types[0] ? st.master.part_types[0].cycles_per_rit : 2);
  const partOf = (code) => (st.master ? st.master.part_types.find((p) => p.code === code) : null);
  const partName = (code) => { const p = partOf(code); return p ? `#${p.sheet_no} ${p.name}` : code; };

  // ================= MASTER =================
  async function loadMaster() {
    st.master = await IJ.api('master');
    renderUpload();
  }

  function renderUpload() {
    const u = st.master.upload;
    $('uploadInfo').classList.toggle('is-empty', !u);
    $('uploadInfo').innerHTML = u
      ? `${IJ.icon('file')}<span><b>${fmtDate(u.shift_date)} · Shift ${u.shift}</b>
         <small>SEQ ${u.seq_first}–${u.seq_last} · ${u.row_count} unit · ${esc(u.time_first || '')}–${esc(u.time_last || '')}</small></span>`
      : `${IJ.icon('alert')}<span><b>Belum ada data Fix Order</b><small>Upload file di menu Upload Fix Order</small></span>`;
  }

  /** Urutan scan per cycle: #1 GDG -> #2 BDT, dengan status masing-masing. */
  function renderSteps(steps, cycle) {
    $('partList').innerHTML = steps.map((s) => {
      const label = cycle ? `${s.code}|${cycle.cycle}` : `${s.code}|-`;
      const stat = s.status === 'done' ? `OK ${IJ.fmtTime(s.done_at)}` : s.status === 'current' ? 'Scan sekarang' : cycle ? 'Menunggu' : '-';
      return `<div class="ij-ptype is-${s.status}">
        <span class="ij-ptype-no">${s.status === 'done' ? '✓' : '#' + s.sheet_no}</span>
        <span class="ij-ptype-txt">
          <b>${esc(s.name)}</b>
          <small>Label <code>${esc(label)}</code> · ${esc(stat)}</small>
        </span>
      </div>`;
    }).join('');
  }

  // ================= STATE =================
  async function loadState() {
    try {
      apply(await IJ.api('state'));
    } catch (err) {
      IJ.toast(err.message, 'error', 4000);
    }
    focusInput();
  }

  function apply(data) {
    st.data = data;
    const { cycle, items, pending, upload, today, steps, columns } = data;
    const exp = data.expected_part;
    if (upload !== undefined) st.master.upload = upload;
    renderUpload();
    renderSteps(steps, cycle);
    renderUndo(data.undo);

    // ---- hero
    $('heroPart').textContent = cycle && exp ? `Scan: ${partName(exp)}` : 'Grille → Back Door';
    $('heroRit').textContent = cycle ? `RIT-${cycle.rit}` : pending && pending.rit ? `RIT-${pending.rit}` : 'RIT -';
    $('heroCyc').textContent = cycle ? `${cycle.item_count} UNIT` : '- UNIT';
    $('heroCycle').textContent = cycle ? cycle.cycle : '-';
    $('heroCode').textContent = cycle && exp ? `${exp} | ${cycle.cycle}` : '-';
    $('heroCode').hidden = !cycle;
    $('heroRitTxt').textContent = cycle ? `RIT-${cycle.rit}` : 'RIT -';
    $('heroRange').textContent = cycle ? `SEQ ${cycle.seq_start}–${cycle.seq_end}` : 'SEQ -';
    $('heroUnits').textContent = cycle ? cycle.item_count : 0;
    $('ring').style.setProperty('--p', cycle ? Math.round(((cycle.cycle - 1) / cpr()) * 100) : 0);
    $('ringPct').textContent = `${cycle ? cycle.cycle : '-'}/${cpr()}`;

    const nx = cycle ? cycle.next : null;
    const doneN = steps.filter((s) => s.status === 'done').length;
    $('heroDl').innerHTML = [
      ['Part cycle ini', cycle ? `${doneN}/${steps.length} OK` : '-'],
      ['SEQ cycle ini', cycle ? `${cycle.seq_start} – ${cycle.seq_end}` : '-'],
      ['Jam order', items.length ? `${items[0].time || '-'} – ${items[items.length - 1].time || '-'}` : '-'],
      ['Berikutnya', nx ? `RIT‑${nx.rit} · Cycle ${nx.cycle}` : '-'],
    ].map(([k, v], i) => `<div class="${i === 3 ? 'is-spec' : ''}"><dt>${esc(k)}</dt><dd>${esc(v)}</dd></div>`).join('');
    $('hero').classList.toggle('is-pending', !cycle);
    $('heroPending').hidden = !!cycle;
    if (!cycle && pending) {
      $('pendingTitle').textContent = pending.rit ? `Menunggu RIT-${pending.rit} Cycle ${pending.cycle} (SEQ ${pending.seq_start})` : 'Belum ada cycle aktif';
      $('pendingMsg').textContent = pending.reason;
    }

    // ---- kanban table (gabungan kolom semua part)
    $('kanbanTitle').textContent = cycle ? `· RIT-${cycle.rit} · Cycle ${cycle.cycle}` : '';
    $('nextInfo').textContent = cycle ? `Berikutnya: RIT-${nx.rit} · Cycle ${nx.cycle} · SEQ ${nx.seq_start}` : 'Berikutnya: -';
    const doneParts = cycle ? steps.filter((x) => x.status === 'done').map((x) => x.code) : [];
    const isDone = (c) => !!c.part && doneParts.includes(c.part);
    $('kanbanHead').innerHTML = `<tr><th>Unit</th><th>SEQ</th>${columns.map((c) => `<th class="${c.part ? 'ij-th-part' : ''} ${isDone(c) ? 'is-part-done' : ''}">${esc(c.label)}${c.part ? `<small>${esc(c.part)}${isDone(c) ? ' ✓ OK' : ''}</small>` : ''}</th>`).join('')}<th class="ij-hide-sm">Jam Order</th></tr>`;
    $('kanbanBody').innerHTML = items.length
      ? items.map((r) => `
        <tr>
          <td class="ij-mono ij-muted">${r.position}</td>
          <td><span class="ij-seq-pill">${r.seq}</span></td>
          ${columns.map((c) => {
            const v = r[c.key];
            const miss = c.spec && (v === null || v === undefined);
            return `<td class="${c.spec ? 'ij-spec' : ''} ${miss ? 'is-missing' : ''} ${isDone(c) ? 'is-part-done' : ''}">${esc(miss ? '?' : v ?? '-')}</td>`;
          }).join('')}
          <td class="ij-mono ij-hide-sm">${esc(r.time || '-')}</td>
        </tr>`).join('')
      : `<tr><td colspan="${columns.length + 3}" class="ij-empty">Belum ada cycle aktif. Klik <b>Adjust</b> untuk set RIT, Cycle &amp; SEQ awal.</td></tr>`;

    // ---- stats
    $('statOk').textContent = today.cycles;
    $('statUnits').textContent = today.units;
    $('statNg').textContent = today.ng;

    renderLogs(data.logs);
    renderHistory(data.history, data.parts);
  }

  function renderLogs(logs) {
    if (!logs.length) {
      $('logList').innerHTML = '<li class="ij-empty">Belum ada aktivitas scan.</li>';
      return;
    }
    $('logList').innerHTML = logs.map((l) => {
      const ok = l.result === 'OK';
      const pos = l.rit ? `RIT-${l.rit} C${l.cycle} · ` : '';
      const title = ok ? `${pos}${l.part} OK` : `${pos}${(NG_TITLES[l.type] || ['NG'])[0]}`;
      return `<li class="${ok ? 'is-ok' : 'is-ng'}">
        <span class="ij-log-dot">${ok ? '✓' : '!'}</span>
        <div><b>${esc(title)}</b><small>${esc(l.message)}</small></div>
        <span class="ij-log-meta"><time>${IJ.fmtTime(l.at)}</time>${l.source ? `<em class="ij-src is-${esc(l.source)}">${esc(SOURCE_LABEL[l.source] || l.source)}</em>` : ''}</span>
      </li>`;
    }).join('');
  }

  function renderHistory(rows, parts) {
    $('historyHead').innerHTML = `<tr><th>Rit</th><th>Cycle</th><th>SEQ</th>${parts.map((p) => `<th>${esc(p.code)}</th>`).join('')}<th>NG</th>
      <th class="ij-hide-sm">Sumber</th><th class="ij-hide-sm">Selesai</th></tr>`;
    $('historyBody').innerHTML = rows.length
      ? rows.map((h) => {
        const st8 = parts.map((p) => h.parts[p.code]);
        const rowCls = st8.every((x) => x === 'DONE') ? 'is-done-row' : st8.some((x) => x === 'OPEN') ? 'is-current' : st8.some((x) => x === 'DONE') ? '' : 'is-skipped';
        return `<tr class="${rowCls}">
          <td class="ij-mono"><b>RIT-${h.rit}</b></td>
          <td class="ij-mono">${h.cycle}</td>
          <td class="ij-mono">${h.seq_start}–${h.seq_end}</td>
          ${parts.map((p) => {
            const [lbl, cls] = PART_STATUS[h.parts[p.code]] || ['-', 'pending'];
            return `<td><span class="ij-badge is-${cls}">${lbl}</span></td>`;
          }).join('')}
          <td class="ij-mono"><span class="${h.ng ? 'ij-text-ng' : ''}">${h.ng}</span></td>
          <td class="ij-hide-sm">${h.source === 'ADJUST' ? 'Adjust' : 'Auto'}</td>
          <td class="ij-mono ij-hide-sm">${IJ.fmtTime(h.finished_at)}</td>
        </tr>`;
      }).join('')
      : `<tr><td colspan="${parts.length + 6}" class="ij-empty">Belum ada riwayat cycle.</td></tr>`;
  }

  // ================= SCAN =================
  /** @returns {Promise<object|null>} hasil scan dari server */
  async function submitScan(raw, source = 'manual') {
    const code = String(raw || '').trim();
    resetBurst();
    if (!code || st.busy) return null;
    if (!st.master) { IJ.toast('Data masih dimuat, scan ulang sebentar lagi.', 'error', 2500); input.value = ''; return null; }
    if (!$('ngModal').hidden) closeModal($('ngModal'));   // scan baru -> popup NG lama ditutup
    st.busy = true;
    $('btnScan').disabled = true;
    try {
      const data = await IJ.api('scan', { code, source }, 'POST');
      apply(data);
      const s = data.scan;
      if (s.result === 'OK') {
        flashHero('ok');
        const ev = s.event;
        if (ev.cycle_done) {
          const n = ev.next;
          IJ.beep(n.cycle === 1 && !n.pending ? 'done' : 'ok');
          IJ.toast(n.pending
            ? `RIT-${ev.done.rit} Cycle ${ev.done.cycle} lengkap! ${n.reason}`
            : `RIT-${ev.done.rit} Cycle ${ev.done.cycle} lengkap → lanjut RIT-${n.rit} Cycle ${n.cycle}`, n.pending ? 'error' : 'success', 4500);
        } else {
          IJ.beep('ok');
          IJ.toast(`${ev.part_done} OK → sekarang scan ${partName(ev.next_part)}`, 'success', 3500);
        }
      } else {
        flashHero('ng');
        IJ.beep('ng');
        showNg(s);
      }
      return s;
    } catch (err) {
      IJ.beep('ng');
      IJ.toast(err.message, 'error', 4000);
      return null;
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
    $('ngScanned').textContent = s.scanned_part ? `${s.scanned_part}|${s.scanned}` : s.scanned ?? (s.code || '-');
    $('ngExpected').textContent = s.expected_part ? `${s.expected_part}|${s.expected}` : '-';
    $('ngScanned').previousElementSibling.textContent = 'Discan';
    $('ngExpected').previousElementSibling.textContent = 'Harusnya';
    $('ngMsg').textContent = s.message;
    const m = $('ngModal');
    openModal(m);
    const box = m.querySelector('.ij-modal');
    box.classList.remove('animate__zoomIn');
    void box.offsetWidth;
    box.classList.add('animate__zoomIn');
    ngOpenedAt = Date.now();
    // fokus tetap di kolom scan: scan berikutnya langsung diproses tanpa perlu tap/klik dulu
    input.value = '';
    input.focus({ preventScroll: true });
  }
  $('ngClose').addEventListener('click', () => closeModal($('ngModal')));

  document.addEventListener('keydown', (e) => {
    if (e.key === 'Escape') {
      document.querySelectorAll('.ij-overlay:not([hidden])').forEach((m) => (m.id === 'camModal' ? stopCamera() : closeModal(m)));
    }
    // Enter menutup popup NG (jeda 800ms supaya Enter dari scan yang salah tidak langsung menutupnya).
    // Bila Enter berasal dari scan baru di kolom input, scan itu tetap diproses oleh handler input.
    if (e.key === 'Enter' && !$('ngModal').hidden) {
      e.preventDefault();
      if (Date.now() - ngOpenedAt > 800) closeModal($('ngModal'));
    }
  });

  // Ketikan scanner yang "nyasar" (fokus sedang di tombol / popup NG / area lain) dialihkan ke kolom scan.
  // Fokus dipindah di fase capture, jadi karakter langsung masuk ke kolom scan.
  document.addEventListener('keydown', (e) => {
    if (e.target === input || e.isComposing || e.ctrlKey || e.metaKey || e.altKey || e.key.length !== 1) return;
    const ngOpen = !$('ngModal').hidden;
    const typingElsewhere = e.target.closest && e.target.closest('input, select, textarea, [contenteditable]');
    if (ngOpen || (!anyModalOpen() && !typingElsewhere)) input.focus({ preventScroll: true });
  }, true);

  // ================= ADJUST (selalu semua part, 2 langkah: pilih -> konfirmasi) =================
  const adj = { cycle: 1, reqId: 0, check: null, confirm: false, starts: [] };
  const posTxt = (p) => (p && p.rit ? `RIT-${p.rit} · Cycle ${p.cycle}` : 'Belum ada');
  const START_MARK = { done: '✓ ', current: '● ', partial: '◐ ', none: '' };

  function setConfirm(on) {
    adj.confirm = on;
    $('adjFields').hidden = on;
    $('adjConfirm').hidden = !on;
    $('adjCancel').textContent = on ? 'Kembali' : 'Batal';
    $('adjSave').textContent = on ? 'Ya, ubah posisi' : 'Lanjut';
    $('adjSave').classList.toggle('ij-btn-warn', on && !!(adj.check && adj.check.skipped.length));
  }

  async function openAdjust() {
    if (!st.data) return;
    const { cycle, pending } = st.data;
    const u = st.master.upload;
    const src = cycle || (pending && pending.rit ? pending : null);
    $('adjRit').value = src ? src.rit : 1;
    adj.cycle = src ? src.cycle : 1;
    adj.check = null;
    $('adjReason').value = '';
    setConfirm(false);
    $('adjSeqRange').textContent = u ? `(data aktif SEQ ${u.seq_first}–${u.seq_last})` : '(belum ada data upload)';
    $('adjCycle').innerHTML = Array.from({ length: cpr() }, (_, i) => i + 1)
      .map((c) => `<button type="button" data-cycle="${c}" class="${c === adj.cycle ? 'is-active' : ''}">${c}</button>`).join('');
    const sel = $('adjSeq');
    sel.innerHTML = '<option value="">Memuat…</option>';
    openModal($('adjustModal'));
    try {
      const { starts } = await IJ.api('starts');
      adj.starts = starts;
      let want = src ? src.seq_start : null;
      const w = starts.find((x) => x.seq === want);
      if (!w || w.status === 'done') want = (starts.find((x) => x.status !== 'done') || {}).seq;
      sel.innerHTML = starts.length
        ? starts.map((x) => {
          const note = x.status === 'done' ? ' · sudah disupply'
            : x.status === 'current' ? ' · posisi sekarang'
              : x.status === 'partial' ? ` · ${x.done_parts.join('+')} sudah` : '';
          return `<option value="${x.seq}" ${x.seq === want ? 'selected' : ''} ${x.status === 'done' ? 'disabled' : ''}>${START_MARK[x.status]}SEQ ${x.seq} – ${x.seq_end}${note}</option>`;
        }).join('')
        : '<option value="">Belum ada data upload</option>';
    } catch (err) {
      sel.innerHTML = '<option value="">Gagal memuat</option>';
      IJ.toast(err.message, 'error', 4000);
    }
    sel.focus();
    previewAdjust();
  }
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
  $('adjSeq').addEventListener('change', previewAdjust);

  /** Peringatan hasil cek server (cycle dilewati / mundur / sebagian part sudah OK). */
  function checkNotes(ck) {
    const out = [];
    if (!ck) return out;
    if (ck.blocked) out.push(['err', ck.blocked]);
    if (ck.skipped.length) {
      out.push(['warn', `<b>${ck.skipped.length} cycle belum discan akan dilewati:</b> `
        + ck.skipped.map((x) => `SEQ ${x.seq}–${x.seq_end}${x.done_parts.length ? ` (${x.done_parts.join('+')} sudah)` : ''}`).join(', ')
        + '. Keterangan wajib diisi.']);
    }
    if (ck.direction === 'backward') out.push(['info', 'Posisi <b>mundur</b> dari posisi sekarang. Pastikan unit di line memang belum disupply.']);
    if (ck.target && ck.target.status === 'partial') {
      out.push(['info', `${ck.target.done_parts.join(' + ')} untuk cycle ini sudah OK → langsung lanjut scan part berikutnya (tidak disupply dua kali).`]);
    }
    return out;
  }
  const notesHtml = (notes) => notes.map(([t, m]) => `<p class="ij-adj-${t === 'err' ? 'err' : t === 'warn' ? 'warn' : 'info'}">${IJ.icon(t === 'info' ? 'history' : 'alert')} <span>${m}</span></p>`).join('');

  async function previewAdjust() {
    const seq = $('adjSeq').value;
    const box = $('adjPreview');
    adj.check = null;
    $('adjReasonNote').textContent = '(opsional)';
    if (!/^\d+$/.test(seq)) { box.innerHTML = '<p class="ij-muted">Pilih SEQ awal untuk melihat isi cycle.</p>'; return; }
    const id = ++adj.reqId;
    try {
      const res = await IJ.api('preview', { seq });
      if (id !== adj.reqId) return;
      adj.check = res.check;
      if (res.check.skipped.length) $('adjReasonNote').textContent = '(wajib – ada cycle dilewati)';
      const specCols = res.columns.filter((c) => c.spec);
      box.innerHTML = notesHtml(checkNotes(res.check))
        + `<p class="ij-adj-ok">${IJ.icon('check')} Cycle berisi SEQ <b>${res.items[0].seq}–${res.items[res.items.length - 1].seq}</b></p>
        <div class="ij-adj-items">${res.items.map((r, i) => `<span><small>${i + 1}</small><b>${r.seq}</b><em>${esc(r.prod_suffix || '')}</em><em>${esc(specCols.map((c) => r[c.key] ?? '?').join(' · '))}</em></span>`).join('')}</div>`;
    } catch (err) {
      if (id !== adj.reqId) return;
      box.innerHTML = `<p class="ij-adj-err">${IJ.icon('alert')} ${esc(err.message)}</p>`;
    }
  }

  function showConfirm() {
    const ck = adj.check;
    const { cycle, pending } = st.data;
    const cur = cycle || (pending && pending.rit ? pending : null);
    const t = ck.target;
    const rit = parseInt($('adjRit').value, 10);
    const reason = $('adjReason').value.trim();
    $('adjConfirm').innerHTML = `
      <p class="ij-adj-ask">Pastikan posisi baru sudah benar</p>
      <div class="ij-adj-cmp">
        <div><small>Sekarang</small><b>${esc(posTxt(cur))}</b><span>${cur && cur.seq_start ? `SEQ ${cur.seq_start}${cur.seq_end ? '–' + cur.seq_end : ''}` : '-'}</span></div>
        <i aria-hidden="true">→</i>
        <div class="is-new"><small>Baru</small><b>RIT-${rit} · Cycle ${adj.cycle}</b><span>SEQ ${t.seq}–${t.seq_end}</span></div>
      </div>
      ${notesHtml(checkNotes(ck).filter(([k]) => k !== 'err'))}
      <p class="ij-muted ij-adj-reason">Keterangan: ${reason ? esc(reason) : '-'}</p>`;
    setConfirm(true);
    $('adjSave').focus();
  }

  $('adjustForm').addEventListener('submit', async (e) => {
    e.preventDefault();
    const ck = adj.check;
    if (!adj.confirm) {
      // langkah 1: validasi lalu tampilkan konfirmasi
      if (!/^[1-9]\d{0,2}$/.test($('adjRit').value)) { IJ.toast('RIT harus 1 – 999.', 'error'); $('adjRit').focus(); return; }
      if (!ck || !ck.target) { IJ.toast('Pilih SEQ awal cycle yang valid.', 'error'); return; }
      if (ck.blocked) { IJ.toast(ck.blocked, 'error', 5000); return; }
      if (ck.skipped.length && !$('adjReason').value.trim()) {
        IJ.toast('Ada cycle yang dilewati. Isi keterangan alasan adjust.', 'error', 4500);
        $('adjReason').focus();
        return;
      }
      showConfirm();
      return;
    }
    // langkah 2: simpan
    const btn = $('adjSave');
    btn.disabled = true;
    try {
      const data = await IJ.api('adjust', {
        rit: $('adjRit').value,
        cycle: adj.cycle,
        seq_start: $('adjSeq').value,
        reason: $('adjReason').value,
      }, 'POST');
      closeModal($('adjustModal'));
      apply(data);
      const c = data.cycle;
      IJ.toast(`Semua part: RIT-${c.rit} Cycle ${c.cycle} · SEQ ${c.seq_start}–${c.seq_end}`, 'success', 3500);
    } catch (err) {
      IJ.toast(err.message, 'error', 5000);
      setConfirm(false);
      previewAdjust();
    } finally {
      btn.disabled = false;
    }
  });
  $('adjCancel').addEventListener('click', () => { if (adj.confirm) setConfirm(false); else closeModal($('adjustModal')); });
  $('adjustModal').querySelectorAll('[data-close]').forEach((b) => b.addEventListener('click', () => closeModal($('adjustModal'))));

  // ================= BATALKAN ADJUST =================
  function renderUndo(undo) {
    $('undoBar').hidden = !undo;
    if (!undo) return;
    $('undoText').innerHTML = `Adjust ${IJ.fmtTime(undo.at)} ke <b>${esc(posTxt(undo.from))}</b> (SEQ ${undo.from.seq_start}). Salah? Kembali ke ${esc(posTxt(undo.to))} · SEQ ${undo.to.seq_start}.`;
  }
  $('btnUndo').addEventListener('click', async () => {
    const u = st.data && st.data.undo;
    if (!u) return;
    const ok = await IJ.confirm({
      title: 'Batalkan adjust?',
      html: `<div class="ij-adj-cmp">
          <div><small>Sekarang</small><b>${esc(posTxt(u.from))}</b><span>SEQ ${u.from.seq_start}–${u.from.seq_end}</span></div>
          <i aria-hidden="true">→</i>
          <div class="is-new"><small>Kembali ke</small><b>${esc(posTxt(u.to))}</b><span>SEQ ${u.to.seq_start}–${u.to.seq_end}</span></div>
        </div>`,
      okText: 'Ya, batalkan',
      cancelText: 'Tidak',
      tone: 'warn',
    });
    if (!ok) { focusInput(); return; }
    try {
      apply(await IJ.api('undo', { batch: u.batch }, 'POST'));
      IJ.toast(`Adjust dibatalkan → ${posTxt(u.to)} · SEQ ${u.to.seq_start}`, 'success', 4000);
    } catch (err) {
      IJ.toast(err.message, 'error', 5000);
      loadState();
    }
    focusInput();
  });
  $('btnAdjust').addEventListener('click', openAdjust);
  document.addEventListener('click', (e) => { if (e.target.closest('[data-open-adjust]')) openAdjust(); });

  // ================= Sound & fullscreen =================
  const soundBtn = $('btnSound');
  const syncSound = () => soundBtn.classList.toggle('is-off', !IJ.sound.enabled);
  syncSound();
  soundBtn.addEventListener('click', () => { IJ.sound.toggle(); syncSound(); IJ.toast(IJ.sound.enabled ? 'Suara aktif' : 'Suara dimatikan'); focusInput(); });
  $('btnFullscreen').addEventListener('click', () => {
    // saklar layar penuh otomatis (diingat per device, lihat js/pwa.js)
    if (window.IJFS) {
      const on = !document.fullscreenElement;
      window.IJFS.set(on);
      IJ.toast(on ? 'Layar penuh otomatis: ON' : 'Layar penuh otomatis: OFF', 'info', 2000);
    } else if (!document.fullscreenElement) document.documentElement.requestFullscreen?.();
    else document.exitFullscreen?.();
    focusInput();
  });

  // ================= CAMERA (HP) =================
  // Pakai BarcodeDetector bila ada (Chrome Android), selain itu jsQR (iOS / browser lain).
  // Kamera tetap terbuka setelah scan OK -> bisa langsung scan GDG lalu BDT. NG -> kamera ditutup.
  const cam = { stream: null, raf: 0, detector: null, canvas: null, lastVal: '', lastAt: 0, paused: false };

  async function makeDetector() {
    if (!('BarcodeDetector' in window)) return null;
    try {
      const f = await BarcodeDetector.getSupportedFormats();
      return f.includes('qr_code') ? new BarcodeDetector({ formats: ['qr_code'] }) : null;
    } catch (e) { return null; }
  }

  function decodeJsQR(v) {
    if (typeof window.jsQR !== 'function' || !v.videoWidth) return null;
    const scale = Math.min(1, 640 / Math.max(v.videoWidth, v.videoHeight));
    const w = Math.round(v.videoWidth * scale), h = Math.round(v.videoHeight * scale);
    const c = cam.canvas || (cam.canvas = document.createElement('canvas'));
    if (c.width !== w) c.width = w;
    if (c.height !== h) c.height = h;
    const ctx = c.getContext('2d', { willReadFrequently: true });
    ctx.drawImage(v, 0, 0, w, h);
    const r = window.jsQR(ctx.getImageData(0, 0, w, h).data, w, h, { inversionAttempts: 'dontInvert' });
    return r ? r.data : null;
  }

  function camNextText() {
    const d = st.data;
    $('camNext').innerHTML = d && d.cycle && d.expected_part
      ? `Berikutnya: <b>${esc(d.expected_part)}|${d.cycle.cycle}</b> · ${esc(partName(d.expected_part))}`
      : '';
  }

  // ----- Aplikasi Android: kamera native (ZXing), panel kamera di atas, halaman tetap terlihat di bawahnya -----
  const NATIVE_CAM = window.IJ_APP && typeof IJNative.scanStart === 'function';
  function nativeHint(prefix = '') {
    const d = st.data;
    const next = d && d.cycle && d.expected_part ? `Berikutnya: ${d.expected_part}|${d.cycle.cycle} · ${partName(d.expected_part)}` : 'Arahkan QR label ke dalam kotak';
    return prefix ? `${prefix}  ·  ${next}` : next;
  }
  if (NATIVE_CAM) {
    window.IJNativeScan = {
      async onCode(val) {
        const res = await submitScan(String(val), 'camera');
        // OK -> kamera lanjut ke label berikutnya; NG / gagal kirim -> kamera ditutup, popup NG terlihat penuh
        if (res && res.result === 'OK') IJNative.scanResume(nativeHint(`✓ ${res.scanned_part}|${res.scanned} OK`));
        else IJNative.scanStop();
      },
      onClose() { focusInput(); },
      onError(msg) { IJ.toast(msg, 'error', 6000); focusInput(); },
    };
    $('btnFullscreen').hidden = true;          // aplikasi sudah selalu layar penuh
  }

  async function startCamera() {
    if (NATIVE_CAM) {
      if (IJNative.hasCamera && !IJNative.hasCamera()) { IJ.toast('Device ini tidak punya kamera.', 'error', 4000); return; }
      IJNative.scanStart(nativeHint());
      return;
    }
    if (!window.isSecureContext || !navigator.mediaDevices?.getUserMedia) {
      // HP Android di Chrome: kamera http diblokir -> arahkan ke aplikasi (kamera native, tanpa setting Chrome)
      if (/Android/i.test(navigator.userAgent)) {
        IJ.toast('Kamera hanya bisa di aplikasi Instruction Job. Tekan tombol "Install" untuk memasang aplikasinya.', 'error', 7000);
        return;
      }
      IJ.toast(`Kamera diblokir Chrome karena alamat http. Buka chrome://flags/#unsafely-treat-insecure-origin-as-secure, isi ${location.origin}, Enabled, lalu Relaunch.`, 'error', 10000);
      return;
    }
    if (!cam.detector) cam.detector = await makeDetector();
    if (!cam.detector && typeof window.jsQR !== 'function') {
      IJ.toast('Pembaca QR tidak tersedia di browser ini.', 'error', 4500);
      return;
    }
    try {
      cam.stream = await navigator.mediaDevices.getUserMedia({
        video: { facingMode: { ideal: 'environment' }, width: { ideal: 1280 }, height: { ideal: 720 } }, audio: false,
      });
      const v = $('camVideo');
      v.srcObject = cam.stream;
      await v.play();
      openModal($('camModal'));
      $('camHint').textContent = 'Arahkan QR label ke dalam kotak.';
      camNextText();
      cam.paused = false;
      let last = 0;
      const loop = async (t) => {
        if (!cam.stream) return;
        if (!cam.paused && t - last > 180) {
          last = t;
          let val = null;
          try {
            if (cam.detector) {
              const codes = await cam.detector.detect(v);
              val = codes.length ? codes[0].rawValue : null;
            } else {
              val = decodeJsQR(v);
            }
          } catch (e) { /* frame belum siap */ }
          // label yang sama tidak diproses ulang dalam 3 detik
          if (val && cam.stream && !(val === cam.lastVal && Date.now() - cam.lastAt < 3000)) {
            cam.lastVal = val;
            cam.lastAt = Date.now();
            cam.paused = true;
            navigator.vibrate?.(60);
            $('camHint').textContent = `Terbaca: ${val} — memproses…`;
            const res = await submitScan(val, 'camera');
            if (!res || res.result !== 'OK') {
              stopCamera(res ? false : true);
              return;
            }
            $('camHint').textContent = `${res.scanned_part}|${res.scanned} OK. Arahkan ke label berikutnya.`;
            camNextText();
            setTimeout(() => { cam.paused = false; }, 700);
          }
        }
        cam.raf = requestAnimationFrame(loop);
      };
      cam.raf = requestAnimationFrame(loop);
    } catch (err) {
      const msg = err.name === 'NotAllowedError' ? 'Izin kamera ditolak. Izinkan kamera di pengaturan browser.'
        : err.name === 'NotFoundError' ? 'Kamera tidak ditemukan.' : err.message;
      IJ.toast('Tidak bisa membuka kamera: ' + msg, 'error', 5000);
      stopCamera();
    }
  }
  function stopCamera(refocus = true) {
    cancelAnimationFrame(cam.raf);
    if (cam.stream) cam.stream.getTracks().forEach((t) => t.stop());
    cam.stream = null;
    $('camVideo').srcObject = null;
    const m = $('camModal');
    if (!m.hidden) {
      m.hidden = true;
      if (!anyModalOpen()) document.body.classList.remove('ij-lock');
      if (refocus) focusInput();
    }
  }
  $('btnCamera').addEventListener('click', startCamera);
  $('camClose').addEventListener('click', () => stopCamera());

  // ================= Fokus selalu ke input scan =================
  document.addEventListener('click', (e) => {
    if (!e.target.closest('input, select, textarea, .ij-overlay')) setTimeout(focusInput, 50);
  });
  // Kolom scan SELALU aktif: setelah OK, NG, error, klik tombol, dsb. fokus langsung kembali.
  // Pengecualian: sedang mengisi kolom lain (form Adjust) atau popup Adjust / Kamera terbuka.
  input.addEventListener('blur', () => setTimeout(() => {
    const a = document.activeElement;
    if (a && a !== input && a.closest && a.closest('input, select, textarea, [contenteditable]')) return;
    if (anyModalOpen() && $('ngModal').hidden) return;
    if (document.visibilityState !== 'visible') return;
    input.focus({ preventScroll: true });
  }, 0));
  window.addEventListener('focus', focusInput);
  // aktif lagi saat kembali ke tab / aplikasi PWA dibuka lagi / halaman dipulihkan dari tombol Back
  document.addEventListener('visibilitychange', () => { if (document.visibilityState === 'visible') focusInput(); });
  window.addEventListener('pageshow', focusInput);

  // Sinkron berkala (mis. ada scanner lain / upload baru) saat layar idle
  setInterval(() => {
    if (!st.busy && !anyModalOpen() && document.visibilityState === 'visible' && input.value === '') {
      IJ.api('state').then(apply).catch(() => {});
    }
  }, 15000);

  // ================= INIT =================
  (async function init() {
    focusInput();   // kolom scan langsung aktif sejak halaman dibuka (sebelum data selesai dimuat)
    try {
      await loadMaster();
      await loadState();
    } catch (err) {
      IJ.toast('Gagal memuat data: ' + err.message, 'error', 6000);
    }
  })();
})();
