-- =====================================================================
--  MEMS - Session 8: notification email
--
--  email_log was built for memos only: its single link column is
--  memo_id, with a foreign key to the memos table. Leave, claim and
--  password emails have no memo, so they would log with an empty link
--  and no way to trace which record an email belonged to.
--
--  This adds a generic pair - related_type and related_id - so every
--  notification can point at whatever produced it. memo_id is kept so
--  existing rows and the memo read-tracking still work.
--
--  Run once. Safe to re-run. No data is deleted.
-- =====================================================================

USE `memss_db`;

ALTER TABLE `memss_db`.`email_log`
  ADD COLUMN IF NOT EXISTS `related_type`
  ENUM('memo','leave','claim','password','other') NOT NULL DEFAULT 'other'
  COMMENT 'What produced this email';

ALTER TABLE `memss_db`.`email_log`
  ADD COLUMN IF NOT EXISTS `related_id` INT UNSIGNED DEFAULT NULL
  COMMENT 'Id of the memo, leave application or claim';

ALTER TABLE `memss_db`.`email_log`
  ADD COLUMN IF NOT EXISTS `event` VARCHAR(40) DEFAULT NULL
  COMMENT 'endorsed, approved, rejected, paid, submitted, reset';

-- Deliberately NOT a foreign key. related_id points at three different
-- tables depending on related_type, so no single constraint can cover
-- it. The trade-off is accepted: an orphaned log row is harmless, and
-- keeping the log when a record is deleted is arguably correct.
ALTER TABLE `memss_db`.`email_log`
  ADD INDEX `idx_email_related` (`related_type`, `related_id`);

-- Existing rows are all memo notifications
UPDATE `memss_db`.`email_log`
   SET `related_type` = 'memo', `related_id` = `memo_id`, `event` = 'published'
 WHERE `memo_id` IS NOT NULL AND `related_id` IS NULL;


-- ---------------------------------------------------------------------
-- Notification toggles
--
-- Each type can be switched off without touching code. Useful during
-- testing, and if the company decides a particular email is noise.
-- ---------------------------------------------------------------------
INSERT IGNORE INTO `memss_db`.`settings` (`setting_key`,`setting_value`,`description`) VALUES
  ('notify_memo',     '1', 'Email staff when a memo is published'),
  ('notify_leave',    '1', 'Email on leave endorsement, approval and rejection'),
  ('notify_claim',    '1', 'Email on claim approval, rejection and payment'),
  ('notify_password', '1', 'Email a temporary password on reset');


-- ---------------------------------------------------------------------
-- Verify
-- ---------------------------------------------------------------------
SHOW COLUMNS FROM `memss_db`.`email_log` LIKE 'related%';
SHOW COLUMNS FROM `memss_db`.`email_log` LIKE 'event';

SELECT `related_type`, COUNT(*) AS logged
  FROM `memss_db`.`email_log`
 GROUP BY `related_type`;

SELECT `setting_key`, `setting_value`
  FROM `memss_db`.`settings`
 WHERE `setting_key` LIKE 'notify_%' OR `setting_key` LIKE 'smtp_%'
 ORDER BY `setting_key`;

-- =====================================================================
--  END
-- =====================================================================
