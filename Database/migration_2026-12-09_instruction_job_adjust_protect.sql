-- =====================================================================
-- Instruction Job – proteksi Adjust
-- ---------------------------------------------------------------------
--   * SEQ yang sudah OK discan tidak bisa di-adjust lagi (cegah supply dobel).
--   * Melompati cycle yang belum discan wajib isi keterangan.
--   * Adjust terakhir bisa dibatalkan selama belum ada scan OK setelahnya:
--       - cycle hasil adjust yang dibatalkan -> status CANCELED (tidak tampil di riwayat)
--       - ij_adjust_log.batch_id  : 1 kali adjust (semua part) = 1 batch
--       - ij_adjust_log.undone_at : waktu adjust dibatalkan
-- Aman dijalankan ulang.
-- =====================================================================
USE `instruction_job`;

ALTER TABLE `ij_cycle`
  MODIFY `status` ENUM('OPEN','DONE','ADJUSTED','CANCELED') NOT NULL DEFAULT 'OPEN'
    COMMENT 'DONE = part ini sudah discan; ADJUSTED = dilewati karena adjust; CANCELED = hasil adjust yang dibatalkan';

ALTER TABLE `ij_adjust_log`
  ADD COLUMN IF NOT EXISTS `batch_id` CHAR(16) NULL COMMENT '1 kali adjust (semua part) = 1 batch' AFTER `id`,
  ADD COLUMN IF NOT EXISTS `undone_at` DATETIME NULL COMMENT 'Diisi bila adjust dibatalkan' AFTER `created_at`,
  ADD INDEX IF NOT EXISTS `idx_adjust_batch` (`batch_id`);
