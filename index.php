<?php
declare(strict_types=1);
require_once __DIR__ . '/includes/config.php';
require_once __DIR__ . '/includes/layout.php';

ij_layout_start('scan', 'Scan Supply · Rit / Cycle / SEQ');
?>

<!-- ================= SETUP: PART + DATA + ADJUST ================= -->
<section class="ij-card ij-setup">
  <div class="ij-setup-block">
    <div class="ij-step"><span>1</span> Urutan scan tiap cycle <em>(wajib berurutan)</em></div>
    <div class="ij-ptype-grid ij-flow" id="partList">
      <div class="ij-skeleton"></div><div class="ij-skeleton"></div>
    </div>
  </div>
  <div class="ij-setup-block ij-setup-side">
    <div class="ij-step"><span>2</span> Data Fix Order &amp; posisi awal shift</div>
    <div class="ij-upload-chip" id="uploadInfo">
      <?= ij_icon('file') ?><span>Memuat data…</span>
    </div>
    <div class="ij-setup-actions">
      <button type="button" class="ij-btn ij-btn-primary" id="btnAdjust"><?= ij_icon('sliders') ?><span>Adjust Rit / Cycle / SEQ</span></button>
      <a href="upload.php" class="ij-btn ij-btn-ghost"><?= ij_icon('upload') ?><span>Upload</span></a>
    </div>
    <div class="ij-undo" id="undoBar" hidden>
      <?= ij_icon('history') ?>
      <span id="undoText">-</span>
      <button type="button" class="ij-btn ij-btn-ghost" id="btnUndo">Batalkan Adjust</button>
    </div>
  </div>
</section>

<!-- ================= WORK AREA ================= -->
<section class="ij-work">
  <div class="ij-work-main">

    <!-- Instruction hero -->
    <article class="ij-hero" id="hero" data-state="idle">
      <div class="ij-hero-top">
        <span class="ij-chip ij-chip-glass"><?= ij_icon('box') ?><span id="heroPart">-</span></span>
        <span class="ij-chip ij-chip-rit" id="heroRit">RIT -</span>
        <span class="ij-chip ij-chip-rit" id="heroCyc">CYCLE -</span>
        <button type="button" class="ij-icon-btn ij-ml-auto" id="btnSound" title="Suara on/off"><?= ij_icon('volume') ?></button>
        <button type="button" class="ij-icon-btn" id="btnFullscreen" title="Layar penuh"><?= ij_icon('expand') ?></button>
      </div>

      <div class="ij-hero-body">
        <div class="ij-hero-cycle">
          <div class="ij-cycle-label">Scan label cycle</div>
          <div class="ij-cycle-num" id="heroCycle">-</div>
          <div class="ij-hero-code" id="heroCode">-</div>
          <p class="ij-hero-of"><b id="heroRitTxt">RIT -</b> · <span id="heroRange">SEQ -</span> · <b id="heroUnits">0</b> unit</p>
        </div>
        <div class="ij-ring" id="ring" style="--p:0">
          <div><b id="ringPct">-/2</b><small>cycle di rit</small></div>
        </div>
      </div>

      <dl class="ij-hero-dl" id="heroDl"></dl>

      <div class="ij-hero-pending" id="heroPending" hidden>
        <?= ij_icon('alert') ?>
        <div><b id="pendingTitle">Belum ada cycle aktif</b><span id="pendingMsg">-</span></div>
        <button type="button" class="ij-btn ij-btn-light-pri" data-open-adjust>Adjust</button>
      </div>

      <!-- Scan box -->
      <form class="ij-scanbox" id="scanForm" autocomplete="off">
        <label for="scanInput" class="ij-scan-label">
          <span class="ij-pulse"></span> Siap scan label cycle
          <em class="ij-src" id="inputMode" hidden></em>
        </label>
        <div class="ij-scan-row">
          <div class="ij-scan-input">
            <?= ij_icon('scan') ?>
            <input id="scanInput" type="text" inputmode="text" autofocus autocomplete="off" autocapitalize="off" spellcheck="false" enterkeyhint="go" placeholder="Scan label (GDG|1 → BDT|1)" maxlength="64">
            <kbd>Enter</kbd>
          </div>
          <button type="submit" class="ij-btn ij-btn-primary" id="btnScan"><?= ij_icon('check') ?><span>Proses</span></button>
          <button type="button" class="ij-btn ij-btn-dark" id="btnCamera" title="Scan pakai kamera"><?= ij_icon('camera') ?><span>Kamera</span></button>
        </div>
        <p class="ij-hint">Scan <code>GDG</code> dulu, lalu <code>BDT</code>. Urutan / cycle salah = ditolak.</p>
      </form>
    </article>

    <!-- Kanban cycle -->
    <section class="ij-card">
      <div class="ij-card-head">
        <h2><?= ij_icon('list') ?> Kanban Cycle <span class="ij-muted" id="kanbanTitle"></span></h2>
        <span class="ij-chip ij-chip-soft" id="nextInfo">Berikutnya: -</span>
      </div>
      <div class="ij-table-wrap">
        <table class="ij-table ij-kanban">
          <thead id="kanbanHead"></thead>
          <tbody id="kanbanBody"></tbody>
        </table>
      </div>
    </section>
  </div>

  <!-- Side column -->
  <aside class="ij-work-side">
    <div class="ij-stats">
      <div class="ij-stat ij-stat-ok"><small>Cycle OK hari ini</small><b id="statOk">0</b></div>
      <div class="ij-stat ij-stat-left"><small>Unit tersupply</small><b id="statUnits">0</b></div>
      <div class="ij-stat ij-stat-ng"><small>Ditolak hari ini</small><b id="statNg">0</b></div>
    </div>

    <section class="ij-card ij-log-card">
      <div class="ij-card-head">
        <h2><?= ij_icon('clock') ?> Aktivitas Scan</h2>
      </div>
      <ul class="ij-log" id="logList">
        <li class="ij-empty">Belum ada aktivitas scan.</li>
      </ul>
    </section>
  </aside>
