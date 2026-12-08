-- =====================================================================
-- Migration : Instruction Job – Rit / Cycle / Seq protect
-- Tanggal   : 2026-12-08
-- DB        : MariaDB 10.4+ / MySQL 5.7+ (InnoDB, utf8mb4)
--
-- Konsep:
--   * Tiap awal shift upload file "FixOrderMonitoring*.xls" (Junbiki Order
--     Instruction - Fix Order) -> ij_upload (header) + ij_order (baris per SEQ).
--   * 2 jenis part yang disupply & diprotect (ij_part_type):
--       GDG = #1. Grille & Door Glove
--       BDT = #2. Back Door Trim
--     Masing-masing punya pointer progres sendiri (ij_line_state).
--   * 1 RIT = 2 CYCLE, 1 CYCLE = 8 SEQ (bisa diubah per part di ij_part_type).
--   * Awal shift "adjust": set RIT, CYCLE dan SEQ awal. Cycle berisi 8 SEQ
--     berurutan mulai SEQ awal (urut sesuai baris file upload).
--   * Cycle selesai (8 SEQ OK) -> otomatis buka cycle berikutnya:
--       cycle+1, jika > cycles_per_rit -> rit+1 & cycle 1,
--       SEQ awal = SEQ setelah SEQ terakhir cycle sebelumnya.
--     Adjust bisa dilakukan kapan saja (mis. kembali ke RIT 1) dan setelah
--     itu tetap maju otomatis tanpa perlu edit lagi.
--   * Setiap scan dicatat di ij_scan_log (OK / NG + jenis NG).
-- =====================================================================

CREATE DATABASE IF NOT EXISTS `instruction_job`
  DEFAULT CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
USE `instruction_job`;

SET NAMES utf8mb4;
SET FOREIGN_KEY_CHECKS = 0;

