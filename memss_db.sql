-- =====================================================================
--  MEMS - Micro-CTL Employee Management System
--  Database schema + sample data
--
--  Target   : MariaDB 10.4+ / MySQL 8.0+ (XAMPP default)
--  Database : memss_db   (must match DB_NAME in config.php)
--  Charset  : utf8mb4 / utf8mb4_unicode_ci
--  Engine   : InnoDB (required for foreign keys)
--
--  HOW TO IMPORT
--    Option A - phpMyAdmin : Import tab -> choose this file -> Go
--    Option B - Command line :
--      C:\xampp\mysql\bin\mysql.exe -u root < memss_db.sql
--
--  WARNING: this script DROPS the six MEMS tables before recreating
--  them. Safe on an empty database; destructive if you already have
--  live data. Comment out the DROP block below to keep existing rows.
-- =====================================================================

SET NAMES utf8mb4;
SET SESSION sql_mode = 'STRICT_TRANS_TABLES,NO_ENGINE_SUBSTITUTION';

CREATE DATABASE IF NOT EXISTS `memss_db`
  DEFAULT CHARACTER SET utf8mb4
  COLLATE utf8mb4_unicode_ci;

USE `memss_db`;

-- ---------------------------------------------------------------------
-- Clean slate (child tables first)
-- ---------------------------------------------------------------------
SET FOREIGN_KEY_CHECKS = 0;
DROP TABLE IF EXISTS `payroll`;
DROP TABLE IF EXISTS `attendance`;
DROP TABLE IF EXISTS `memo_read_status`;
DROP TABLE IF EXISTS `memos`;
DROP TABLE IF EXISTS `leave_applications`;
DROP TABLE IF EXISTS `users`;
SET FOREIGN_KEY_CHECKS = 1;


