-- =====================================================================
-- Migration : Instruction Job – scan per CYCLE (bukan per SEQ)
-- Tanggal   : 2026-12-09
-- DB        : MariaDB 10.3+ (ADD COLUMN IF NOT EXISTS)
-- Jalankan setelah: migration_2026-12-08_instruction_job_rit_cycle.sql
--
-- Perubahan konsep:
--   * Label yang discan = label CYCLE. Isi QR hanya nomor cycle: "1" / "2".
--   * 1x scan OK = 1 cycle (8 SEQ / 8 unit mobil) tersupply sekaligus,
--     lalu otomatis lanjut ke cycle berikutnya (cycle 2 / rit berikutnya).
--   * Proteksi: nomor cycle yang discan harus sama dengan cycle yang sedang
--     berjalan (tidak boleh tertukar 1 <-> 2).
--   * ij_cycle_item tetap menyimpan 8 SEQ (info unit), ditandai DONE semua
--     saat cycle discan OK.
-- =====================================================================

USE `instruction_job`;

ALTER TABLE `ij_scan_log`
  ADD COLUMN IF NOT EXISTS `scanned_cycle` TINYINT UNSIGNED NULL
      COMMENT 'Nomor cycle hasil scan label (1 / 2)' AFTER `scanned_code`,
  MODIFY COLUMN `cycle_no` TINYINT UNSIGNED NULL
      COMMENT 'Cycle yang seharusnya (expected) saat scan',
  MODIFY COLUMN `expected_position` TINYINT UNSIGNED NULL
      COMMENT 'Tidak dipakai sejak scan per cycle (2026-12-09)',
  MODIFY COLUMN `expected_seq` SMALLINT UNSIGNED NULL
      COMMENT 'SEQ awal cycle yang seharusnya',
  MODIFY COLUMN `scanned_seq` SMALLINT UNSIGNED NULL
      COMMENT 'Tidak dipakai sejak scan per cycle (2026-12-09)',
  MODIFY COLUMN `ng_type` VARCHAR(30) NULL
      COMMENT 'WRONG_CYCLE, OUT_OF_RANGE, PART_MISMATCH, INVALID, EMPTY, NO_CYCLE';

ALTER TABLE `ij_cycle`
  MODIFY COLUMN `ok_count` SMALLINT UNSIGNED NOT NULL DEFAULT 0
      COMMENT 'Jumlah scan OK (1 = cycle tersupply)',
  MODIFY COLUMN `ng_count` SMALLINT UNSIGNED NOT NULL DEFAULT 0
      COMMENT 'Jumlah scan NG selama cycle ini berjalan';
