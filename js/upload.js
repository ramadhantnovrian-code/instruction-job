/* Instruction Job – halaman Upload Fix Order */
(function () {
  'use strict';

  const $ = (id) => document.getElementById(id);
  const esc = IJ.esc;
  const fmtDate = (d) => (d ? d.slice(0, 10).split('-').reverse().join('-') : '-');
  let orders = [];
  let viewId = null;
  // paging ala DataTables (client-side: data diambil sekali, yang dirender hanya 1 halaman)
  const pg = { page: 1, size: Number(localStorage.getItem('ij_dt_len') ?? 25) };
  $('fLength').value = String(pg.size);
  if ($('fLength').value !== String(pg.size)) { pg.size = 25; $('fLength').value = '25'; }

  // ---------- file picker / drag drop ----------
  const drop = $('drop');
  const fileInput = $('fFile');
  const syncName = () => {
    const f = fileInput.files[0];
    $('dropName').textContent = f ? f.name : 'Pilih / tarik file Fix Order';
    drop.classList.toggle('has-file', !!f);
  };
  fileInput.addEventListener('change', syncName);
  ['dragenter', 'dragover'].forEach((ev) => drop.addEventListener(ev, (e) => { e.preventDefault(); drop.classList.add('is-over'); }));
  ['dragleave', 'drop'].forEach((ev) => drop.addEventListener(ev, (e) => { e.preventDefault(); drop.classList.remove('is-over'); }));
  drop.addEventListener('drop', (e) => {
    if (e.dataTransfer.files.length) {
      fileInput.files = e.dataTransfer.files;
      syncName();
    }
  });

  $('uploadForm').addEventListener('submit', async (e) => {
    e.preventDefault();
    if (!fileInput.files[0]) { IJ.toast('Pilih file dulu', 'error'); return; }
    const shiftTxt = `${fmtDate($('fDate').value)} · Shift ${$('fShift').value}`;
    const ok = await IJ.confirm({
      title: 'Upload & aktifkan data ini?',
      html: `<p class="ij-confirm-file"><b>${esc(fileInput.files[0].name)}</b><br><span>${esc(shiftTxt)}</span></p>
        <ul class="ij-confirm-list">
          <li>Data Fix Order aktif sekarang <b>diganti</b> dengan file ini.</li>
          <li>Data tanggal yang sama bulan lalu &amp; sebelumnya otomatis dihapus.</li>
          <li>Setelah upload, lakukan <b>Adjust</b> di halaman Scan.</li>
        </ul>`,
      okText: 'Ya, upload',
      tone: 'info',
      icon: 'file',
    });
    if (!ok) return;
    const btn = $('btnUpload');
    btn.disabled = true;
    $('uploadResult').innerHTML = '';
    try {
      const res = await IJ.upload('upload', new FormData($('uploadForm')));
      const u = res.upload;
      $('uploadResult').innerHTML = `<div class="ij-result is-ok">${IJ.icon('check')}<div>
        <b>${res.duplicate ? 'File sama sudah pernah diupload – data diaktifkan kembali' : 'Upload berhasil & aktif'}</b>
        <small>${u.row_count} unit · SEQ ${u.seq_first}–${u.seq_last} · ${esc(u.time_first || '')}–${esc(u.time_last || '')}</small>
        ${res.warnings.length ? `<small class="ij-text-ng">${res.warnings.map(esc).join('<br>')}</small>` : ''}
        ${res.purge && res.purge.uploads ? `<small>Data lama s/d ${fmtDate(res.purge.cutoff)} dihapus: ${res.purge.uploads} upload · ${res.purge.orders} SEQ · ${res.purge.cycles} cycle · ${res.purge.scan_logs} log scan.</small>` : ''}
        <a href="index.php" class="ij-btn ij-btn-primary ij-btn-sm">Lanjut Adjust &amp; Scan →</a></div></div>`;
      IJ.toast('Data Fix Order aktif', 'success');
      $('uploadForm').reset();
      $('fDate').value = new Date().toISOString().slice(0, 10);
      syncName();
      viewId = null;
      await Promise.all([loadOrders(), loadUploads()]);
    } catch (err) {
      $('uploadResult').innerHTML = `<div class="ij-result is-ng">${IJ.icon('alert')}<div><b>Upload gagal</b><small>${esc(err.message)}</small></div></div>`;
      IJ.toast(err.message, 'error', 5000);
    } finally {
      btn.disabled = false;
    }
  });

  // ---------- data order ----------
  async function loadOrders() {
    const res = await IJ.api('orders', viewId ? { id: viewId } : {});
    orders = res.orders;
    const u = res.upload;
    $('dataTitle').textContent = u ? `· #${u.id} · ${fmtDate(u.shift_date)} Shift ${u.shift}${u.is_active ? ' · AKTIF' : ''}` : '';
    $('meta').innerHTML = u ? [
      ['Print date', fmtDate(u.print_date)],
      ['Supplier', u.supplier_name || '-'],
      ['Plant', u.plant_name || '-'],
      ['SEQ', `${u.seq_first}–${u.seq_last}`],
      ['Unit', u.row_count],
      ['Jam', `${u.time_first || '-'}–${u.time_last || '-'}`],
    ].map(([k, v]) => `<div><dt>${k}</dt><dd>${esc(v)}</dd></div>`).join('') : '';
    pg.page = 1;
    renderOrders();
  }

  function renderOrders() {
    const q = $('fFilter').value.trim().toUpperCase();
    const filtered = q ? orders.filter((o) => [o.seq, o.prod_suffix, o.mdl, o.color].join(' ').toUpperCase().includes(q)) : orders;
    const total = filtered.length;
    const pages = pg.size > 0 ? Math.max(1, Math.ceil(total / pg.size)) : 1;
    pg.page = Math.min(Math.max(1, pg.page), pages);
    const start = pg.size > 0 ? (pg.page - 1) * pg.size : 0;
    const rows = pg.size > 0 ? filtered.slice(start, start + pg.size) : filtered;
    renderPager(total, start, rows.length, pages, q);

    const cell = (v, spec) => (spec && (v === null || v === undefined) ? '<td class="is-missing">?</td>' : `<td>${esc(v ?? '-')}</td>`);
    $('orderBody').innerHTML = rows.length
      ? rows.map((o) => `<tr>
          <td class="ij-mono ij-muted">${o.row_no}</td>
          <td class="ij-mono">${esc(o.time || '-')}</td>
          <td><span class="ij-seq-pill">${o.seq}</span></td>
          <td class="ij-mono">${esc(o.prod_suffix || '-')}</td>
          <td>${esc(o.mdl || '-')}</td>
          <td class="ij-mono">${esc(o.color || '-')}</td>
          ${cell(o.grille)}${cell(o.dglove, true)}${cell(o.bck_door, true)}
          <td class="ij-mono ij-hide-sm">${esc(o.trim_code || '-')}</td>
          <td class="ij-mono ij-hide-sm">${esc(o.cfc || '-')}</td>
          <td class="ij-mono ij-hide-sm">${esc(o.id_line || '-')}</td>
          <td class="ij-mono ij-hide-sm">${esc(o.oe_part_no || '-')}</td>
        </tr>`).join('')
      : `<tr><td colspan="13" class="ij-empty">${orders.length ? 'Tidak ada yang cocok.' : 'Belum ada data. Upload file Fix Order.'}</td></tr>`;
  }
  function renderPager(total, start, shown, pages, q) {
    const all = orders.length;
    $('dtInfo').textContent = total
      ? `Menampilkan ${start + 1}–${start + shown} dari ${total} data${q ? ` (difilter dari ${all})` : ''}`
      : (q ? `0 data (difilter dari ${all})` : '');
    if (pages <= 1) { $('dtPager').innerHTML = ''; return; }

    // nomor halaman: 1 … (cur-1) cur (cur+1) … last
    const p = pg.page;
    const nums = [...new Set([1, p - 1, p, p + 1, pages].filter((n) => n >= 1 && n <= pages))].sort((a, b) => a - b);
    let html = `<button type="button" data-page="${p - 1}" ${p === 1 ? 'disabled' : ''} aria-label="Sebelumnya">‹</button>`;
    nums.forEach((n, i) => {
      if (i && n - nums[i - 1] > 1) html += '<span class="ij-pager-gap">…</span>';
      html += `<button type="button" data-page="${n}" class="${n === p ? 'is-active' : ''}" ${n === p ? 'aria-current="page"' : ''}>${n}</button>`;
    });
    html += `<button type="button" data-page="${p + 1}" ${p === pages ? 'disabled' : ''} aria-label="Berikutnya">›</button>`;
    $('dtPager').innerHTML = html;
  }

  $('dtPager').addEventListener('click', (e) => {
    const b = e.target.closest('[data-page]');
    if (!b || b.disabled) return;
    pg.page = Number(b.dataset.page);
    renderOrders();
    $('orderBody').closest('.ij-table-scroll').scrollTop = 0;
  });
  $('fLength').addEventListener('change', () => {
    pg.size = Number($('fLength').value);
    pg.page = 1;
    localStorage.setItem('ij_dt_len', String(pg.size));
    renderOrders();
  });
  let filterTimer = null;
  $('fFilter').addEventListener('input', () => {
    clearTimeout(filterTimer);
    filterTimer = setTimeout(() => { pg.page = 1; renderOrders(); }, 200);
  });

  // ---------- riwayat ----------
  async function loadUploads() {
    const res = await IJ.api('uploads');
    $('uploadBody').innerHTML = res.uploads.length
      ? res.uploads.map((u) => `<tr class="${u.is_active ? 'is-current' : ''}">
          <td class="ij-mono">#${u.id}</td>
          <td>${fmtDate(u.shift_date)} · S${u.shift}</td>
          <td class="ij-ellipsis" title="${esc(u.file_name)}">${esc(u.file_name)}</td>
          <td class="ij-mono">${u.seq_first}–${u.seq_last}</td>
          <td class="ij-mono">${u.row_count}</td>
          <td class="ij-hide-sm">${fmtDate(u.print_date)}</td>
          <td class="ij-mono ij-hide-sm">${esc((u.uploaded_at || '').slice(0, 16))}</td>
          <td class="ij-actions">
            <button type="button" class="ij-link-btn ij-link-pri" data-view="${u.id}">Lihat</button>
            ${u.is_active ? '<span class="ij-badge is-done">Aktif</span>' : `<button type="button" class="ij-link-btn ij-link-pri" data-activate="${u.id}">Aktifkan</button>`}
          </td>
        </tr>`).join('')
      : '<tr><td colspan="8" class="ij-empty">Belum ada upload.</td></tr>';
  }

  $('uploadBody').addEventListener('click', async (e) => {
    const v = e.target.closest('[data-view]');
    const a = e.target.closest('[data-activate]');
    try {
      if (v) {
        viewId = Number(v.dataset.view);
        await loadOrders();
        $('dataTitle').scrollIntoView({ behavior: 'smooth', block: 'center' });
      } else if (a) {
        const row = a.closest('tr');
        const ok = await IJ.confirm({
          title: `Aktifkan upload #${a.dataset.activate}?`,
          html: `<p class="ij-confirm-file"><b>${esc(row.children[2].textContent)}</b><br><span>${esc(row.children[1].textContent)} · SEQ ${esc(row.children[3].textContent)}</span></p>
            <ul class="ij-confirm-list">
              <li>Data aktif sekarang <b>diganti</b> dengan upload ini.</li>
              <li>Posisi scan mengikuti data ini – cek lagi lewat <b>Adjust</b>.</li>
            </ul>`,
          okText: 'Ya, aktifkan',
          tone: 'warn',
        });
        if (!ok) return;
        await IJ.api('activate', { id: a.dataset.activate }, 'POST');
        IJ.toast(`Upload #${a.dataset.activate} diaktifkan`, 'success');
        viewId = null;
        await Promise.all([loadOrders(), loadUploads()]);
      }
    } catch (err) {
      IJ.toast(err.message, 'error', 4500);
    }
  });

  Promise.all([loadOrders(), loadUploads()]).catch((err) => IJ.toast('Gagal memuat data: ' + err.message, 'error', 6000));
})();
