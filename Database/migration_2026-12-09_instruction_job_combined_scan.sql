-- =====================================================================
-- Migration : Instruction Job – scan gabungan 2 part berurutan
-- Tanggal   : 2026-12-09
-- DB        : MariaDB 10.3+ (ADD COLUMN IF NOT EXISTS)
-- Jalankan setelah: migration_2026-12-09_instruction_job_cycle_scan.sql
--
-- Perubahan konsep (masukan operator):
--   * Grille & Door Glove dan Back Door Trim discan dalam SATU proses,
--     berurutan per cycle: #1 Grille & Door Glove dulu, lalu #2 Back Door Trim.
--     Urutan terbalik (Back Door dulu) = NG "WRONG_ORDER".
--   * Isi QR label = kode part + nomor cycle, contoh "GDG|1", "BDT|2".
--   * Kedua part selalu berada di RIT / CYCLE / SEQ yang sama. Setelah part
--     terakhir discan OK, semua part maju bersama ke cycle berikutnya.
--   * Adjust selalu untuk semua part, dan SEQ awal harus awal cycle
--     (kelipatan 8 baris dari SEQ pertama data upload, mis. 826, 834, 842 ...).
-- =====================================================================

USE `instruction_job`;

ALTER TABLE `ij_scan_log`
  ADD COLUMN IF NOT EXISTS `expected_part` VARCHAR(10) NULL
      COMMENT 'Part yang seharusnya discan saat itu' AFTER `part_type`,
  ADD COLUMN IF NOT EXISTS `scanned_part` VARCHAR(10) NULL
      COMMENT 'Kode part hasil scan label' AFTER `expected_part`,
  MODIFY COLUMN `part_type` VARCHAR(10) NOT NULL
      COMMENT 'Part yang dicatat (scanned_part bila valid, selain itu expected_part)',
  MODIFY COLUMN `ng_type` VARCHAR(30) NULL
      COMMENT 'WRONG_ORDER, WRONG_CYCLE, PART_REQUIRED, UNKNOWN_PART, OUT_OF_RANGE, INVALID, EMPTY, NO_CYCLE';

ALTER TABLE `ij_cycle`
  MODIFY COLUMN `status` ENUM('OPEN','DONE','ADJUSTED') NOT NULL DEFAULT 'OPEN'
      COMMENT 'DONE = part ini sudah discan; cycle part lain bisa masih OPEN';
