<?php
declare(strict_types=1);
require_once __DIR__ . '/includes/config.php';
require_once __DIR__ . '/includes/layout.php';

ij_layout_start('upload', 'Upload Fix Order');
?>

<section class="ij-upload-layout">
  <!-- ============ FORM ============ -->
  <form class="ij-card ij-print-form" id="uploadForm" autocomplete="off">
    <div class="ij-card-head">
      <h2><?= ij_icon('upload') ?> Upload awal shift</h2>
    </div>

    <label class="ij-drop" id="drop">
      <input type="file" id="fFile" name="file" accept=".xls,.xlsx,application/vnd.ms-excel,application/vnd.openxmlformats-officedocument.spreadsheetml.sheet" required>
      <?= ij_icon('file') ?>
      <b id="dropName">Pilih / tarik file Fix Order</b>
      <small>FixOrderMonitoring….xls · format persis hasil export</small>
    </label>

    <div class="ij-field-row">
      <div class="ij-field">
        <label for="fDate">Tanggal shift</label>
        <input id="fDate" name="shift_date" type="date" class="ij-input" value="<?= date('Y-m-d') ?>" required>
      </div>
      <div class="ij-field">
        <label for="fShift">Shift</label>
        <select id="fShift" name="shift" class="ij-input">
          <option value="1">Shift 1</option>
          <option value="2">Shift 2</option>
          <option value="3">Shift 3</option>
        </select>
      </div>
    </div>

    <button type="submit" class="ij-btn ij-btn-primary ij-w-full ij-btn-lg" id="btnUpload"><?= ij_icon('upload') ?><span>Upload &amp; aktifkan</span></button>
    <div id="uploadResult"></div>

    <ol class="ij-steps">
      <li>Upload file Fix Order di awal shift.</li>
      <li>Buka <a href="index.php">Scan Supply</a> → klik <b>Adjust</b>, set RIT, Cycle &amp; SEQ awal cycle (tiap 8 SEQ).</li>
      <li>Tiap cycle scan berurutan: <code>GDG|1</code> (Grille) lalu <code>BDT|1</code> (Back Door). 1 cycle = 8 SEQ (8 unit), 1 RIT = 2 cycle, maju otomatis.</li>
      <li>Data disimpan 1 bulan: tiap upload, data tanggal yang sama bulan lalu &amp; sebelumnya otomatis dihapus.</li>
    </ol>
  </form>

  <!-- ============ DATA AKTIF ============ -->
  <section class="ij-card ij-upload-data">
    <div class="ij-card-head">
      <h2><?= ij_icon('list') ?> Data Fix Order <span class="ij-muted" id="dataTitle"></span></h2>
      <input type="search" id="fFilter" class="ij-input ij-input-sm" placeholder="Cari SEQ / SFX / model">
    </div>
    <dl class="ij-meta" id="meta"></dl>
    <div class="ij-dt-top">
      <label class="ij-dt-len">Tampilkan
        <select id="fLength" class="ij-input ij-input-sm">
          <option value="10">10</option>
          <option value="25" selected>25</option>
          <option value="50">50</option>
          <option value="100">100</option>
          <option value="0">Semua</option>
        </select>
        data
      </label>
    </div>
    <div class="ij-table-wrap ij-table-scroll">
      <table class="ij-table">
        <thead>
          <tr>
            <th>No</th><th>Jam</th><th>SEQ</th><th>SFX</th><th>MDL</th><th>Color</th>
            <th>Grille</th><th>DGlove</th><th>Bck Door</th>
            <th class="ij-hide-sm">Trim</th><th class="ij-hide-sm">CFC</th><th class="ij-hide-sm">ID Line</th><th class="ij-hide-sm">OE Part No</th>
          </tr>
        </thead>
        <tbody id="orderBody"><tr><td colspan="13" class="ij-empty">Memuat…</td></tr></tbody>
      </table>
    </div>
    <div class="ij-dt-foot">
      <span class="ij-dt-info" id="dtInfo"></span>
      <nav class="ij-pager" id="dtPager" aria-label="Halaman"></nav>
    </div>
  </section>
</section>

<section class="ij-card">
  <div class="ij-card-head">
    <h2><?= ij_icon('history') ?> Riwayat upload</h2>
  </div>
  <div class="ij-table-wrap">
    <table class="ij-table">
      <thead>
        <tr><th>ID</th><th>Shift</th><th>File</th><th>SEQ</th><th>Unit</th><th class="ij-hide-sm">Print date</th><th class="ij-hide-sm">Diupload</th><th></th></tr>
      </thead>
      <tbody id="uploadBody"></tbody>
    </table>
  </div>
</section>

<?php ij_layout_end(['js/upload.js']); ?>
