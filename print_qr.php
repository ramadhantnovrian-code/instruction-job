<?php
declare(strict_types=1);
require_once __DIR__ . '/includes/config.php';
require_once __DIR__ . '/includes/layout.php';

$parts = [];
$dbError = null;
try {
    $parts = array_values(ij_part_types());
} catch (Throwable $e) {
    $dbError = $e->getMessage();
}

ij_layout_start('print', 'Print QR Label & Kanban');
?>

<section class="ij-print-layout">
  <!-- ============ FORM ============ -->
  <form class="ij-card ij-print-form" id="printForm" autocomplete="off">
    <div class="ij-card-head">
      <h2><?= ij_icon('qr') ?> Generator</h2>
    </div>

    <?php if ($dbError): ?>
      <div class="ij-result is-ng"><?= ij_icon('alert') ?><div><b>Database belum siap</b><small><?= htmlspecialchars($dbError) ?></small></div></div>
    <?php endif; ?>

    <div class="ij-seg" role="tablist">
      <button type="button" class="is-active" data-mode="label">Label Cycle</button>
      <button type="button" data-mode="kanban">Kanban Cycle</button>
    </div>

    <div class="ij-field">
      <label for="fPart">Part</label>
      <select id="fPart" class="ij-input">
        <option value="ALL">Semua part (urut: <?= htmlspecialchars(implode(' → ', array_column($parts, 'code'))) ?>)</option>
        <?php foreach ($parts as $p): ?>
          <option value="<?= htmlspecialchars($p['code']) ?>">#<?= (int)$p['sheet_no'] ?> <?= htmlspecialchars($p['name']) ?></option>
        <?php endforeach; ?>
      </select>
    </div>

    <div class="ij-field-row">
      <div class="ij-field">
        <label for="kRit">Mulai RIT</label>
        <input id="kRit" type="number" min="1" max="999" value="1" class="ij-input">
      </div>
      <div class="ij-field">
        <label for="kCycle">Cycle</label>
        <select id="kCycle" class="ij-input"></select>
      </div>
    </div>
    <div class="ij-field-row">
      <div class="ij-field">
        <label for="kSeq">SEQ awal cycle</label>
        <select id="kSeq" class="ij-input"></select>
      </div>
      <div class="ij-field">
        <label for="kCount">Jumlah cycle</label>
        <input id="kCount" type="number" min="1" max="40" value="2" class="ij-input">
      </div>
    </div>
    <button type="button" class="ij-link-btn ij-link-pri" id="kUseCurrent">↺ Pakai posisi scan saat ini</button>

    <div class="ij-field" data-show="label">
      <label>Ukuran label</label>
      <div class="ij-seg ij-seg-sm" id="sizeSeg">
        <button type="button" data-size="sm">Kecil</button>
        <button type="button" class="is-active" data-size="md">Sedang</button>
        <button type="button" data-size="lg">Besar</button>
      </div>
    </div>

    <div class="ij-qr-content">
      <small>Isi QR (kode part | nomor cycle)</small>
      <code id="contentPreview">-</code>
    </div>

    <button type="submit" class="ij-btn ij-btn-primary ij-w-full ij-btn-lg"><?= ij_icon('printer') ?><span>Print</span></button>
    <p class="ij-hint ij-text-center" id="dataHint">Data diambil dari upload Fix Order yang aktif.</p>
  </form>

  <!-- ============ PREVIEW ============ -->
  <section class="ij-card ij-preview-card">
    <div class="ij-card-head">
      <h2><?= ij_icon('printer') ?> Preview <span class="ij-muted" id="previewCount"></span></h2>
      <span class="ij-chip ij-chip-soft">Diprint sesuai ukuran asli</span>
    </div>
    <div class="ij-label-sheet size-md" id="sheet"></div>
  </section>
</section>

<?php ij_layout_end(['js/qrcode.js', 'js/print.js']); ?>
