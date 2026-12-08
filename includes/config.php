<?php
/**
 * Instruction Job - konfigurasi aplikasi
 */
declare(strict_types=1);

date_default_timezone_set('Asia/Jakarta');

define('APP_NAME', 'Instruction Job');
define('APP_SUBTITLE', 'Instruction Job · Supply Sequence');
define('APP_ROOT', dirname(__DIR__));
define('STORAGE_DIR', APP_ROOT . '/storage');
define('UPLOAD_DIR', STORAGE_DIR . '/uploads');
define('MAX_UPLOAD_BYTES', 10 * 1024 * 1024);

// Database (jalankan Database/migration_2026-12-08_instruction_job_rit_cycle.sql)
define('DB_HOST', '127.0.0.1');
define('DB_PORT', 3306);
define('DB_NAME', 'instruction_job');
define('DB_USER', 'root');
define('DB_PASS', '');

require_once __DIR__ . '/db.php';
require_once __DIR__ . '/xls_reader.php';
require_once __DIR__ . '/order_import.php';
require_once __DIR__ . '/repo.php';
