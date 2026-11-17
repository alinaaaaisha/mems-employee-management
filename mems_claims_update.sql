-- =====================================================================
--  MEMS - Modul Tuntutan + jenis cuti "Other"
--
--  1. Tambah jenis cuti 'other' + lajur nama jenis tersuai
--  2. Jadual `claims` dengan aliran kelulusan dua peringkat
--
--  JALANKAN SEKALI SAHAJA. Sandaran dahulu:
--    phpMyAdmin -> memss_db -> Export -> Go
-- =====================================================================

USE `memss_db`;

-- ---------------------------------------------------------------------
-- 1. Jenis cuti
--
--    'other' ditambah; jenis sedia ada dikekalkan supaya rekod lama
--    tidak rosak dan masih boleh dipilih.
--
--    other_type menyimpan nama jenis yang ditaip sendiri oleh pemohon,
--    contoh "Cuti Kahwin" atau "Cuti Tanpa Rekod".
-- ---------------------------------------------------------------------
ALTER TABLE `leave_applications`
  MODIFY COLUMN `leave_type`
  ENUM('annual','sick','medical_certificate','emergency','unpaid','other')
  NOT NULL;

ALTER TABLE `leave_applications`
  ADD COLUMN `other_type` VARCHAR(100) DEFAULT NULL
  COMMENT 'Nama jenis cuti tersuai apabila leave_type = other'
  AFTER `leave_type`;


-- ---------------------------------------------------------------------
-- 2. Jadual tuntutan
--
--    DUA LAJUR STATUS, bukan satu. Sebabnya:
--
--      status         - aliran KELULUSAN
--                       pending  -> baru dihantar, menunggu admin
--                       endorsed -> admin sudah semak, dibawa kepada
--                                   pengarah (keputusan di luar sistem)
--                       approved -> pengarah setuju (direkod oleh admin)
--                       rejected -> ditolak (di mana-mana peringkat)
--
--      payment_status - aliran PEMBAYARAN, hanya bermakna selepas
--                       status = approved
--                       pending    -> diluluskan, belum dibayar
--                       successful -> wang sudah diterima pekerja
--
--    Jika digabung menjadi satu lajur, keadaan mustahil seperti
--    "rejected tetapi successful" boleh berlaku. Dua lajur juga
--    membolehkan pekerja membezakan "diluluskan, menunggu bayaran"
--    daripada "sudah dibayar".
--
--    Pengarah TIDAK menggunakan sistem. Admin merekodkan keputusan
--    pengarah bagi pihaknya - sebab itu wujud director_remarks dan
--    director_decision_at, tetapi tiada director_id.
-- ---------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS `claims` (
  `id`                   INT UNSIGNED NOT NULL AUTO_INCREMENT,
  `user_id`              INT UNSIGNED NOT NULL,
  `claim_date`           DATE NOT NULL COMMENT 'Tarikh perbelanjaan berlaku',
  `title`                VARCHAR(150) NOT NULL,
  `description`          TEXT NULL,
  `amount`               DECIMAL(10,2) NOT NULL,
  `receipt_path`         VARCHAR(255) DEFAULT NULL,

  `status`               ENUM('pending','endorsed','approved','rejected')
                         NOT NULL DEFAULT 'pending',
  `payment_status`       ENUM('pending','successful') NOT NULL DEFAULT 'pending',

  -- jejak admin
  `reviewed_by`          INT UNSIGNED DEFAULT NULL,
  `reviewed_at`          DATETIME DEFAULT NULL,
  `admin_remarks`        TEXT NULL,

  -- keputusan pengarah, direkod oleh admin
  `director_remarks`     TEXT NULL,
  `director_decision_at` DATETIME DEFAULT NULL,

  -- pembayaran
  `paid_at`              DATETIME DEFAULT NULL,
  `paid_by`              INT UNSIGNED DEFAULT NULL,
  `payment_remarks`      VARCHAR(255) DEFAULT NULL,

  `created_at`           TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at`           TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP
                         ON UPDATE CURRENT_TIMESTAMP,

  PRIMARY KEY (`id`),
  KEY `idx_claims_user`   (`user_id`),
  KEY `idx_claims_status` (`status`),
  KEY `idx_claims_date`   (`claim_date`),
  KEY `idx_claims_payment`(`payment_status`),
  KEY `idx_claims_reviewer` (`reviewed_by`),
  KEY `idx_claims_payer`  (`paid_by`),
  CONSTRAINT `fk_claims_user`
    FOREIGN KEY (`user_id`)     REFERENCES `users`(`id`) ON DELETE CASCADE  ON UPDATE CASCADE,
  CONSTRAINT `fk_claims_reviewer`
    FOREIGN KEY (`reviewed_by`) REFERENCES `users`(`id`) ON DELETE SET NULL ON UPDATE CASCADE,
  CONSTRAINT `fk_claims_payer`
    FOREIGN KEY (`paid_by`)     REFERENCES `users`(`id`) ON DELETE SET NULL ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;


-- ---------------------------------------------------------------------
-- 3. Had tuntutan tahunan
--
--    Disimpan sebagai baris tetapan supaya had boleh diubah tanpa
--    menyunting kod PHP.
-- ---------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS `settings` (
  `setting_key`   VARCHAR(60) NOT NULL,
  `setting_value` VARCHAR(255) NOT NULL,
  `description`   VARCHAR(255) DEFAULT NULL,
  `updated_at`    TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP
                  ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`setting_key`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

INSERT IGNORE INTO `settings` (`setting_key`, `setting_value`, `description`) VALUES
  ('claim_annual_limit', '500.00', 'Had tuntutan setiap pekerja bagi setiap tahun kalendar (RM)');


-- ---------------------------------------------------------------------
-- 4. Sahkan
-- ---------------------------------------------------------------------
SELECT 'jenis cuti' AS semakan, COLUMN_TYPE AS nilai
  FROM information_schema.COLUMNS
 WHERE TABLE_SCHEMA='memss_db' AND TABLE_NAME='leave_applications'
   AND COLUMN_NAME='leave_type'
UNION ALL
SELECT 'jadual claims wujud', COUNT(*)
  FROM information_schema.TABLES
 WHERE TABLE_SCHEMA='memss_db' AND TABLE_NAME='claims'
UNION ALL
SELECT 'had tuntutan tahunan', `setting_value`
  FROM `settings` WHERE `setting_key`='claim_annual_limit';

-- =====================================================================
--  TAMAT
-- =====================================================================
