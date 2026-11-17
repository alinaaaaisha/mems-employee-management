-- =====================================================================
--  MEMS - kemas kini skema
--
--  1. Tambah lajur must_change_password (paksa tukar kata laluan
--     selepas log masuk pertama)
--  2. Gugurkan lajur bank/KWSP/PERKESO daripada jadual users
--
--  Import melalui phpMyAdmin -> Import, atau jalankan dalam tab SQL.
--  Jalankan SEKALI sahaja.
-- =====================================================================

USE `memss_db`;

-- ---------------------------------------------------------------------
-- 1. Bendera paksa tukar kata laluan
--
--    0 = kata laluan sendiri, tiada tindakan diperlukan
--    1 = masih guna NRIC yang ditetapkan admin, perlu ditukar
--
--    Akaun sedia ada ditetapkan 0 supaya mereka tidak diganggu.
-- ---------------------------------------------------------------------
ALTER TABLE `users`
  ADD COLUMN `must_change_password` TINYINT(1) NOT NULL DEFAULT 0
  COMMENT '1 = perlu tukar kata laluan pada log masuk seterusnya'
  AFTER `employment_status`;


-- ---------------------------------------------------------------------
-- 2. Gugurkan lajur yang tidak lagi dipaparkan
--
--    AMARAN: langkah ini memadam data secara kekal. Jika terdapat
--    maklumat bank sebenar dalam jadual, buat sandaran dahulu:
--    phpMyAdmin -> pilih memss_db -> Export -> Go
--
--    Lajur `phone` dan `ic_number` DIKEKALKAN:
--      - phone     masih digunakan oleh manage_users.php
--      - ic_number digunakan untuk kata laluan permulaan pekerja baharu
-- ---------------------------------------------------------------------
ALTER TABLE `users`
  DROP COLUMN `bank_name`,
  DROP COLUMN `bank_account`,
  DROP COLUMN `epf_number`,
  DROP COLUMN `socso_number`;


-- ---------------------------------------------------------------------
-- 3. Sahkan
-- ---------------------------------------------------------------------
SELECT COLUMN_NAME, COLUMN_TYPE, COLUMN_DEFAULT, COLUMN_COMMENT
  FROM information_schema.COLUMNS
 WHERE TABLE_SCHEMA = 'memss_db'
   AND TABLE_NAME   = 'users'
 ORDER BY ORDINAL_POSITION;

-- Sepatutnya: must_change_password wujud; empat lajur bank/KWSP/PERKESO
-- sudah tiada.

-- =====================================================================
--  TAMAT
-- =====================================================================
