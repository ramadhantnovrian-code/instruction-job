/* Instruction Job – halaman Print QR (label SEQ & kanban cycle) */
(function () {
  'use strict';

  const $ = (id) => document.getElementById(id);
  const esc = IJ.esc;
  const MAX_LABELS = 300;
  let mode = 'label';
  let size = 'md';
  let master = null;
  let orders = [];

  const pt = () => master && master.part_types.find((p) => p.code === $('fPart').value);
  const qrText = (seq) => ($('fWithPart').checked ? `${$('fPart').value}|${seq}` : String(seq));
  const specCols = () => (pt() ? pt().columns : []);

  // ---------- label SEQ ----------
  function labelRows() {
    let a = parseInt($('fFrom').value, 10);
    let b = parseInt($('fTo').value, 10);
    if (!Number.isFinite(a) || !Number.isFinite(b)) return [];
    let ia = orders.findIndex((o) => o.seq === a);
    let ib = orders.findIndex((o) => o.seq === b);
    if (ia < 0 || ib < 0) return [];
    if (ia > ib) [ia, ib] = [ib, ia];
    return orders.slice(ia, Math.min(ib + 1, ia + MAX_LABELS));
  }

  function renderLabels() {
    const p = pt();
    const rows = labelRows();
    const specs = specCols().filter((c) => c.spec);
    $('contentPreview').textContent = rows.length ? qrText(rows[0].seq) : '-';
    $('previewCount').textContent = rows.length ? `· ${rows.length} label` : '';
    const sheet = $('sheet');
    sheet.className = `ij-label-sheet size-${size}`;
    if (!rows.length) {
      sheet.innerHTML = `<p class="ij-empty">${orders.length ? 'Isi range SEQ yang ada di data aktif.' : 'Belum ada data Fix Order aktif.'}</p>`;
      return;
    }
    sheet.innerHTML = rows.map((o) => `
      <div class="ij-label">
        <div class="ij-label-qr">${QR.toSVG(qrText(o.seq), { ecl: 'M', margin: 2 })}</div>
        <div class="ij-label-info">
          <span class="ij-label-tag">#${p.sheet_no} SEQ</span>
          <b class="ij-label-cycle">${o.seq}</b>
          <span class="ij-label-name">${esc(o.prod_suffix || '-')} · ${esc(o.mdl || '')}</span>
          <span class="ij-label-no">${esc(specs.map((c) => o[c.key] ?? '?').join(' · '))}</span>
          <span class="ij-label-seq">${esc(p.name)}</span>
        </div>
      </div>`).join('');
  }

  // ---------- kanban cycle ----------
  function kanbanCycles() {
    const p = pt();
    if (!p) return [];
    let rit = parseInt($('kRit').value, 10);
    let cyc = parseInt($('kCycle').value, 10);
    const seq = parseInt($('kSeq').value, 10);
    const count = Math.max(1, Math.min(40, parseInt($('kCount').value, 10) || 1));
    let idx = orders.findIndex((o) => o.seq === seq);
    if (!Number.isFinite(rit) || rit < 1 || idx < 0) return [];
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

  function renderKanban() {
    const p = pt();
    const cycles = kanbanCycles();
    const cols = specCols();
    $('contentPreview').textContent = cycles.length ? qrText(cycles[0].items[0].seq) : '-';
    $('previewCount').textContent = cycles.length ? `· ${cycles.length} kanban` : '';
    const sheet = $('sheet');
    sheet.className = 'ij-label-sheet ij-kanban-sheet';
    if (!cycles.length) {
      sheet.innerHTML = `<p class="ij-empty">${orders.length ? 'SEQ awal tidak ada / data kurang dari 1 cycle.' : 'Belum ada data Fix Order aktif.'}</p>`;
      return;
    }
    const half = Math.ceil(p.seq_per_cycle / 2);
    sheet.innerHTML = cycles.map((c) => {
      const seqs = c.items.map((o) => o.seq);
      return `<div class="ij-kb">
        <div class="ij-kb-title">#${p.sheet_no}. ${esc(p.name)}</div>
        <div class="ij-kb-head"><b>RIT-${c.rit}</b><span>CYCLE</span></div>
        <div class="ij-kb-big">${c.cyc}</div>
        <table class="ij-kb-seqs"><tr>${seqs.slice(0, half).map((s) => `<td>${s}</td>`).join('')}</tr><tr>${seqs.slice(half).map((s) => `<td>${s}</td>`).join('')}</tr></table>
        <table class="ij-kb-table">
          <thead><tr><th>SEQ</th>${cols.map((x) => `<th>${esc(x.label)}</th>`).join('')}<th>QR</th></tr></thead>
          <tbody>${c.items.map((o) => `<tr>
            <td><b>${o.seq}</b></td>
            ${cols.map((x) => { const v = o[x.key]; return `<td class="${x.key === 'mdl' && v === 'SUV' ? 'is-inv' : ''}">${esc(v ?? (x.spec ? '?' : '-'))}</td>`; }).join('')}
            <td class="ij-kb-qr">${QR.toSVG(qrText(o.seq), { ecl: 'M', margin: 1 })}</td>
          </tr>`).join('')}</tbody>
        </table>
      </div>`;
    }).join('');
  }

  function render() {
    if (mode === 'label') renderLabels();
    else renderKanban();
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
  ['fFrom', 'fTo', 'fWithPart', 'kRit', 'kCycle', 'kSeq', 'kCount'].forEach((id) => $(id).addEventListener('input', render));
  $('fPart').addEventListener('change', () => { fillCycleSelect(); useCurrent(); render(); });
  $('kUseCurrent').addEventListener('click', () => { useCurrent(); render(); });

  function fillCycleSelect() {
    const p = pt();
    if (!p) return;
    $('kCycle').innerHTML = Array.from({ length: p.cycles_per_rit }, (_, i) => `<option value="${i + 1}">${i + 1}</option>`).join('');
  }
  function useCurrent() {
    const s = master && master.summary[$('fPart').value];
    if (s && s.rit) {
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
    if (!(mode === 'label' ? labelRows().length : kanbanCycles().length)) { IJ.toast('Data belum valid', 'error'); return; }
    render();
    window.print();
  });

  (async function init() {
    try {
      const [m, o] = await Promise.all([IJ.api('master'), IJ.api('orders')]);
      master = m;
      orders = o.orders;
      const u = o.upload;
      $('dataHint').textContent = u
        ? `Data aktif: ${u.shift_date.split('-').reverse().join('-')} Shift ${u.shift} · SEQ ${u.seq_first}–${u.seq_last}`
        : 'Belum ada data Fix Order aktif. Upload dulu.';
      if (orders.length) {
        $('fFrom').value = orders[0].seq;
        $('fTo').value = orders[Math.min(7, orders.length - 1)].seq;
      }
      fillCycleSelect();
      useCurrent();
    } catch (err) {
      IJ.toast('Gagal memuat data: ' + err.message, 'error', 6000);
    }
    render();
  })();
})();
