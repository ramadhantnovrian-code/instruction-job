<?php
/**
 * Layout bersama: sidebar (desktop) + bottom nav (mobile).
 */
declare(strict_types=1);

/**
 * URL asset + versi otomatis (?v=waktu file diubah) supaya browser/HP
 * tidak memakai JS/CSS lama dari cache setelah aplikasi di-update.
 */
function ij_asset(string $path): string
{
    $file = APP_ROOT . '/' . ltrim($path, '/');
    $v = is_file($file) ? filemtime($file) : 0;
    return htmlspecialchars($path . '?v=' . $v, ENT_QUOTES);
}

function ij_icon(string $name, string $cls = 'ij-ic'): string
{
    $p = [
        'scan'    => '<path d="M3 7V5a2 2 0 0 1 2-2h2M17 3h2a2 2 0 0 1 2 2v2M21 17v2a2 2 0 0 1-2 2h-2M7 21H5a2 2 0 0 1-2-2v-2"/><path d="M7 12h10"/>',
        'qr'      => '<rect x="3" y="3" width="7" height="7" rx="1"/><rect x="14" y="3" width="7" height="7" rx="1"/><rect x="3" y="14" width="7" height="7" rx="1"/><path d="M14 14h3v3M21 14v.01M14 21h3M21 18v3h-1"/>',
        'truck'   => '<path d="M10 17h4V5H2v12h3"/><path d="M14 8h4l4 4v5h-3"/><circle cx="7.5" cy="17.5" r="2.5"/><circle cx="16.5" cy="17.5" r="2.5"/>',
        'box'     => '<path d="M21 8 12 3 3 8v8l9 5 9-5z"/><path d="m3 8 9 5 9-5M12 13v8"/>',
        'camera'  => '<path d="M14.5 4h-5L7 7H4a2 2 0 0 0-2 2v9a2 2 0 0 0 2 2h16a2 2 0 0 0 2-2V9a2 2 0 0 0-2-2h-3z"/><circle cx="12" cy="13" r="3"/>',
        'reset'   => '<path d="M3 12a9 9 0 1 0 3-6.7L3 8"/><path d="M3 3v5h5"/>',
        'printer' => '<path d="M6 9V2h12v7"/><path d="M6 18H4a2 2 0 0 1-2-2v-5a2 2 0 0 1 2-2h16a2 2 0 0 1 2 2v5a2 2 0 0 1-2 2h-2"/><rect x="6" y="14" width="12" height="8" rx="1"/>',
        'check'   => '<path d="M20 6 9 17l-5-5"/>',
        'x'       => '<path d="M18 6 6 18M6 6l12 12"/>',
        'alert'   => '<path d="M10.3 3.9 1.8 18a2 2 0 0 0 1.7 3h17a2 2 0 0 0 1.7-3L13.7 3.9a2 2 0 0 0-3.4 0z"/><path d="M12 9v4M12 17h.01"/>',
        'clock'   => '<circle cx="12" cy="12" r="10"/><path d="M12 6v6l4 2"/>',
        'list'    => '<path d="M8 6h13M8 12h13M8 18h13M3 6h.01M3 12h.01M3 18h.01"/>',
        'volume'  => '<path d="M11 5 6 9H2v6h4l5 4z"/><path d="M15.5 8.5a5 5 0 0 1 0 7M19 5a10 10 0 0 1 0 14"/>',
        'mute'    => '<path d="M11 5 6 9H2v6h4l5 4z"/><path d="m23 9-6 6M17 9l6 6"/>',
        'expand'  => '<path d="M8 3H5a2 2 0 0 0-2 2v3M21 8V5a2 2 0 0 0-2-2h-3M3 16v3a2 2 0 0 0 2 2h3M16 21h3a2 2 0 0 0 2-2v-3"/>',
        'bolt'    => '<path d="M13 2 3 14h9l-1 8 10-12h-9z"/>',
        'upload'  => '<path d="M21 15v4a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2v-4"/><path d="m17 8-5-5-5 5"/><path d="M12 3v12"/>',
        'sliders' => '<path d="M4 21v-7M4 10V3M12 21v-9M12 8V3M20 21v-5M20 12V3M1 14h6M9 8h6M17 16h6"/>',
        'file'    => '<path d="M14 2H6a2 2 0 0 0-2 2v16a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V8z"/><path d="M14 2v6h6"/>',
        'history' => '<path d="M3 12a9 9 0 1 0 3-6.7L3 8"/><path d="M3 3v5h5"/><path d="M12 7v5l3 2"/>',
        'download' => '<path d="M21 15v4a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2v-4"/><path d="m7 10 5 5 5-5"/><path d="M12 15V3"/>',
        'sidebar' => '<rect x="3" y="3" width="18" height="18" rx="2"/><path d="M9 3v18"/><path d="m16 15-3-3 3-3"/>',
    ][$name] ?? '';
    return '<svg class="' . $cls . '" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">' . $p . '</svg>';
}