-- =====================================================================
--  1. users
--  Referenced by: config.php, login.php, register.php, forgot.php,
--                 reset_password.php, dashboard.php
-- =====================================================================
CREATE TABLE `users` (
  `id`                 INT UNSIGNED NOT NULL AUTO_INCREMENT,
  `employee_id`        VARCHAR(20)  NOT NULL COMMENT 'Format EMP + year + 4 digits, e.g. EMP20260001',
  `fullname`           VARCHAR(120) NOT NULL,
  `email`              VARCHAR(150) NOT NULL,
  `password`           VARCHAR(255) NOT NULL COMMENT 'bcrypt hash from password_hash(); never store plain text',
  `role`               ENUM('admin','staff') NOT NULL DEFAULT 'staff',
  `department`         VARCHAR(100) DEFAULT NULL,
  `position`           VARCHAR(100) DEFAULT NULL,
  `join_date`          DATE         DEFAULT NULL,
  `leave_balance`      INT          NOT NULL DEFAULT 14 COMMENT 'Annual leave days remaining',

  -- profile.php / manage_users.php
  `phone`              VARCHAR(30)  DEFAULT NULL,
  `ic_number`          VARCHAR(20)  DEFAULT NULL COMMENT 'Malaysian NRIC',
  `profile_photo`      VARCHAR(255) DEFAULT NULL,
  `employment_status`  ENUM('active','probation','inactive','resigned') NOT NULL DEFAULT 'active',

  -- payroll support
  `basic_salary`       DECIMAL(10,2) NOT NULL DEFAULT 0.00,
  `bank_name`          VARCHAR(100) DEFAULT NULL,
  `bank_account`       VARCHAR(50)  DEFAULT NULL,
  `epf_number`         VARCHAR(30)  DEFAULT NULL,
  `socso_number`       VARCHAR(30)  DEFAULT NULL,

  -- forgot.php / reset_password.php
  `reset_token`        VARCHAR(64)  DEFAULT NULL,
  `reset_token_expiry` DATETIME     DEFAULT NULL,

  `created_at`         TIMESTAMP    NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at`         TIMESTAMP    NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,

  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_users_employee_id` (`employee_id`),
  UNIQUE KEY `uq_users_email`       (`email`),
  KEY `idx_users_role`        (`role`),
  KEY `idx_users_reset_token` (`reset_token`),
  KEY `idx_users_department`  (`department`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;


-- =====================================================================
--  2. leave_applications
--  Referenced by: leave_apply.php, leave_history.php, dashboard.php
-- =====================================================================
CREATE TABLE `leave_applications` (
  `id`                       INT UNSIGNED NOT NULL AUTO_INCREMENT,
  `user_id`                  INT UNSIGNED NOT NULL,
  `leave_type`               ENUM('annual','sick','medical_certificate','emergency','unpaid') NOT NULL,
  `start_date`               DATE NOT NULL,
  `end_date`                 DATE NOT NULL,
  `total_days`               DECIMAL(4,1) NOT NULL DEFAULT 0.0 COMMENT 'Working days, half-days allowed',
  `reason`                   TEXT NULL,
  `medical_certificate_path` VARCHAR(255) DEFAULT NULL,
  `status`                   ENUM('pending','approved','rejected','cancelled') NOT NULL DEFAULT 'pending',

  -- manage_leaves.php (admin approval workflow)
  `reviewed_by`              INT UNSIGNED DEFAULT NULL,
  `reviewed_at`              DATETIME     DEFAULT NULL,
  `admin_remarks`            TEXT NULL,

  `created_at`               TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at`               TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,

  PRIMARY KEY (`id`),
  KEY `idx_leave_user`       (`user_id`),
  KEY `idx_leave_status`     (`status`),
  KEY `idx_leave_start_date` (`start_date`),
  KEY `idx_leave_reviewer`   (`reviewed_by`),
  KEY `idx_leave_user_status` (`user_id`,`status`),
  CONSTRAINT `fk_leave_user`
    FOREIGN KEY (`user_id`)     REFERENCES `users`(`id`) ON DELETE CASCADE  ON UPDATE CASCADE,
  CONSTRAINT `fk_leave_reviewer`
    FOREIGN KEY (`reviewed_by`) REFERENCES `users`(`id`) ON DELETE SET NULL ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;


-- =====================================================================
--  3. memos
--  Referenced by: memos.php, dashboard.php, config.php
-- =====================================================================
CREATE TABLE `memos` (
  `id`              INT UNSIGNED NOT NULL AUTO_INCREMENT,
  `title`           VARCHAR(200) NOT NULL,
  `content`         TEXT NOT NULL,
  `target_role`     ENUM('all','admin','staff') NOT NULL DEFAULT 'all',
  `priority`        ENUM('low','normal','high','urgent') NOT NULL DEFAULT 'normal',
  `attachment_path` VARCHAR(255) DEFAULT NULL,
  `created_by`      INT UNSIGNED NOT NULL,
  `created_at`      TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at`      TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,

  PRIMARY KEY (`id`),
  KEY `idx_memos_target`  (`target_role`),
  KEY `idx_memos_author`  (`created_by`),
  KEY `idx_memos_created` (`created_at`),
  CONSTRAINT `fk_memos_author`
    FOREIGN KEY (`created_by`) REFERENCES `users`(`id`) ON DELETE RESTRICT ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
-- RESTRICT means: you cannot delete an admin who still has memos.
-- Reassign or delete their memos first. Swap to CASCADE if you would
-- rather have memos vanish with their author.


-- =====================================================================
--  4. memo_read_status
--  Referenced by: memos.php, config.php (getUnreadMemosCount)
--
--  The UNIQUE KEY below is REQUIRED. memos.php runs
--  "INSERT ... ON DUPLICATE KEY UPDATE" - without a unique index on
--  (memo_id, user_id) it would insert a new row on every click instead
--  of flipping the existing one, and the unread badge would never clear.
-- =====================================================================
CREATE TABLE `memo_read_status` (
  `id`      INT UNSIGNED NOT NULL AUTO_INCREMENT,
  `memo_id` INT UNSIGNED NOT NULL,
  `user_id` INT UNSIGNED NOT NULL,
  `is_read` TINYINT(1) NOT NULL DEFAULT 0,
  `read_at` DATETIME DEFAULT NULL,

  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_memo_user` (`memo_id`,`user_id`),
  KEY `idx_mrs_user` (`user_id`),
  CONSTRAINT `fk_mrs_memo`
    FOREIGN KEY (`memo_id`) REFERENCES `memos`(`id`) ON DELETE CASCADE ON UPDATE CASCADE,
  CONSTRAINT `fk_mrs_user`
    FOREIGN KEY (`user_id`) REFERENCES `users`(`id`) ON DELETE CASCADE ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;


-- =====================================================================
--  5. attendance
--  Not yet used by any file - ready for attendance.php
-- =====================================================================
CREATE TABLE `attendance` (
  `id`             INT UNSIGNED NOT NULL AUTO_INCREMENT,
  `user_id`        INT UNSIGNED NOT NULL,
  `work_date`      DATE NOT NULL,
  `clock_in`       TIME DEFAULT NULL,
  `clock_out`      TIME DEFAULT NULL,
  `work_hours`     DECIMAL(4,2) NOT NULL DEFAULT 0.00,
  `overtime_hours` DECIMAL(4,2) NOT NULL DEFAULT 0.00,
  `status`         ENUM('present','late','absent','on_leave','half_day','holiday') NOT NULL DEFAULT 'present',
  `remarks`        VARCHAR(255) DEFAULT NULL,
  `recorded_by`    INT UNSIGNED DEFAULT NULL COMMENT 'NULL = self clock-in, otherwise admin who keyed it',
  `created_at`     TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at`     TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,

  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_attendance_user_date` (`user_id`,`work_date`),
  KEY `idx_att_date`   (`work_date`),
  KEY `idx_att_status` (`status`),
  CONSTRAINT `fk_att_user`
    FOREIGN KEY (`user_id`)     REFERENCES `users`(`id`) ON DELETE CASCADE  ON UPDATE CASCADE,
  CONSTRAINT `fk_att_recorder`
    FOREIGN KEY (`recorded_by`) REFERENCES `users`(`id`) ON DELETE SET NULL ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;


-- =====================================================================
--  6. payroll
--  Not yet used by any file - ready for payroll.php / payslip.php
--  Statutory columns follow Malaysian practice (EPF/KWSP, SOCSO/PERKESO,
--  EIS/SIP, PCB). Store the computed amounts; do the rate lookup in PHP.
-- =====================================================================
CREATE TABLE `payroll` (
  `id`                     INT UNSIGNED NOT NULL AUTO_INCREMENT,
  `user_id`                INT UNSIGNED NOT NULL,
  `pay_year`               SMALLINT UNSIGNED NOT NULL,
  `pay_month`              TINYINT UNSIGNED NOT NULL COMMENT '1-12',

  -- earnings
  `basic_salary`           DECIMAL(10,2) NOT NULL DEFAULT 0.00,
  `allowance`              DECIMAL(10,2) NOT NULL DEFAULT 0.00,
  `overtime_pay`           DECIMAL(10,2) NOT NULL DEFAULT 0.00,
  `bonus`                  DECIMAL(10,2) NOT NULL DEFAULT 0.00,
  `gross_pay`              DECIMAL(10,2) NOT NULL DEFAULT 0.00,

  -- employee deductions
  `epf_employee`           DECIMAL(10,2) NOT NULL DEFAULT 0.00,
  `socso_employee`         DECIMAL(10,2) NOT NULL DEFAULT 0.00,
  `eis_employee`           DECIMAL(10,2) NOT NULL DEFAULT 0.00,
  `pcb_tax`                DECIMAL(10,2) NOT NULL DEFAULT 0.00,
  `unpaid_leave_deduction` DECIMAL(10,2) NOT NULL DEFAULT 0.00,
  `other_deductions`       DECIMAL(10,2) NOT NULL DEFAULT 0.00,

  -- employer contributions (not deducted from staff, reported only)
  `epf_employer`           DECIMAL(10,2) NOT NULL DEFAULT 0.00,
  `socso_employer`         DECIMAL(10,2) NOT NULL DEFAULT 0.00,
  `eis_employer`           DECIMAL(10,2) NOT NULL DEFAULT 0.00,

  `net_pay`                DECIMAL(10,2) NOT NULL DEFAULT 0.00,
  `status`                 ENUM('draft','processed','paid') NOT NULL DEFAULT 'draft',
  `payslip_path`           VARCHAR(255) DEFAULT NULL,
  `generated_by`           INT UNSIGNED DEFAULT NULL,
  `paid_at`                DATETIME DEFAULT NULL,
  `remarks`                VARCHAR(255) DEFAULT NULL,
  `created_at`             TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at`             TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,

  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_payroll_user_period` (`user_id`,`pay_year`,`pay_month`),
  KEY `idx_payroll_period` (`pay_year`,`pay_month`),
  KEY `idx_payroll_status` (`status`),
  CONSTRAINT `fk_payroll_user`
    FOREIGN KEY (`user_id`)      REFERENCES `users`(`id`) ON DELETE CASCADE  ON UPDATE CASCADE,
  CONSTRAINT `fk_payroll_generator`
    FOREIGN KEY (`generated_by`) REFERENCES `users`(`id`) ON DELETE SET NULL ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;


-- =====================================================================
--  SAMPLE DATA
--
--  Every seeded account uses the password:  password123
--  The hash below is bcrypt (PASSWORD_DEFAULT), verified against
--  PHP's password_verify(). CHANGE THESE BEFORE ANY REAL DEPLOYMENT.
-- =====================================================================

INSERT INTO `users`
  (`id`,`employee_id`,`fullname`,`email`,`password`,`role`,`department`,`position`,`join_date`,`leave_balance`,`phone`,`employment_status`,`basic_salary`,`bank_name`,`bank_account`)
VALUES
  (1,'EMP20260001','Ahmad Zulkifli bin Hassan','admin@microctl.com.my',
   '$2y$10$I2bjkS8XlKlaxGUHPptXT.VrnJs.7nB1qg./cMXCkfL7ieMEs6GCW',
   'admin','Human Resources','HR & Admin Manager','2021-03-01',20,'+60123456701','active',8500.00,'Maybank','114567890123'),

  (2,'EMP20260002','Nur Aisyah binti Karim','aisyah@microctl.com.my',
   '$2y$10$I2bjkS8XlKlaxGUHPptXT.VrnJs.7nB1qg./cMXCkfL7ieMEs6GCW',
   'staff','Engineering','Automation Engineer','2022-06-15',11,'+60123456702','active',5200.00,'CIMB','7012345678'),

  (3,'EMP20260003','Lim Wei Jian','weijian@microctl.com.my',
   '$2y$10$I2bjkS8XlKlaxGUHPptXT.VrnJs.7nB1qg./cMXCkfL7ieMEs6GCW',
   'staff','Engineering','Software Developer','2023-01-09',14,'+60123456703','active',4800.00,'Public Bank','3198765432'),

  (4,'EMP20260004','Ravi Kumar a/l Subramaniam','ravi@microctl.com.my',
   '$2y$10$I2bjkS8XlKlaxGUHPptXT.VrnJs.7nB1qg./cMXCkfL7ieMEs6GCW',
   'staff','Operations','Maintenance Technician','2024-02-19',13,'+60123456704','active',3200.00,'RHB','21234567890'),

  (5,'EMP20260005','Siti Zulaikha binti Omar','zulaikha@microctl.com.my',
   '$2y$10$I2bjkS8XlKlaxGUHPptXT.VrnJs.7nB1qg./cMXCkfL7ieMEs6GCW',
   'staff','Finance','Account Executive','2025-08-04',14,'+60123456705','probation',4000.00,'Bank Islam','1409876543');


-- --- leave applications ---------------------------------------------
INSERT INTO `leave_applications`
  (`user_id`,`leave_type`,`start_date`,`end_date`,`total_days`,`reason`,`medical_certificate_path`,`status`,`reviewed_by`,`reviewed_at`,`admin_remarks`,`created_at`)
VALUES
  (2,'annual','2026-04-13','2026-04-15',3.0,'Family trip to Langkawi',NULL,'approved',1,'2026-04-02 09:20:00','Approved. Handover to Wei Jian.','2026-04-01 16:45:00'),
  (2,'medical_certificate','2026-06-08','2026-06-08',1.0,'Fever, clinic MC attached','uploads/medical/1749340800_mc_aisyah.pdf','approved',1,'2026-06-09 08:15:00',NULL,'2026-06-08 21:10:00'),
  (3,'annual','2026-08-10','2026-08-12',3.0,'Personal matters',NULL,'pending',NULL,NULL,NULL,'2026-07-28 11:02:00'),
  (4,'emergency','2026-05-05','2026-05-05',1.0,'Family emergency',NULL,'approved',1,'2026-05-06 10:00:00','Approved retrospectively.','2026-05-05 07:30:00'),
  (4,'sick','2026-07-20','2026-07-20',1.0,'Food poisoning',NULL,'rejected',1,'2026-07-21 09:00:00','No MC submitted within 48 hours.','2026-07-20 08:05:00'),
  (5,'unpaid','2026-09-01','2026-09-05',5.0,'Extended leave, balance not yet earned',NULL,'pending',NULL,NULL,NULL,'2026-07-29 14:22:00');


-- --- memos -----------------------------------------------------------
INSERT INTO `memos`
  (`id`,`title`,`content`,`target_role`,`priority`,`created_by`,`created_at`)
VALUES
  (1,'Public Holiday - Hari Kebangsaan',
   'Please be informed that the office will be closed on 31 August 2026 in conjunction with Hari Kebangsaan. Normal operations resume on 1 September 2026.',
   'all','normal',1,'2026-07-15 09:00:00'),

  (2,'Updated Leave Application Procedure',
   'Effective 1 August 2026, all annual leave applications must be submitted through MEMS at least seven (7) working days in advance. Medical leave requires an MC upload within 48 hours of return. Applications submitted outside these windows may be rejected.',
   'all','high',1,'2026-07-22 14:30:00'),

  (3,'Monthly Payroll Cut-off Reminder',
   'Reminder to all approvers: overtime claims and leave approvals must be finalised by the 25th of each month for inclusion in that month payroll run.',
   'admin','urgent',1,'2026-07-25 08:45:00'),

  (4,'Safety Briefing - Production Floor',
   'A mandatory safety briefing will be held on 5 August 2026, 9.00 am at the production floor. All technical and operations staff are required to attend. PPE must be worn at all times.',
   'staff','high',1,'2026-07-28 17:10:00');


-- --- memo read status (only some memos read, so badges show up) -------
INSERT INTO `memo_read_status` (`memo_id`,`user_id`,`is_read`,`read_at`) VALUES
  (1,2,1,'2026-07-15 10:12:00'),
  (2,2,1,'2026-07-22 15:05:00'),
  (1,3,1,'2026-07-16 08:30:00'),
  (1,4,1,'2026-07-15 12:44:00'),
  (2,4,1,'2026-07-23 09:18:00'),
  (4,4,1,'2026-07-29 07:55:00');


-- --- attendance (sample week) ----------------------------------------
INSERT INTO `attendance`
  (`user_id`,`work_date`,`clock_in`,`clock_out`,`work_hours`,`overtime_hours`,`status`,`remarks`)
VALUES
  (2,'2026-07-27','08:55:00','18:02:00',8.00,0.50,'present',NULL),
  (2,'2026-07-28','09:14:00','18:00:00',8.00,0.00,'late','Traffic on Jalan Kuching'),
  (2,'2026-07-29','08:50:00','19:30:00',8.00,1.50,'present','Line 3 commissioning'),
  (3,'2026-07-27','08:58:00','18:00:00',8.00,0.00,'present',NULL),
  (3,'2026-07-28','08:47:00','18:05:00',8.00,0.00,'present',NULL),
  (3,'2026-07-29','08:52:00','18:00:00',8.00,0.00,'present',NULL),
  (4,'2026-07-27','07:58:00','17:00:00',8.00,0.00,'present',NULL),
  (4,'2026-07-28',NULL,NULL,0.00,0.00,'absent','No notice given'),
  (4,'2026-07-29','08:00:00','20:00:00',8.00,3.00,'present','Emergency conveyor repair'),
  (5,'2026-07-27','08:59:00','18:00:00',8.00,0.00,'present',NULL),
  (5,'2026-07-28','08:56:00','13:00:00',4.00,0.00,'half_day','Approved half day'),
  (5,'2026-07-29','08:54:00','18:01:00',8.00,0.00,'present',NULL);


-- --- payroll (June 2026, already processed) --------------------------
-- NOTE: the statutory amounts below are ILLUSTRATIVE sample values for
-- testing the UI. Do not treat them as accurate EPF/SOCSO/EIS/PCB
-- calculations - implement the current KWSP/PERKESO/LHDN rate tables in
-- PHP before using this for real payroll.
INSERT INTO `payroll`
  (`user_id`,`pay_year`,`pay_month`,`basic_salary`,`allowance`,`overtime_pay`,`bonus`,`gross_pay`,
   `epf_employee`,`socso_employee`,`eis_employee`,`pcb_tax`,`unpaid_leave_deduction`,`other_deductions`,
   `epf_employer`,`socso_employer`,`eis_employer`,`net_pay`,`status`,`generated_by`,`paid_at`)
VALUES
  (2,2026,6,5200.00,300.00,150.00,0.00,5650.00,
   621.50,24.75,9.90,95.00,0.00,0.00,
   678.00,86.65,9.90,4898.85,'paid',1,'2026-06-28 17:00:00'),

  (3,2026,6,4800.00,250.00,0.00,0.00,5050.00,
   555.50,24.75,9.90,45.00,0.00,0.00,
   606.00,86.65,9.90,4414.85,'paid',1,'2026-06-28 17:00:00'),

  (4,2026,6,3200.00,200.00,180.00,0.00,3580.00,
   393.80,17.75,7.10,0.00,0.00,0.00,
   465.40,61.85,7.10,3161.35,'paid',1,'2026-06-28 17:00:00'),

  (5,2026,6,4000.00,150.00,0.00,0.00,4150.00,
   456.50,19.75,7.90,0.00,0.00,0.00,
   539.50,69.05,7.90,3665.85,'paid',1,'2026-06-28 17:00:00');


-- =====================================================================
--  Quick verification
-- =====================================================================
SELECT 'users'              AS table_name, COUNT(*) AS rows_inserted FROM `users`
UNION ALL SELECT 'leave_applications', COUNT(*) FROM `leave_applications`
UNION ALL SELECT 'memos',              COUNT(*) FROM `memos`
UNION ALL SELECT 'memo_read_status',   COUNT(*) FROM `memo_read_status`
UNION ALL SELECT 'attendance',         COUNT(*) FROM `attendance`
UNION ALL SELECT 'payroll',            COUNT(*) FROM `payroll`;

-- =====================================================================
--  END OF SCRIPT
-- =====================================================================