</section>

<!-- ================= RIWAYAT CYCLE ================= -->
<section class="ij-card">
  <div class="ij-card-head">
    <h2><?= ij_icon('history') ?> Riwayat Cycle <span class="ij-muted" id="historyTitle"></span></h2>
  </div>
  <div class="ij-table-wrap">
    <table class="ij-table">
      <thead id="historyHead"></thead>
      <tbody id="historyBody"></tbody>
    </table>
  </div>
</section>

<!-- ================= MODAL: ADJUST ================= -->
<div class="ij-overlay" id="adjustModal" hidden>
  <form class="ij-modal ij-modal-adjust" id="adjustForm" autocomplete="off">
    <div class="ij-card-head">
      <h2><?= ij_icon('sliders') ?> Adjust posisi supply</h2>
      <button type="button" class="ij-icon-btn ij-icon-btn-dark" data-close><?= ij_icon('x') ?></button>
    </div>

    <div id="adjFields">
    <div class="ij-adj-grid">
      <div class="ij-field">
        <label for="adjRit">RIT</label>
        <div class="ij-stepper">
          <button type="button" data-step="-1" aria-label="Kurangi rit">−</button>
          <input id="adjRit" type="number" min="1" max="999" class="ij-input ij-input-xl" required>
          <button type="button" data-step="1" aria-label="Tambah rit">+</button>
        </div>
      </div>
      <div class="ij-field">
        <label>Cycle</label>
        <div class="ij-seg ij-seg-xl" id="adjCycle"></div>
      </div>
    </div>

    <div class="ij-field">
      <label for="adjSeq">SEQ awal cycle <em class="ij-muted" id="adjSeqRange"></em></label>
      <select id="adjSeq" class="ij-input ij-input-xl" required></select>
      <small class="ij-muted">Hanya SEQ awal cycle (tiap 8 SEQ dari SEQ pertama data) yang bisa dipilih.</small>
    </div>

    <div class="ij-adj-preview" id="adjPreview"></div>

    <div class="ij-field">
      <label for="adjReason">Keterangan <em class="ij-muted" id="adjReasonNote">(opsional)</em></label>
      <input id="adjReason" type="text" maxlength="200" class="ij-input" placeholder="mis. awal shift 1 / koreksi urutan">
    </div>

    <p class="ij-hint">Berlaku untuk <b>semua part</b> (Grille &amp; Back Door selalu sinkron). Cycle yang sedang berjalan ditutup (status <b>ADJUSTED</b>) lalu dibuat cycle baru dari SEQ awal. Setelah itu progres maju otomatis: cycle 1 → 2 → rit berikutnya.</p>
    </div>

    <!-- langkah 2: konfirmasi -->
    <div class="ij-adj-confirm" id="adjConfirm" hidden></div>

    <div class="ij-modal-actions">
      <button type="button" class="ij-btn ij-btn-ghost" id="adjCancel">Batal</button>
      <button type="submit" class="ij-btn ij-btn-primary" id="adjSave">Lanjut</button>
    </div>
  </form>
</div>

<!-- ================= MODAL: NG ================= -->
<div class="ij-overlay" id="ngModal" hidden>
  <div class="ij-modal ij-modal-ng animate__animated">
    <div class="ij-modal-icon"><?= ij_icon('alert') ?></div>
    <p class="ij-eyebrow" id="ngType">SALAH CYCLE</p>
    <h3 id="ngTitle">Supply ditolak</h3>
    <div class="ij-ng-compare">
      <div><small>Discan</small><b id="ngScanned">-</b></div>
      <span>≠</span>
      <div class="is-expect"><small>Harusnya</small><b id="ngExpected">-</b></div>
    </div>
    <p class="ij-ng-msg" id="ngMsg"></p>
    <button type="button" class="ij-btn ij-btn-light ij-w-full" id="ngClose">Mengerti, ambil pallet yang benar <kbd>Enter</kbd></button>
  </div>
</div>

<!-- ================= MODAL: CAMERA ================= -->
<div class="ij-overlay" id="camModal" hidden>
  <div class="ij-modal ij-modal-cam">
    <div class="ij-card-head">
      <h2><?= ij_icon('camera') ?> Scan via Kamera</h2>
      <button type="button" class="ij-icon-btn ij-icon-btn-dark" id="camClose"><?= ij_icon('x') ?></button>
    </div>
    <div class="ij-cam-view">
      <video id="camVideo" playsinline muted></video>
      <div class="ij-cam-frame"><i></i><i></i><i></i><i></i><span class="ij-cam-laser"></span></div>
    </div>
    <p class="ij-hint" id="camHint">Arahkan QR label ke dalam kotak.</p>
    <p class="ij-cam-next" id="camNext"></p>
  </div>
</div>

<?php ij_layout_end(['js/vendor/jsQR.js', 'js/scan.js']); ?>