function ij_layout_start(string $active, string $title): void
{
    $menus = [
        'scan'   => ['href' => 'index.php',    'label' => 'Scan Supply',     'icon' => 'scan',   'desc' => 'Rit · Cycle · SEQ'],
        'upload' => ['href' => 'upload.php',   'label' => 'Upload Fix Order', 'icon' => 'upload', 'desc' => 'Data awal shift'],
        'print'  => ['href' => 'print_qr.php', 'label' => 'Print QR',        'icon' => 'qr',     'desc' => 'Label SEQ & kanban'],
    ];
    ?>
<!DOCTYPE html>
<html lang="id">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover">
  <meta name="theme-color" content="#111827">
  <?php // Android (HP / scanner): TANPA manifest -> Chrome tidak menawarkan "Install app" bawaannya.
        // Instalasi di Android hanya lewat tombol Install (APK). PC: PWA biasa. ?>
  <?php if (!preg_match('/Android/i', $_SERVER['HTTP_USER_AGENT'] ?? '')): ?>
  <link rel="manifest" href="manifest.webmanifest">
  <?php endif; ?>
  <link rel="icon" href="img/icon/pwa.svg" type="image/svg+xml">
  <link rel="apple-touch-icon" href="img/icon/pwa-180.png">
  <meta name="apple-mobile-web-app-capable" content="yes">
  <meta name="mobile-web-app-capable" content="yes">
  <meta name="apple-mobile-web-app-title" content="<?= APP_NAME ?>">
  <script src="<?= ij_asset('js/pwa.js') ?>"></script>
  <title><?= htmlspecialchars($title) ?> · <?= APP_NAME ?></title>
  <link rel="stylesheet" href="<?= ij_asset('css/tailwind.css') ?>">
  <link rel="stylesheet" href="<?= ij_asset('css/animate.min.css') ?>">
  <link rel="stylesheet" href="<?= ij_asset('css/instruction-job.css') ?>">
  <script>
    // terapkan status sidebar sebelum render, supaya tidak "kedip" saat pindah halaman
    if (localStorage.getItem('ij_sidebar') === 'hidden') document.documentElement.classList.add('ij-side-hidden');
  </script>
</head>
<body class="ij-body">
  <aside class="ij-sidebar" id="sidebar">
    <a href="index.php" class="ij-brand">
      <span class="ij-brand-logo"><?= ij_icon('bolt') ?></span>
      <span>
        <b><?= APP_NAME ?></b>
        <small>Supply Guard</small>
      </span>
    </a>
    <nav class="ij-side-nav">
      <p class="ij-side-label">Menu</p>
      <?php foreach ($menus as $key => $m): ?>
        <a href="<?= $m['href'] ?>" class="ij-side-link <?= $key === $active ? 'is-active' : '' ?>">
          <?= ij_icon($m['icon']) ?>
          <span><b><?= $m['label'] ?></b><small><?= $m['desc'] ?></small></span>
        </a>
      <?php endforeach; ?>
    </nav>
  </aside>

  <main class="ij-main">
    <header class="ij-topbar">
      <button type="button" class="ij-side-toggle" id="btnSidebar" title="Sembunyikan / tampilkan sidebar" aria-controls="sidebar" aria-expanded="true">
        <?= ij_icon('sidebar') ?>
      </button>
      <a href="index.php" class="ij-brand ij-brand-mobile">
        <span class="ij-brand-logo"><?= ij_icon('bolt') ?></span>
        <b><?= APP_NAME ?></b>
      </a>
      <div class="ij-topbar-title">
        <p><?= APP_SUBTITLE ?></p>
        <h1><?= htmlspecialchars($title) ?></h1>
      </div>
      <div class="ij-topbar-right">
        <button type="button" class="ij-btn ij-btn-ghost ij-btn-install" id="btnInstall" hidden><?= ij_icon('download') ?><span>Install</span></button>
        <span class="ij-chip ij-chip-soft"><?= ij_icon('clock') ?><span data-clock>--:--</span></span>
      </div>
    </header>
<?php
}

function ij_layout_end(array $scripts = []): void
{
    $menus = [
        'index.php'    => ['label' => 'Scan',     'icon' => 'scan'],
        'upload.php'   => ['label' => 'Upload',   'icon' => 'upload'],
        'print_qr.php' => ['label' => 'Print QR', 'icon' => 'qr'],
    ];
    $current = basename($_SERVER['SCRIPT_NAME']);
    ?>
  </main>

  <nav class="ij-bottom-nav">
    <?php foreach ($menus as $href => $m): ?>
      <a href="<?= $href ?>" class="<?= $href === $current ? 'is-active' : '' ?>">
        <?= ij_icon($m['icon']) ?><span><?= $m['label'] ?></span>
      </a>
    <?php endforeach; ?>
  </nav>

  <div class="ij-toast-wrap" id="toastWrap"></div>

  <script src="<?= ij_asset('js/app.js') ?>"></script>
  <?php foreach ($scripts as $s): ?>
  <script src="<?= ij_asset($s) ?>"></script>
  <?php endforeach; ?>
</body>
</html>
<?php
}
