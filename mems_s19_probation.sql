-- =====================================================================
--  MEMS - Session 19: probation to confirmation
--
--  Probation converts automatically once the employee has served the
--  company probation period, measured from their join date.
--
--  WHY THE DATE IS STORED, NOT JUST THE FLAG
--  XAMPP has no scheduler, so the conversion runs when someone next
--  signs in or opens Manage Users. confirmed_on records the date the
--  employee actually became due, not the day the code happened to run,
--  so a quiet week does not shift anyone's confirmation date.
--
--  confirmed_by is NULL for automatic conversions and holds the admin's
--  id when a person confirms early by hand. That distinction is the
--  audit trail.
--
--  Run once. Safe to re-run. No data is deleted.
-- =====================================================================

USE `memss_db`;

-- ---------------------------------------------------------------------
-- 1. Columns
-- ---------------------------------------------------------------------
ALTER TABLE `memss_db`.`users`
  ADD COLUMN IF NOT EXISTS `confirmed_on` DATE DEFAULT NULL
  COMMENT 'Date probation ended. NULL while still on probation.';

ALTER TABLE `memss_db`.`users`
  ADD COLUMN IF NOT EXISTS `confirmed_by` INT UNSIGNED DEFAULT NULL
  COMMENT 'Admin who confirmed early; NULL means the system did it on the due date';


-- ---------------------------------------------------------------------
-- 2. Settings
--
--    90 days is the common Malaysian default but it is a company
--    decision, so it lives here rather than in the code. Changing it
--    moves every future due date; employees already confirmed keep the
--    date they were given.
-- ---------------------------------------------------------------------
INSERT IGNORE INTO `memss_db`.`settings` (`setting_key`,`setting_value`,`description`) VALUES
  ('probation_days',         '90', 'Probation length in days, counted from the join date'),
  ('probation_auto_confirm', '1',  'Convert probation to confirmed automatically on the due date'),
  ('probation_last_run',     '',   'Date the automatic check last ran; keeps it to once per day');


-- ---------------------------------------------------------------------
-- 3. Backfill
--
--    Anyone already marked confirmed keeps that status and is given a
--    confirmation date derived from their join date, so the column is
--    not full of blanks for existing staff.
-- ---------------------------------------------------------------------
UPDATE `memss_db`.`users`
   SET `confirmed_on` = DATE_ADD(`join_date`, INTERVAL 90 DAY)
 WHERE `confirmation_status` = 'confirmed'
   AND `confirmed_on` IS NULL
   AND `join_date` IS NOT NULL;

-- Confirmed but no join date on record: fall back to today rather than
-- leaving the field empty.
UPDATE `memss_db`.`users`
   SET `confirmed_on` = CURDATE()
 WHERE `confirmation_status` = 'confirmed'
   AND `confirmed_on` IS NULL;


-- ---------------------------------------------------------------------
-- 4. Who is currently on probation, and when they fall due
-- ---------------------------------------------------------------------
SELECT `employee_id`,
       `fullname`,
       `join_date`,
       DATE_ADD(`join_date`, INTERVAL 90 DAY) AS due_on,
       DATEDIFF(DATE_ADD(`join_date`, INTERVAL 90 DAY), CURDATE()) AS days_left,
       CASE
         WHEN `join_date` IS NULL THEN 'no join date - will not auto-convert'
         WHEN DATE_ADD(`join_date`, INTERVAL 90 DAY) <= CURDATE() THEN 'due now'
         ELSE 'on probation'
       END AS state
  FROM `memss_db`.`users`
 WHERE `confirmation_status` = 'probation'
 ORDER BY `join_date`;


-- ---------------------------------------------------------------------
-- 5. Verify
-- ---------------------------------------------------------------------
SHOW COLUMNS FROM `memss_db`.`users` LIKE 'confirmed_%';

SELECT `setting_key`, `setting_value`
  FROM `memss_db`.`settings`
 WHERE `setting_key` LIKE 'probation_%'
 ORDER BY `setting_key`;

SELECT `confirmation_status`, COUNT(*) AS employees
  FROM `memss_db`.`users`
 GROUP BY `confirmation_status`;

-- =====================================================================
--  END
-- =====================================================================
