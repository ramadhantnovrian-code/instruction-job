/* Instruction Job – halaman Print QR (label cycle & kanban cycle)
 * Isi QR = kode part + nomor cycle ("GDG|1", "BDT|2"). 1 cycle = 8 SEQ (8 unit mobil).
 * SEQ awal hanya boleh awal cycle (tiap 8 baris dari SEQ pertama data upload).
 */
(function () {
  'use strict';

  const $ = (id) => document.getElementById(id);
  const esc = IJ.esc;
  let mode = 'label';
  let size = 'md';
  let master = null;
  let orders = [];
  let starts = [];   // SEQ awal cycle yang valid (dari server, sama dengan pilihan Adjust)

  const cfg = () => master && master.part_types[0];
  /** Part yang diprint (Semua part = urutan scan: GDG lalu BDT). */
  const selParts = () => (!master ? [] : $('fPart').value === 'ALL' ? master.part_types : master.part_types.filter((p) => p.code === $('fPart').value));
  const qrText = (p, cycleNo) => `${p.code}|${cycleNo}`;

  /** Proyeksi cycle mulai RIT/Cycle/SEQ awal – sama dengan logika maju otomatis di server. */
  function cycles() {
    const p = cfg();
    if (!p) return [];
    let rit = parseInt($('kRit').value, 10);
    let cyc = parseInt($('kCycle').value, 10);
    const seq = parseInt($('kSeq').value, 10);
    const count = Math.max(1, Math.min(40, parseInt($('kCount').value, 10) || 1));
    let idx = orders.findIndex((o) => o.seq === seq);
    if (!Number.isFinite(rit) || rit < 1 || idx < 0 || !starts.some((x) => x.seq === seq)) return [];
    const out = [];
    for (let k = 0; k < count; k++) {
      const items = orders.slice(idx, idx + p.seq_per_cycle);
      if (items.length < p.seq_per_cycle) break;
      out.push({ rit, cyc, items });
      idx += p.seq_per_cycle;
      cyc++;
      if (cyc > p.cycles_per_rit) {
        cyc = 1;
        rit++;
        if (p.max_rit > 0 && rit > p.max_rit) rit = 1;
      }
    }
    return out;
  }

  const emptyMsg = () => (orders.length ? 'SEQ awal tidak ada di data aktif / data kurang dari 1 cycle (8 SEQ).' : 'Belum ada data Fix Order aktif.');

  /** Semua label: per cycle, part berurutan (GDG|1, BDT|1, GDG|2, BDT|2, ...). */
  const pairs = (list) => list.flatMap((c) => selParts().map((p) => ({ p, c })));

  // ---------- label cycle ----------
  function renderLabels(list) {
    const sheet = $('sheet');
    sheet.className = `ij-label-sheet size-${size}`;
    sheet.innerHTML = pairs(list).map(({ p, c }) => {
      const first = c.items[0];
      const last = c.items[c.items.length - 1];
      return `<div class="ij-label">
        <div class="ij-label-qr">${QR.toSVG(qrText(p, c.cyc), { ecl: 'M', margin: 2 })}</div>
        <div class="ij-label-info">
          <span class="ij-label-tag">#${p.sheet_no} · RIT-${c.rit} · CYCLE</span>
          <b class="ij-label-cycle">${c.cyc}</b>
          <span class="ij-label-name">${esc(p.name)} · <b>${esc(qrText(p, c.cyc))}</b></span>
          <span class="ij-label-no">SEQ ${first.seq}–${last.seq} · ${c.items.length} unit</span>
          <span class="ij-label-seq">${esc(first.time || '')}${first.time ? '–' : ''}${esc(last.time || '')}</span>
        </div>
      </div>`;
    }).join('');
  }

  // ---------- kanban cycle (seperti kanban kertas) ----------
  function renderKanban(list) {
    const half = Math.ceil(cfg().seq_per_cycle / 2);
    const sheet = $('sheet');
    sheet.className = 'ij-label-sheet ij-kanban-sheet';
    sheet.innerHTML = pairs(list).map(({ p, c }) => {
      const cols = p.columns;
      const seqs = c.items.map((o) => o.seq);
      return `<div class="ij-kb">
        <div class="ij-kb-title">#${p.sheet_no}. ${esc(p.name)}</div>
        <div class="ij-kb-head"><b>RIT-${c.rit}</b><span>PALLET / CYCLE</span></div>
        <div class="ij-kb-mid">
          <div class="ij-kb-big">${c.cyc}</div>
          <div class="ij-kb-qrbig">${QR.toSVG(qrText(p, c.cyc), { ecl: 'M', margin: 1 })}<small>Scan: ${esc(qrText(p, c.cyc))}</small></div>
        </div>
        <table class="ij-kb-seqs"><tr>${seqs.slice(0, half).map((s) => `<td>${s}</td>`).join('')}</tr><tr>${seqs.slice(half).map((s) => `<td>${s}</td>`).join('')}</tr></table>
        <table class="ij-kb-table">
          <thead><tr><th>SEQ</th>${cols.map((x) => `<th>${esc(x.label)}</th>`).join('')}</tr></thead>
          <tbody>${c.items.map((o) => `<tr>
            <td><b>${o.seq}</b></td>
            ${cols.map((x) => { const v = o[x.key]; return `<td class="${x.key === 'mdl' && v === 'SUV' ? 'is-inv' : ''}">${esc(v ?? (x.spec ? '?' : '-'))}</td>`; }).join('')}
          </tr>`).join('')}</tbody>
        </table>
      </div>`;
    }).join('');
  }

  function render() {
    const list = cycles();
    const pr = pairs(list);
    $('contentPreview').textContent = pr.length ? pr.slice(0, 4).map(({ p, c }) => qrText(p, c.cyc)).join(', ') + (pr.length > 4 ? ', …' : '') : '-';
    $('previewCount').textContent = pr.length ? `· ${pr.length} ${mode === 'label' ? 'label' : 'kanban'}` : '';
    if (!list.length) {
      $('sheet').className = 'ij-label-sheet';
      $('sheet').innerHTML = `<p class="ij-empty">${emptyMsg()}</p>`;
      return;
    }
    if (mode === 'label') renderLabels(list);
    else renderKanban(list);
  }

  // ---------- form events ----------
  document.querySelectorAll('.ij-seg [data-mode]').forEach((b) => b.addEventListener('click', () => {
    mode = b.dataset.mode;
    document.querySelectorAll('[data-mode]').forEach((x) => x.classList.toggle('is-active', x === b));
    document.querySelectorAll('[data-show]').forEach((el) => { el.hidden = el.dataset.show !== mode; });
    render();
  }));
  $('sizeSeg').querySelectorAll('[data-size]').forEach((b) => b.addEventListener('click', () => {
    size = b.dataset.size;
    $('sizeSeg').querySelectorAll('[data-size]').forEach((x) => x.classList.toggle('is-active', x === b));
    render();
  }));
  ['kRit', 'kCycle', 'kSeq', 'kCount'].forEach((id) => $(id).addEventListener('input', render));
  $('kSeq').addEventListener('change', render);
  $('fPart').addEventListener('change', render);
  $('kUseCurrent').addEventListener('click', () => { useCurrent(); render(); });

  function fillSelects() {
    const p = cfg();
    if (!p) return;
    $('kCycle').innerHTML = Array.from({ length: p.cycles_per_rit }, (_, i) => `<option value="${i + 1}">${i + 1}</option>`).join('');
    $('kSeq').innerHTML = starts.map((x) => `<option value="${x.seq}">${x.status === 'done' ? '✓ ' : x.status === 'current' ? '● ' : ''}${x.seq} – ${x.seq_end}</option>`).join('')
      || '<option value="">Belum ada data</option>';
  }
  function useCurrent() {
    const s = master && master.summary[master.part_types[0].code];
    if (s && s.rit && s.seq_start) {
      $('kRit').value = s.rit;
      $('kCycle').value = s.cycle;
      $('kSeq').value = s.seq_start;
    } else if (orders.length) {
      $('kRit').value = 1;
      $('kCycle').value = 1;
      $('kSeq').value = orders[0].seq;
    }
  }

  $('printForm').addEventListener('submit', (e) => {
    e.preventDefault();
    if (!cycles().length) { IJ.toast('Data belum valid', 'error'); return; }
    render();
    window.print();
  });

  (async function init() {
    try {
      const [m, o, st8] = await Promise.all([IJ.api('master'), IJ.api('orders'), IJ.api('starts')]);
      starts = st8.starts;
      master = m;
      orders = o.orders;
      const u = o.upload;
      $('dataHint').textContent = u
        ? `Data aktif: ${u.shift_date.split('-').reverse().join('-')} Shift ${u.shift} · SEQ ${u.seq_first}–${u.seq_last}`
        : 'Belum ada data Fix Order aktif. Upload dulu.';
      fillSelects();
      useCurrent();
    } catch (err) {
      IJ.toast('Gagal memuat data: ' + err.message, 'error', 6000);
    }
    render();
  })();
})();
