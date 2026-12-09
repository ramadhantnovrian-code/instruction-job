<?php
/**
 * Web App Manifest (PWA). Dibuat dari PHP supaya nama aplikasi ikut APP_NAME di config.
 */
declare(strict_types=1);
require_once __DIR__ . '/includes/config.php';

header('Content-Type: application/manifest+json; charset=utf-8');
header('Cache-Control: no-cache');

echo json_encode([
    'id'               => './',
    'name'             => APP_NAME . ' · Supply Guard',
    'short_name'       => APP_NAME,
    'description'      => 'Proteksi urutan supply Rit / Cycle / SEQ (Grille & Back Door).',
    'lang'             => 'id',
    'start_url'        => './index.php?source=pwa',
    'scope'            => './',
    'display'          => 'standalone',
    'orientation'      => 'any',
    'background_color' => '#f3f4f6',
    'theme_color'      => '#111827',
    'icons'            => [
        ['src' => 'img/icon-192.png', 'sizes' => '192x192', 'type' => 'image/png', 'purpose' => 'any'],
        ['src' => 'img/icon-512.png', 'sizes' => '512x512', 'type' => 'image/png', 'purpose' => 'any'],
        ['src' => 'img/icon-maskable-512.png', 'sizes' => '512x512', 'type' => 'image/png', 'purpose' => 'maskable'],
    ],
    'shortcuts'        => [
        ['name' => 'Scan Supply', 'url' => './index.php', 'icons' => [['src' => 'img/icon-192.png', 'sizes' => '192x192']]],
        ['name' => 'Upload Fix Order', 'url' => './upload.php', 'icons' => [['src' => 'img/icon-192.png', 'sizes' => '192x192']]],
        ['name' => 'Print QR', 'url' => './print_qr.php', 'icons' => [['src' => 'img/icon-192.png', 'sizes' => '192x192']]],
    ],
], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT);