-- ---------------------------------------------------------------------
-- 1. Master jenis part yang disupply
-- ---------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS `ij_part_type` (
  `code`           VARCHAR(10)  NOT NULL,
  `sheet_no`       TINYINT UNSIGNED NOT NULL COMMENT 'Nomor kanban (#1, #2)',
  `name`           VARCHAR(60)  NOT NULL,
  `short_name`     VARCHAR(20)  NOT NULL,
  `seq_per_cycle`  TINYINT UNSIGNED NOT NULL DEFAULT 8,
  `cycles_per_rit` TINYINT UNSIGNED NOT NULL DEFAULT 2,
  `max_rit`        SMALLINT UNSIGNED NOT NULL DEFAULT 0 COMMENT '0 = tanpa batas; >0 = setelah rit terakhir kembali ke rit 1',
  `is_active`      TINYINT(1)   NOT NULL DEFAULT 1,
  `sort_order`     TINYINT UNSIGNED NOT NULL DEFAULT 0,
  `created_at`     DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at`     DATETIME     NULL ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`code`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ---------------------------------------------------------------------
-- 2. Header file upload (1 file = 1 baris)
-- ---------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS `ij_upload` (
  `id`             INT UNSIGNED NOT NULL AUTO_INCREMENT,
  `shift_date`     DATE         NOT NULL,
  `shift`          TINYINT UNSIGNED NOT NULL DEFAULT 1,
  `file_name`      VARCHAR(255) NOT NULL,
  `stored_name`    VARCHAR(255) NULL COMMENT 'Salinan file asli di storage/uploads',
  `file_hash`      CHAR(40)     NOT NULL COMMENT 'sha1 isi file',
  `title`          VARCHAR(120) NULL COMMENT 'Junbiki Order Instruction - Fix Order',
  `print_date`     DATE         NULL,
  `supplier_name`  VARCHAR(100) NULL,
  `plant_name`     VARCHAR(100) NULL,
  `part_group`     VARCHAR(50)  NULL,
  `vehicle_qty`    INT UNSIGNED NULL,
  `row_count`      INT UNSIGNED NOT NULL DEFAULT 0,
  `seq_first`      SMALLINT UNSIGNED NULL,
  `seq_last`       SMALLINT UNSIGNED NULL,
  `time_first`     TIME         NULL,
  `time_last`      TIME         NULL,
  `is_active`      TINYINT(1)   NOT NULL DEFAULT 0 COMMENT 'Hanya 1 upload aktif (data yang dipakai cycle baru)',
  `uploaded_ip`    VARCHAR(45)  NULL,
  `uploaded_at`    DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `idx_upload_active` (`is_active`),
  KEY `idx_upload_shift` (`shift_date`, `shift`),
  KEY `idx_upload_hash` (`file_hash`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ---------------------------------------------------------------------
-- 3. Detail order per SEQ (isi tabel di file upload, kolom persis file)
-- ---------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS `ij_order` (
  `id`              INT UNSIGNED NOT NULL AUTO_INCREMENT,
  `upload_id`       INT UNSIGNED NOT NULL,
  `row_no`          INT UNSIGNED NOT NULL COMMENT 'Urutan baris di file (1..n) = urutan supply',
  `order_time`      TIME         NULL     COMMENT 'Kolom jam (tanpa header)',
  `sfx`             VARCHAR(10)  NULL,
  `mdl`             VARCHAR(10)  NULL,
  `color`           VARCHAR(10)  NULL,
  `seq`             SMALLINT UNSIGNED NOT NULL,
  `grille_sgt`      VARCHAR(20)  NULL,
  `oe_part_no_sgt`  VARCHAR(30)  NULL,
  `pio_part_no_sgt` VARCHAR(30)  NULL,
  `trim_code`       VARCHAR(10)  NULL,
  `prod_suffix`     VARCHAR(20)  NULL,
  `cfc`             VARCHAR(10)  NULL,
  `id_line`         VARCHAR(10)  NULL,
  `info_sgt`        VARCHAR(50)  NULL,
  `seq_tam`         SMALLINT UNSIGNED NULL,
  `grille_tam`      VARCHAR(20)  NULL,
  `oe_part_no_tam`  VARCHAR(30)  NULL,
  `pio_part_no_tam` VARCHAR(30)  NULL,
  `info_tam`        VARCHAR(50)  NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_order_row` (`upload_id`, `row_no`),
  KEY `idx_order_seq` (`upload_id`, `seq`),
  CONSTRAINT `fk_order_upload` FOREIGN KEY (`upload_id`) REFERENCES `ij_upload` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ---------------------------------------------------------------------
-- 4. Aturan spesifikasi part yang TIDAK ada di file
--    (Back Door Trim per model, Door Glove per prod suffix)
--    Prioritas cocok: PROD_SUFFIX > TRIM_CODE > SFX > MDL
-- ---------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS `ij_spec_rule` (
  `id`           INT UNSIGNED NOT NULL AUTO_INCREMENT,
  `part_type`    VARCHAR(10)  NOT NULL,
  `spec_key`     VARCHAR(20)  NOT NULL COMMENT 'BCK_DOOR, DGLOVE, ...',
  `match_field`  ENUM('PROD_SUFFIX','TRIM_CODE','SFX','MDL') NOT NULL,
  `match_value`  VARCHAR(20)  NOT NULL,
  `spec_value`   VARCHAR(30)  NOT NULL,
  `note`         VARCHAR(255) NULL,
  `created_at`   DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_spec_rule` (`part_type`, `spec_key`, `match_field`, `match_value`),
  CONSTRAINT `fk_spec_part` FOREIGN KEY (`part_type`) REFERENCES `ij_part_type` (`code`) ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ---------------------------------------------------------------------
-- 5. Cycle (1 kanban/pallet = 8 SEQ) per part
-- ---------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS `ij_cycle` (
  `id`           INT UNSIGNED NOT NULL AUTO_INCREMENT,
  `part_type`    VARCHAR(10)  NOT NULL,
  `upload_id`    INT UNSIGNED NOT NULL,
  `rit_no`       SMALLINT UNSIGNED NOT NULL,
  `cycle_no`     TINYINT UNSIGNED NOT NULL,
  `seq_start`    SMALLINT UNSIGNED NOT NULL,
  `seq_end`      SMALLINT UNSIGNED NOT NULL,
  `item_count`   TINYINT UNSIGNED NOT NULL,
  `status`       ENUM('OPEN','DONE','ADJUSTED') NOT NULL DEFAULT 'OPEN'
                 COMMENT 'ADJUSTED = ditutup karena adjust sebelum selesai',
  `source`       ENUM('ADJUST','AUTO') NOT NULL COMMENT 'Dibuat dari adjust manual atau auto lanjut',
  `ok_count`     SMALLINT UNSIGNED NOT NULL DEFAULT 0,
  `ng_count`     SMALLINT UNSIGNED NOT NULL DEFAULT 0,
  `created_at`   DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `started_at`   DATETIME     NULL,
  `finished_at`  DATETIME     NULL,
  `closed_at`    DATETIME     NULL,
  PRIMARY KEY (`id`),
  KEY `idx_cycle_part_status` (`part_type`, `status`),
  KEY `idx_cycle_rit` (`part_type`, `rit_no`, `cycle_no`),
  CONSTRAINT `fk_cycle_part`   FOREIGN KEY (`part_type`) REFERENCES `ij_part_type` (`code`) ON UPDATE CASCADE,
  CONSTRAINT `fk_cycle_upload` FOREIGN KEY (`upload_id`) REFERENCES `ij_upload` (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ---------------------------------------------------------------------
-- 6. Isi cycle (8 SEQ) – snapshot dari ij_order saat cycle dibuat
-- ---------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS `ij_cycle_item` (
  `id`           INT UNSIGNED NOT NULL AUTO_INCREMENT,
  `cycle_id`     INT UNSIGNED NOT NULL,
  `position`     TINYINT UNSIGNED NOT NULL COMMENT '1..seq_per_cycle',
  `order_id`     INT UNSIGNED NOT NULL,
  `seq`          SMALLINT UNSIGNED NOT NULL,
  `status`       ENUM('WAIT','DONE') NOT NULL DEFAULT 'WAIT',
  `supplied_at`  DATETIME     NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_cycle_pos` (`cycle_id`, `position`),
  KEY `idx_item_seq` (`cycle_id`, `seq`),
  CONSTRAINT `fk_item_cycle` FOREIGN KEY (`cycle_id`) REFERENCES `ij_cycle` (`id`) ON DELETE CASCADE,
  CONSTRAINT `fk_item_order` FOREIGN KEY (`order_id`) REFERENCES `ij_order` (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ---------------------------------------------------------------------
-- 7. Pointer progres per part
--    current_cycle_id = cycle OPEN yang sedang discan.
--    pending_* = cycle berikutnya yang belum bisa dibuat (data upload
--    belum cukup 8 SEQ). Dibuat otomatis setelah upload data berikutnya.
-- ---------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS `ij_line_state` (
  `part_type`         VARCHAR(10) NOT NULL,
  `current_cycle_id`  INT UNSIGNED NULL,
  `pending_rit`       SMALLINT UNSIGNED NULL,
  `pending_cycle`     TINYINT UNSIGNED NULL,
  `pending_seq_start` SMALLINT UNSIGNED NULL,
  `updated_at`        DATETIME NULL ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`part_type`),
  CONSTRAINT `fk_state_part`  FOREIGN KEY (`part_type`) REFERENCES `ij_part_type` (`code`) ON UPDATE CASCADE,
  CONSTRAINT `fk_state_cycle` FOREIGN KEY (`current_cycle_id`) REFERENCES `ij_cycle` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ---------------------------------------------------------------------
-- 8. Log adjust (audit perubahan rit / cycle / seq)
-- ---------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS `ij_adjust_log` (
  `id`             INT UNSIGNED NOT NULL AUTO_INCREMENT,
  `part_type`      VARCHAR(10)  NOT NULL,
  `old_cycle_id`   INT UNSIGNED NULL,
  `old_rit`        SMALLINT UNSIGNED NULL,
  `old_cycle`      TINYINT UNSIGNED NULL,
  `old_seq_start`  SMALLINT UNSIGNED NULL,
  `old_done`       TINYINT UNSIGNED NULL COMMENT 'Jumlah SEQ yang sudah OK di cycle lama',
  `new_cycle_id`   INT UNSIGNED NULL,
  `new_rit`        SMALLINT UNSIGNED NOT NULL,
  `new_cycle`      TINYINT UNSIGNED NOT NULL,
  `new_seq_start`  SMALLINT UNSIGNED NOT NULL,
  `reason`         VARCHAR(255) NULL,
  `client_ip`      VARCHAR(45)  NULL,
  `created_at`     DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `idx_adjust_part` (`part_type`, `created_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ---------------------------------------------------------------------
-- 9. Log scan (OK / NG)
-- ---------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS `ij_scan_log` (
  `id`                BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `part_type`         VARCHAR(10)  NOT NULL,
  `cycle_id`          INT UNSIGNED NULL,
  `rit_no`            SMALLINT UNSIGNED NULL,
  `cycle_no`          TINYINT UNSIGNED NULL,
  `expected_position` TINYINT UNSIGNED NULL,
  `expected_seq`      SMALLINT UNSIGNED NULL,
  `scanned_code`      VARCHAR(64)  NOT NULL,
  `scanned_seq`       SMALLINT UNSIGNED NULL,
  `source`            ENUM('scanner','manual','camera') NOT NULL DEFAULT 'manual',
  `result`            ENUM('OK','NG') NOT NULL,
  `ng_type`           VARCHAR(30)  NULL COMMENT 'SKIP_SEQ, ALREADY_SUPPLIED, OUT_OF_CYCLE, NOT_IN_ORDER, PART_MISMATCH, INVALID, EMPTY, NO_CYCLE',
  `message`           VARCHAR(255) NOT NULL,
  `client_ip`         VARCHAR(45)  NULL,
  `scanned_at`        DATETIME(3)  NOT NULL DEFAULT CURRENT_TIMESTAMP(3),
  PRIMARY KEY (`id`),
  KEY `idx_scan_cycle` (`cycle_id`, `scanned_at`),
  KEY `idx_scan_part_time` (`part_type`, `scanned_at`),
  KEY `idx_scan_result` (`result`, `scanned_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

SET FOREIGN_KEY_CHECKS = 1;

-- =====================================================================
-- SEED
-- =====================================================================
INSERT INTO `ij_part_type` (`code`, `sheet_no`, `name`, `short_name`, `seq_per_cycle`, `cycles_per_rit`, `max_rit`, `sort_order`) VALUES
  ('GDG', 1, 'Grille & Door Glove', 'Grille & DGlove', 8, 2, 0, 1),
  ('BDT', 2, 'Back Door Trim',      'Back Door Trim',  8, 2, 0, 2)
ON DUPLICATE KEY UPDATE `name` = VALUES(`name`), `short_name` = VALUES(`short_name`), `sheet_no` = VALUES(`sheet_no`);

INSERT IGNORE INTO `ij_line_state` (`part_type`) VALUES ('GDG'), ('BDT');

-- Back Door Trim per model (sesuai kanban #2: CMV -> VAN-CF, SUV -> SUV, VAN -> VAN)
INSERT INTO `ij_spec_rule` (`part_type`, `spec_key`, `match_field`, `match_value`, `spec_value`, `note`) VALUES
  ('BDT', 'BCK_DOOR', 'MDL', 'CMV', 'VAN-CF', 'Kanban #2'),
  ('BDT', 'BCK_DOOR', 'MDL', 'SUV', 'SUV',    'Kanban #2'),
  ('BDT', 'BCK_DOOR', 'MDL', 'VAN', 'VAN',    'Kanban #2')
ON DUPLICATE KEY UPDATE `spec_value` = VALUES(`spec_value`);

-- Door Glove per prod suffix – DIBACA DARI FOTO KANBAN #1 (RIT-4, SEQ 501-508).
-- WAJIB DIVERIFIKASI & DILENGKAPI oleh PIC sebelum dipakai produksi.
-- Prod suffix yang belum ada aturannya akan tampil "?" di layar scan.
INSERT INTO `ij_spec_rule` (`part_type`, `spec_key`, `match_field`, `match_value`, `spec_value`, `note`) VALUES
  ('GDG', 'DGLOVE', 'PROD_SUFFIX', 'CC-FA20', 'R-VCM', 'Foto kanban #1 - verifikasi'),
  ('GDG', 'DGLOVE', 'PROD_SUFFIX', 'CF-LB22', 'R-SWF', 'Foto kanban #1 - verifikasi'),
  ('GDG', 'DGLOVE', 'PROD_SUFFIX', 'BQ-FA20', 'L-VCM', 'Foto kanban #1 - verifikasi'),
  ('GDG', 'DGLOVE', 'PROD_SUFFIX', 'B6-LA20', 'R-VCM', 'Foto kanban #1 - verifikasi'),
  ('GDG', 'DGLOVE', 'PROD_SUFFIX', 'A5-LA40', 'L-VCM', 'Foto kanban #1 - verifikasi'),
  ('GDG', 'DGLOVE', 'PROD_SUFFIX', 'B2-LJ24', 'R-SWF', 'Foto kanban #1 - verifikasi')
ON DUPLICATE KEY UPDATE `spec_value` = VALUES(`spec_value`);
